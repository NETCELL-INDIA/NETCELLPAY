<?php



namespace App\Http\Controllers\Admin;



use App\Http\Controllers\Controller;
use App\Services\AdminAudit;

use Illuminate\Http\Request;

use Redirect;
use App\Common;
use Validator;

use Carbon\Carbon;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Session;

use Illuminate\Support\Str;

use Illuminate\Support\Facades\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RechargeReportsController extends Controller

{

    public function index(Request $post)
    {
        $apis = DB::table('apis')->orderBy('api_name')->get(['id', 'api_name']);
        $services = DB::table('services')->orderBy('service_name')->get(['id', 'service_name']);
        $providers = DB::table('providers')->orderBy('provider_name')->get(['id', 'provider_name', 'service_id']);
        $circles = DB::table('states')->orderBy('state_name')->get(['id', 'state_name']);

        $manualOnly = false;

        return view('admin.user-reports.recharge-report', compact('apis', 'services', 'providers', 'circles', 'manualOnly'));
    }

    public function manualIndex()
    {
        $this->ensureManualColumn();

        $apis = DB::table('apis')->orderBy('api_name')->get(['id', 'api_name']);
        $services = DB::table('services')->orderBy('service_name')->get(['id', 'service_name']);
        $providers = DB::table('providers')->orderBy('provider_name')->get(['id', 'provider_name', 'service_id']);
        $circles = DB::table('states')->orderBy('state_name')->get(['id', 'state_name']);
        $manualOnly = true;

        return view('admin.user-reports.recharge-report', compact('apis', 'services', 'providers', 'circles', 'manualOnly'));
    }

    private function rechargeReportBaseQuery(Request $post, bool $applyStatus = true)
    {
        $table = ((int) ($post->tbl_type ?? 0) === 1 && Schema::hasTable('backup_reports')) ? 'backup_reports' : 'reports';

        $q = DB::table($table . ' as r')
            ->leftJoin('users as u', 'u.id', '=', 'r.user_id')
            ->leftJoin('providers as p', 'p.id', '=', 'r.provider_id')
            ->leftJoin('services as s', 's.id', '=', 'r.service_id')
            ->leftJoin('apis as a', 'a.id', '=', 'r.api_id')
            ->leftJoin('states as st', 'st.id', '=', 'r.state_id')
            ->whereIn('r.transaction_type', ['Recharge', 'Bill Pay', 'Bill Payment']);

        $from = $post->from_date ?: Carbon::today()->format('Y-m-d');
        $to = $post->to_date ?: Carbon::today()->format('Y-m-d');
        $q->where(function ($w) use ($from, $to) {
            $w->whereBetween('r.created_at', [$from . ' 00:00:00', $to . ' 23:59:59'])
                ->orWhereBetween('r.transaction_date', [$from . ' 00:00:00', $to . ' 23:59:59']);
        });

        if ($post->api_id) {
            $q->where('r.api_id', (int) $post->api_id);
        }
        if ($post->service_id) {
            $q->where('r.service_id', (int) $post->service_id);
        }
        if ($post->provider_id) {
            $q->where('r.provider_id', (int) $post->provider_id);
        }
        if ($post->circle_id) {
            $q->where('r.state_id', (int) $post->circle_id);
        }
        if ($applyStatus && $post->status && $post->status !== 'All') {
            $status = $post->status;
            if ($status === 'Failure' || $status === 'Failed') {
                $q->whereIn('r.status', ['Failed', 'Failure']);
            } elseif ($status === 'Refunded') {
                $q->whereIn('r.status', ['Refunded', 'Refund']);
            } elseif ($status === 'Pending') {
                $q->whereIn('r.status', ['Pending', 'Under Proces', 'Under Process', 'Processing']);
            } else {
                $q->where('r.status', $status);
            }
        }
        if ($post->amount !== null && $post->amount !== '') {
            $q->where('r.amount', $post->amount);
        }
        $manualOnly = (int) ($post->manual_only ?? 0) === 1 || strcasecmp((string) $post->mode, 'Manual') === 0;
        if ($manualOnly) {
            if (Schema::hasColumn($table, 'is_manual')) {
                $q->where('r.is_manual', 1);
            } else {
                $q->whereRaw('1 = 0');
            }
        } elseif ($post->mode && $post->mode !== 'All') {
            if (Schema::hasColumn($table, 'path')) {
                $q->where('r.path', 'like', '%' . $post->mode . '%');
            } elseif ($post->mode !== '') {
                $q->where('r.fund_type', 'like', '%' . $post->mode . '%');
            }
        }
        if ($post->search_text) {
            $term = trim($post->search_text);
            $q->where(function ($w) use ($term) {
                $w->where('r.number', 'like', "%{$term}%")
                    ->orWhere('r.order_id', 'like', "%{$term}%")
                    ->orWhere('r.request_order_id', 'like', "%{$term}%")
                    ->orWhere('r.operator_id', 'like', "%{$term}%")
                    ->orWhere('r.id', $term);
            });
        }
        if ($post->user_id) {
            $userId = (int) $post->user_id;
            if ($post->include_child == 1 || $post->include_child === '1' || $post->include_child === true) {
                $childIds = DB::table('users')->where('parent_id', $userId)->pluck('id')->toArray();
                $ids = array_merge([$userId], $childIds);
                $q->whereIn('r.user_id', $ids);
            } else {
                $q->where('r.user_id', $userId);
            }
        }
        if (Schema::hasColumn($table, 'complaint_id') && (int) ($post->complaint_id ?? 0) === 1) {
            $q->where('r.complaint_id', '!=', 0);
        }

        return $q;
    }

    /**
     * Old rows stored state 40 when no circle was chosen. In this database that row is
     * Andaman. Replace it only when the saved supplier response names a circle.
     */
    private function correctLegacyCircles(Request $post): void
    {
        $table = ((int) ($post->tbl_type ?? 0) === 1 && Schema::hasTable('backup_reports')) ? 'backup_reports' : 'reports';
        $from = $post->from_date ?: Carbon::today()->format('Y-m-d');
        $to = $post->to_date ?: Carbon::today()->format('Y-m-d');
        try {
            $rows = DB::table($table)
                ->whereIn('transaction_type', ['Recharge', 'Bill Pay', 'Bill Payment'])
                ->where(function ($w) {
                    $w->whereIn('state_id', [0, 40])->orWhereNull('state_id');
                })
                ->where(function ($w) use ($from, $to) {
                    $w->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])
                        ->orWhereBetween('transaction_date', [$from.' 00:00:00', $to.' 23:59:59']);
                })
                ->orderByDesc('id')
                ->limit(200)
                ->get(['id', 'order_id', 'state_id', 'callback_response']);
        } catch (\Throwable $e) {
            return;
        }
        if ($rows->isEmpty()) {
            return;
        }
        $bodies = \Helper::storedRechargeCircleBodies($rows);
        foreach ($rows as $row) {
            $this->historyStateName($row, $table, $bodies);
        }
    }

    private function storedCircleBodies($reports): array
    {
        return \Helper::storedRechargeCircleBodies($reports);
    }

    private function historyStateName($list, string $table, array $storedCircles): string
    {
        return \Helper::rechargeReportStateName($list, $table, $storedCircles);
    }

    private function commissionSplitHtml($list): string
    {
        $money = function ($value): string {
            $amount = (float) ($value ?? 0);

            return function_exists('recharge_report_money')
                ? recharge_report_money($amount)
                : number_format($amount, 2);
        };

        return '<div style="line-height:1.3;font-size:12px;white-space:nowrap">'
            .'<div>RT '.$money($list->commission ?? 0).'</div>'
            .'<div>DT '.$money($list->dt_commission ?? 0).'</div>'
            .'<div>MD '.$money($list->md_commission ?? 0).'</div>'
            .'</div>';
    }

    public function fetchAllModern(Request $post)
    {
        $this->ensureManualColumn();
        $this->correctLegacyCircles($post);

        $limit = (int) ($post->show ?: 10);
        if (!in_array($limit, [10, 25, 50, 100], true)) {
            $limit = 10;
        }
        $page = max(1, (int) ($post->page ?: 1));
        $offset = ($page - 1) * $limit;

        $listBase = $this->rechargeReportBaseQuery($post, true);
        $summaryBase = $this->rechargeReportBaseQuery($post, false);
        $total = (clone $listBase)->count();

        $summaryRows = (clone $summaryBase)
            ->selectRaw("
                SUM(CASE WHEN r.status = 'Success' THEN COALESCE(r.total_amount, r.amount) ELSE 0 END) as success_amt,
                SUM(CASE WHEN r.status = 'Success' THEN 1 ELSE 0 END) as success_cnt,
                SUM(CASE WHEN r.status = 'Success' THEN r.commission ELSE 0 END) as success_com,
                SUM(CASE WHEN r.status IN ('Pending','Under Proces','Under Process','Processing') THEN COALESCE(r.total_amount, r.amount) ELSE 0 END) as pending_amt,
                SUM(CASE WHEN r.status IN ('Pending','Under Proces','Under Process','Processing') THEN 1 ELSE 0 END) as pending_cnt,
                SUM(CASE WHEN r.status IN ('Failed','Failure') THEN COALESCE(r.total_amount, r.amount) ELSE 0 END) as failure_amt,
                SUM(CASE WHEN r.status IN ('Failed','Failure') THEN 1 ELSE 0 END) as failure_cnt,
                SUM(CASE WHEN r.status IN ('Refunded','Refund') THEN COALESCE(r.total_amount, r.amount) ELSE 0 END) as refunded_amt,
                SUM(CASE WHEN r.status IN ('Refunded','Refund') THEN 1 ELSE 0 END) as refunded_cnt
            ")
            ->first();

        $reports = (clone $listBase)
            ->select(
                'r.*',
                'u.outlet_name',
                'u.first_name',
                'u.mobile_number',
                'p.provider_name',
                's.service_name',
                'a.api_name',
                'st.state_name as circle_name'
            )
            ->orderByDesc('r.id')
            ->offset($offset)
            ->limit($limit)
            ->get();

        $table = ((int) ($post->tbl_type ?? 0) === 1 && Schema::hasTable('backup_reports')) ? 'backup_reports' : 'reports';
        $hasPath = Schema::hasColumn($table, 'path');
        $hasComplaint = Schema::hasColumn($table, 'complaint_id');

        $rows = '';
        $storedCircles = $this->storedCircleBodies($reports);
        if ($reports->count() > 0) {
            foreach ($reports as $list) {
                $status = $list->status ?: '-';
                $userName = e($list->outlet_name ?: $list->first_name ?: 'User');
                $userMobile = e($list->mobile_number ?: '-');
                $userId = e($list->user_id ?: '-');
                $dt = e($list->transaction_date ?: $list->created_at);
                $mode = $this->modeCellHtml($list, $hasPath);
                $opId = e($list->operator_id ?: '-');
                $reqId = e($list->request_order_id ?: '-');
                $st = e($status);
                $orderId = e($list->order_id ?: ('R' . $list->id));
                $providerReq = trim((string) ($list->provider_req_id ?? ''));
                $providerTx = trim((string) ($list->provider_txid ?? ''));
                $providerRecharge = trim((string) ($list->provider_recharge_id ?? ''));
                if ($providerReq !== '' || $providerTx !== '' || $providerRecharge !== '') {
                    $idCell = '<span>Order: ' . $orderId . '</span>'
                        . '<span>Txn: ' . e($providerTx !== '' ? $providerTx : ($list->operator_id ?: '-')) . '</span>'
                        . '<span>Recharge: ' . e($providerRecharge !== '' ? $providerRecharge : '-') . '</span>';
                    if ($providerReq !== '' && $providerReq !== (string) $list->order_id) {
                        $idCell .= '<span>Req: ' . e($providerReq) . '</span>';
                    }
                } else {
                    $idCell = '<span>' . $opId . '</span><span>' . $reqId . '</span>';
                }

                $action = '<div class="recharge-action-cell">'
                    . $this->actionStageHtml($list)
                    . '<div class="recharge-action-btns">'
                    . $this->editStatusButtonHtml($list)
                    . '<a href="javascript:void(0)" id="' . e($list->order_id) . '" data-report-id="' . e($list->id) . '" class="btn btn-soft-info checkApilog" title="API Log"><i class="ri-file-list-line"></i></a>'
                    . '<a href="javascript:void(0)" data-report-id="' . e($list->id) . '" data-order-id="' . e($list->order_id) . '" class="btn btn-soft-warning checkCallback" title="Check Callback"><i class="ri-broadcast-line"></i></a>';

                if ($hasComplaint && !empty($list->complaint_id)) {
                    $action .= '<a id="' . e($list->complaint_id) . '" class="btn btn-soft-danger editComplaint" title="Complaint"><i class="ri-customer-service-2-line"></i></a>';
                }

                $action .= '</div></div>';

                $rows .= '<tr>
                    <td><span class="recharge-order-id">' . $orderId . '</span><span class="recharge-row-id">#' . e($list->id) . '</span></td>
                    <td class="recharge-date">' . $dt . '</td>
                    <td class="recharge-user">
                        <span class="recharge-user-name">' . $userName . '</span>
                        <span class="recharge-user-meta">' . $userMobile . ' · ID:' . $userId . '</span>
                    </td>
                    <td>' . e($list->provider_name ?: '-') . '</td>
                    <td>' . e($this->historyStateName($list, $table, $storedCircles)) . '</td>
                    <td class="recharge-number">' . e($list->number ?: '-') . '</td>
                    <td class="text-end recharge-amount">' . (function_exists('recharge_report_money') ? recharge_report_money($list->total_amount ?? 0) : number_format((float) ($list->total_amount ?? 0), 2)) . '</td>
                    <td class="text-end recharge-commission">' . $this->commissionSplitHtml($list) . '</td>
                    <td class="text-end recharge-debit">' . (function_exists('recharge_report_money') ? recharge_report_money($list->amount ?? 0) : number_format((float) ($list->amount ?? 0), 2)) . '</td>
                    <td class="text-end recharge-balance">' . (function_exists('recharge_report_money') ? recharge_report_money($list->closing_balance ?? 0) : number_format((float) ($list->closing_balance ?? 0), 2)) . '</td>
                    <td>' . report_status_html($status, $list->id) . '</td>
                    <td>' . e($list->api_name ?: '-') . '</td>
                    <td class="recharge-ids">' . $idCell . '</td>
                    <td>' . $mode . '</td>
                    <td>' . $action . '</td>
                </tr>';
            }
        } else {
            $rows = '<tr><td colspan="15" class="text-center text-muted py-4">No data available in table</td></tr>';
        }

        $fromEntry = $total ? ($offset + 1) : 0;
        $toEntry = min($offset + $limit, $total);

        return response()->json([
            'type' => 'success',
            'rows' => $rows,
            'summary' => [
                'success_amt' => number_format((float) ($summaryRows->success_amt ?? 0), 2),
                'success_cnt' => (int) ($summaryRows->success_cnt ?? 0),
                'success_com' => number_format((float) ($summaryRows->success_com ?? 0), 2),
                'pending_amt' => number_format((float) ($summaryRows->pending_amt ?? 0), 2),
                'pending_cnt' => (int) ($summaryRows->pending_cnt ?? 0),
                'failure_amt' => number_format((float) ($summaryRows->failure_amt ?? 0), 2),
                'failure_cnt' => (int) ($summaryRows->failure_cnt ?? 0),
                'refunded_amt' => number_format((float) ($summaryRows->refunded_amt ?? 0), 2),
                'refunded_cnt' => (int) ($summaryRows->refunded_cnt ?? 0),
            ],
            'pagination' => [
                'page' => $page,
                'show' => $limit,
                'total' => $total,
                'from' => $fromEntry,
                'to' => $toEntry,
                'last_page' => max(1, (int) ceil($total / max($limit, 1))),
            ],
        ]);
    }

    public function downloadModern(Request $post)
    {
        $this->correctLegacyCircles($post);
        $reports = $this->rechargeReportBaseQuery($post)
            ->select(
                'r.*',
                'u.outlet_name',
                'u.first_name',
                'u.mobile_number',
                'p.provider_name',
                'a.api_name',
                'st.state_name as circle_name'
            )
            ->orderByDesc('r.id')
            ->limit(5000)
            ->get();

        $filename = 'recharge-report-' . date('Ymd-His') . '.csv';
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ];

        $table = ((int) ($post->tbl_type ?? 0) === 1 && Schema::hasTable('backup_reports')) ? 'backup_reports' : 'reports';
        $callback = function () use ($reports, $table) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Recharge ID', 'Date Time', 'User', 'Operator', 'State', 'Number', 'Recharge', 'Retailer Commission', 'DT Commission', 'MD Commission', 'Debit', 'Balance', 'Status', 'API', 'Operator ID', 'Mode']);
            $storedCircles = $this->storedCircleBodies($reports);
            foreach ($reports as $list) {
                fputcsv($out, [
                    $list->order_id ?: ('R' . $list->id),
                    $list->transaction_date ?: $list->created_at,
                    trim(($list->outlet_name ?: $list->first_name ?: 'User') . ' / ' . ($list->mobile_number ?: '')),
                    $list->provider_name,
                    $this->historyStateName($list, $table, $storedCircles),
                    $list->number,
                    $list->total_amount,
                    $list->commission,
                    $list->dt_commission ?? 0,
                    $list->md_commission ?? 0,
                    $list->amount,
                    $list->closing_balance,
                    $list->status,
                    $list->api_name,
                    $list->operator_id,
                    $this->modeLabel($list),
                ]);
            }
            fclose($out);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function fetchAll(Request $post)

    {

        $rules = array(

            'page' => 'required|numeric',

            'limit' => 'required|numeric',

            'tbl_type' => 'required|numeric',

            'service_id' => 'required|numeric',

            'provider_id' => 'required|numeric',

            'api_id' => 'required|numeric',

            'status' => 'required',

            'user_id' => 'numeric',

        );



        $validator = \Validator::make($post->all(), array_reverse($rules));

        if ($validator->fails()) {

            foreach ($validator->errors()->messages() as $key => $value) {

                $error = $value[0];

            }

            return '<h4 class="text-center text-secondary my-3">'.$error.'</h4>';

        }



        if($post->page){

            $page = $post->page; 

        }else{

            $page = 1; 

        }



        if($post->limit){

            if($post->limit <= 50){

                $limit = $post->limit; 

            }else{

                $limit = 10;  

            }

        }else{

            $limit = 10; 

        }



        if($post->user_id ==0){

            $post->user_id = '';

        }



        if($post->status =="All"){

            $post->status = '';

        }



        if($post->service_id == 0){

            $post->service_id = '';

        }



        if($post->provider_id == 0){

            $post->provider_id = '';

        }



        if($post->api_id == 0){

            $post->api_id = '';

        }


        if($post->complaint_id != 0){
            $complaint_id = [['complaint_id', '!=', 0]];
        }else{
            $complaint_id = [['status', 'like', '%' . '' . '%']];
        }



        // 'service_id' => 'required|numeric',

        //     'provider_id' => 'required|numeric',

        //     'api_id' => 'required|numeric',

        //     'status' => 'required',



        if($post->from_date){

            $from_date = $post->from_date." 00:00:00";

            $to_date = $post->to_date." 23:59:59";

            if($post->tbl_type == 0){

                $table = "reports";

            }else{

                $table = "backup_reports";

            }

            // if($post->user_id == ""){

            //     $user_id = 1;

            // }else{

            //     $user_id = $post->user_id;

            // }

        }else{

            $from_date = Carbon::today()->format('Y-m-d')." 00:00:00";

            $to_date = Carbon::today()->format('Y-m-d')." 23:59:59";

            $table = "reports";

            //$user_id = Session::get('user_id');

        }

        

        $start= ($page-1) * $limit;

        $total_row = DB::table($table)

            ->whereBetween('created_at', [$from_date,$to_date])

            ->where('user_id', 'like', '%' . $post->user_id . '%')

            ->where('order_id', 'like', '%' . $post->order_id . '%')

            ->where('number', 'like', '%' . $post->number . '%')

            ->where('service_id', 'like', '%' . $post->service_id . '%')

            ->where('provider_id', 'like', '%' . $post->provider_id . '%')

            ->where('api_id', 'like', '%' . $post->api_id . '%')

            ->where('status', 'like', '%' . $post->status . '%')
            
            ->where($complaint_id)

            ->where('transaction_type', ['Recharge'])

            //->where('transaction_type', $post->tr_type)

            //->whereNotIn('transaction_type',['Commission','Recharge','Reverse Commission','Refund','Money Transfer'])

            ->orderBy('id', 'DESC')

            ->get();

        $total_row_count = $total_row->count();

        $total_pages = ceil($total_row_count / $limit);

        $page_link = '';

        for ($i1=1; $i1<=$total_pages; $i1++) {

            if($page == $i1){

                $act = "active";

                $d = "";

            }else{

                $act = "";

                $d = 'onclick="tableSearch('.$i1.')"';

            }

            $page_link .= '<li class="page-item "><a href="javascript:void(0)" class="page-link '.$act.'" '.$d.'>'.$i1.'</a></li>';

        };

        //$transaction_type = "'Transfer Money'";

        

        $list = DB::table($table)

            ->whereBetween('created_at', [$from_date,$to_date])

            ->where('user_id', 'like', '%' . $post->user_id . '%')

            ->where('order_id', 'like', '%' . $post->order_id . '%')

            ->where('number', 'like', '%' . $post->number . '%')

            ->where('service_id', 'like', '%' . $post->service_id . '%')

            ->where('provider_id', 'like', '%' . $post->provider_id . '%')

            ->where('api_id', 'like', '%' . $post->api_id . '%')

            ->where('status', 'like', '%' . $post->status . '%')

            ->where($complaint_id)

            ->where('transaction_type', ['Recharge'])

            ->orderBy('id', 'DESC')

            ->offset($start)

            ->limit($limit)

            ->get();

        $list_count = $list->count();

        $report_s = DB::table('reports')->whereBetween('created_at', [$from_date,$to_date])
        ->where('transaction_type', 'Recharge')
        ->where('status', 'Success')
        ->get();
        $report_p = DB::table('reports')->whereBetween('created_at', [$from_date,$to_date])
            ->where('transaction_type', 'Recharge')
            ->where('status', 'Pending')
            ->get();
        $report_f = DB::table('reports')->whereBetween('created_at', [$from_date,$to_date])
            ->where('transaction_type', 'Recharge')
            ->where('status', 'Failed')
            ->get();
        $report_r = DB::table('reports')->whereBetween('created_at', [$from_date,$to_date])
            ->where('transaction_type', 'Refund')
            ->where('status', 'Success')
            ->get();

        //$success_count = DB::table($table)->whereBetween('created_at', [$from_date,$to_date])->get()->count();

        //$success_amount = 0;

        $output = '';

		if ($list->count() > 0) {

			$output .= '<div class="row p-0 m-0">
                <div class="col-3 border border-success text-success" style="border-radius: 25px;padding: 10px;padding-right: 5px;padding-left: 5px;"><b>Success : </b> <span class="lblSuccessAmount">' . $report_s->sum('total_amount') .'</span> (<span class="lblSuccessTxns">'.$report_s->count().'</span>)</div>
                <div class="col-3 border border-warning text-warning" style="border-radius: 25px;padding: 10px;padding-right: 5px;padding-left: 5px;"><b>Pending : </b> <span class="lblPendingAmount">' . $report_p->sum('total_amount') .'</span> (<span class="lblPendingTxns">'.$report_p->count().'</span>)</div>
                <div class="col-3 border border-danger text-danger" style="border-radius: 25px;padding: 10px;padding-right: 5px;padding-left: 5px;"><b>Failure : </b> <span class="lblFailureAmount">' . $report_f->sum('total_amount') .'</span> (<span class="lblFailureTxns">'.$report_f->count().'</span>)</div>
                <div class="col-3 border border-primary text-primary" style="border-radius: 25px;padding: 10px;padding-right: 5px;padding-left: 5px;"> <b>Refunded : </b> <span class="lblRefundedAmount">' . $report_r->sum('total_amount') .'</span> (<span class="lblRefundedTxns">'.$report_r->count().'</span>)</div>
            </div></br>';
			$output .= '<div class="table-responsive">';

            $output .= '<div class="row">

                    <div class="col-sm-1">

                        <select class="form-select mb-3 page_limit" aria-label="Page Limit" id="page_limit">

                            <option ' . ($limit == "5" ? "selected" : "") . ' value="5">5</option>

                            <option ' . ($limit == "10" ? "selected" : "") . ' value="10" >10</option>

                            <option ' . ($limit == "15" ? "selected" : "") . ' value="15">15</option>

                            <option ' . ($limit == "25" ? "selected" : "") . ' value="25">25</option>

                            <option ' . ($limit == "50" ? "selected" : "") . ' value="50">50</option>

                        </select>

                    </div>

                    <div class="col-sm-9">

                        </br>

                    </div>

                    

                    <div class="col-sm-2">

                        <input type="text" class="form-control" id="searchValueTable" placeholder="Enter Search Value">

                    </div>

                </div><br>';

            $output .= '<table class="table table-bordered table-nowrap" id="pagination_table"><thead>

              <tr>

                <th>ID</th>

                <th>User Details</th>

                <th>Trasaction Details</th>

                <th>Amount</th>

                <th>Total Amount</th>

                <th>Operator Id</th>

                <th>Status</th>

                <th>Commission</th>

                <th>Charges</th>

                <th>Complaint</th>

                <th>Opening</th>

                <th>Closing</th>

                <th>Action</th>

              </tr>

            </thead>

            <tbody>';

            $i=$start + 1;

			foreach ($list as $list) {

                $provider = DB::table('providers')->where('id', $list->provider_id)->first(['provider_name']);



                $service = DB::table('services')->where('id', $list->service_id)->first(['service_name']);
                $state = DB::table('states')->where('id', $list->state_id)->first(['state_name']);
                if($state){
                    $state = $state->state_name;
                }else{
                    $state = "No State";
                }

                $api = DB::table('apis')->where('id', $list->api_id)->first(['api_name'])->api_name;

                //$b_api = DB::table('apis')->where('id', $list->api_id)->first(['api_name'])->api_name;

                if($list->complaint_id == 0){

                    $complaint  = 'NO';

                    $complaint_bg  = 'info';

                    $complaint_text  = '';

                }else{

                    $complaint  = 'YES';

                    $complaint_bg  = 'danger';

                    $complaint_text = '<a id="' . $list->complaint_id . '" class="badge text-bg-secondary editComplaint"><i class="ri-pencil-fill align-bottom"></i> Edit</a>';

                }

                // if(!$b_api){

                //     $b_api = "NO API";

                // }

                if(!$api){

                    $api = "NO API";

                }

                if(!$service){

                    $service = "NO SERVICE";

                }

                if(!$provider){

                    $provider = "NO provider";

                }

                $user_dt = DB::table('users')->where('id', $list->user_id)->first();

                if($user_dt){

                    $user_dt_first_name = $user_dt->first_name;

                    $user_dt_middle_name = $user_dt->middle_name;

                    $user_dt_last_name = $user_dt->last_name;

                    $user_dt_outlet_name = $user_dt->outlet_name;

                    $user_dt_mobile_number = $user_dt->mobile_number;

                }else{

                    $user_dt_first_name = "-";

                    $user_dt_middle_name = "";

                    $user_dt_last_name = "";

                    $user_dt_outlet_name = "-";

                    $user_dt_mobile_number = "-";

                }



                if($list->status == "Success"){

                    $bg = "success";

                    $inr = "green";

                }elseif ($list->status == "Failed") {

                    $bg = "danger";

                    $inr = "red";

                }else if ($list->status == "Pending"){

                    $bg = "warning";

                    $inr = "black";

                }else if ($list->status == "Refunded"){

                    $bg = "secondary";

                    $inr = "blue";

                }else if ($list->status == "Under Process"){

                    $bg = "primary";

                    $inr = "blue";        

                }else{

                    $bg = "dark";

                    $inr = "black";

                }

				$output .= '<tr>

                <td>' . $i . '</td>

                <td>

                    Name : '.$user_dt_first_name.' '.$user_dt_middle_name.' '.$user_dt_last_name.' </br>

                    Outlet Name : ' . $user_dt_outlet_name . ' </br>

                    Mobile No. : ' . $user_dt_mobile_number . ' </br>

                </td>

                <td style="text-transform: uppercase;">

                    Req Order Id : '.$list->request_order_id.' </br>

                    Order Id : '.$list->order_id.' </br>

                    Txn ID : '.e((string) (($list->provider_txid ?? '') !== '' ? $list->provider_txid : ($list->operator_id ?: '-'))).' </br>

                    Recharge ID : '.e((string) (($list->provider_recharge_id ?? '') !== '' ? $list->provider_recharge_id : '-')).' </br>

                    Date/Time : '.$list->transaction_date.' </br>

                    Number : ' . $list->number . ' </br>

                    ' . $provider->provider_name . ' - ' . $state . '

                    - ' . $service->service_name . ' -  '.$list->path.' - ('.$list->ip_address.')</br>

                    API : ' . $api . ' </br>

                    ' . e((string) ($list->remark ?? '')) . '

                </td>

                <td style="color: '.$inr.';font-size: 18px;"> ₹ ' . round($list->amount, 2) . '</td> 

                <td style="color: '.$inr.';font-size: 18px;"> ₹ ' . round($list->total_amount, 2) . '</td> 

                <td>

                    <input onchange="changeOperatorId('.$list->id.')" id="input_operator_id_'.$list->id.'" class="form-control" type="text" value="' . $list->operator_id . '" >

                </td>

                <td>

                    ' . report_status_html($list->status, $list->id) . '

                </td>

                <td style="text-transform: uppercase;">

                    USER : ₹ '.round($list->commission, 2).' </br>

                    DT : ₹ '.round($list->dt_commission, 2).' </br>

                    MD : ₹ ' . round($list->md_commission, 2) . ' </br>

                    WT : ₹ ' . round($list->wt_commission, 2) . ' </br>

                </td>

                <td style="text-transform: uppercase;">

                    USER : ₹ '.round($list->charges, 2).' </br>

                </td>

                <td>

                    <span class="badge rounded-pill text-bg-'.$complaint_bg.'">' . $complaint . '</span>

                    ' . $complaint_text . '

                    

                </td>

                

                <td> ₹ ' . $list->opening_balance . '</td>

                <td> ₹ ' . $list->closing_balance . '</td>

                <td>
                    ' . $this->actionStageHtml($list) . '
                    <div class="mt-1">
                    ' . $this->editStatusButtonHtml($list, [
                        'provider' => is_object($provider) ? (string) ($provider->provider_name ?? '-') : (string) $provider,
                        'circle' => (string) $state,
                        'user' => (string) ($user_dt_outlet_name ?: $user_dt_first_name ?: '-'),
                        'api' => (string) $api,
                    ], 'badge text-bg-secondary btn-edit-status', '<i class="ri-pencil-fill align-bottom"></i> Edit') . '

                    <a id="' . $list->order_id . '" class="badge text-bg-info checkApilog"><i class="ri-file-list-line align-bottom"></i> Api Log</a>

                    <a href="javascript:void(0)" data-report-id="' . e($list->id) . '" data-order-id="' . e($list->order_id) . '" class="badge text-bg-warning checkCallback"><i class="ri-broadcast-line align-bottom"></i> Callback</a>
                    </div>
                </td>



              </tr>';

              $i++;

			}

			$output .= '</tbody></table>';

			$output .= '<div class="row">

                <div class="col-sm-2">

                        <span>Showing '.($start + 1).' to '.($start + $list_count).' of '.$list_count.' entries ('.$total_row_count.' entries)</span>

                </div>

                <div class="col-sm-6">

                <br>

                </div>

                <div class="col-sm-4">

                        <nav aria-label="Page navigation example">

                        <ul class="pagination">

                            <li class="page-item '.($page  == 1 || $page  == 0 ? "disabled" : "").'">

                                <a class="page-link" href="javascript:void(0)" onclick="tableSearch('.($page - 1).')">← &nbsp; Prev</a>

                            </li>

                                '.$page_link.'

                            <li class="page-item '.($page + 1 == $i1 ? "disabled" : "").'">

                                <a class="page-link" href="javascript:void(0)" onclick="tableSearch('.($page + 1 == $i1 ? $page : $page + 1).')">Next &nbsp; →</a>

                            </li>

                        </ul>

                    </nav>

                </div>

            </div><br>';



            $output .= '</div>';

            echo $output;

		} else {

			echo '<h4 class="text-center text-secondary my-3">No record found</h4>';

		}

        

    }

  

  

  

  	public function fetchAllExport(Request $post)

    {

        // Define the name of the output file

        $fileName = rand(100000,9999999).'.csv';


        if($post->user_id ==0){

            $post->user_id = '';

        }



        if($post->status =="All"){

            $post->status = '';

        }



        if($post->service_id == 0){

            $post->service_id = '';

        }



        if($post->provider_id == 0){

            $post->provider_id = '';

        }



        if($post->api_id == 0){

            $post->api_id = '';

        }

        if($post->from_date){

            $from_date = $post->from_date." 00:00:00";

            $to_date = $post->to_date." 23:59:59";

            if($post->tbl_type == 0){

                $table = "reports";

            }else{

                $table = "backup_reports";

            }
        }


        $response = new StreamedResponse(function() use ($fileName,$post,$from_date,$to_date,$table) {
            $handle = fopen('php://output', 'w');

            // Add CSV headers
            fputcsv($handle, [
                'Full Name',
                'Outlet Name',
                'Outlet No',
                'User Id',
                'Req Order Id',
                'Order Id',
                'Date/Time',
                'Number',
                'Provider Name',
                'Service',
                'Api Name',
                'Amount',
                'Total Amount',
                'Commission',
                'Status',
                'Opening',
                'Closing',
                'Path',
                'IP Address',
            ]);
            DB::table($table)

            ->whereBetween('created_at', [$from_date,$to_date])

            ->where('user_id', 'like', '%' . $post->user_id . '%')

            ->where('order_id', 'like', '%' . $post->order_id . '%')

            ->where('number', 'like', '%' . $post->number . '%')

            ->where('service_id', 'like', '%' . $post->service_id . '%')

            ->where('provider_id', 'like', '%' . $post->provider_id . '%')

            ->where('api_id', 'like', '%' . $post->api_id . '%')

            ->where('status', 'like', '%' . $post->status . '%')

            ->where('transaction_type', ['Recharge'])
            ->orderBy('id', 'DESC')
            ->chunk(200, function($rows) use ($handle) {

                foreach ($rows as $list) {
                    $user_dt = DB::table('users')->where('id', $list->user_id)->first();
                    fputcsv($handle, [

                        $user_dt->first_name." ".$user_dt->middle_name." ".$user_dt->last_name,
                        $user_dt->outlet_name,
                        $user_dt->mobile_number,
                        $user_dt->id,
                        $list->request_order_id,
                        $list->order_id,
                        $list->transaction_date,
                        $list->number,
                        DB::table('providers')->where('id', $list->provider_id)->first(['provider_name'])->provider_name,
                        DB::table('services')->where('id', $list->service_id)->first(['service_name'])->service_name,
                        DB::table('apis')->where('id', $list->api_id)->first(['api_name'])->api_name,
                        round($list->amount, 2),
                        round($list->total_amount, 2),
                        round($list->commission, 2),
                        $list->status,
                        $list->opening_balance,
                        $list->closing_balance,
                        $list->path,
                        $list->ip_address,
                       

                    ]);

                }

            });
            fclose($handle);
        });

        $response->headers->set('Content-Type', 'text/csv');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $fileName . '"');

        return $response;

    }



    public function searchUuser(Request $post)

    {

        $keyword = trim((string) $post->keyword);
        $user = collect();

        if ($keyword !== '') {

            $user = DB::table('users')
            ->where('deleted_at', 0)
            ->where(function ($q) use ($keyword) {
                $q->where('mobile_number','LIKE','%'.$keyword.'%')
                ->orWhere('email_address','LIKE','%'.$keyword.'%')
                ->orWhere('outlet_name','LIKE','%'.$keyword.'%')
                ->orWhere('first_name','LIKE','%'.$keyword.'%')
                ->orWhere('last_name','LIKE','%'.$keyword.'%');
            })
            ->limit(25)
            ->get(['id','first_name','middle_name','last_name','outlet_name','mobile_number']);

        }

        return response()->json([

            'users' => $user

        ]);

    }



    public function getProvider(Request $post)

    {

        $rules = array(

            'service_id' => 'required|numeric',

        );



        $validator = \Validator::make($post->all(), array_reverse($rules));

        if ($validator->fails()) {

            foreach ($validator->errors()->messages() as $key => $value) {

                $error = $value[0];

            }

            return response()->json([

                'error_msg' => $error,

                'error' => 1,

            ]);

        }



        $provider = DB::table('providers')->where('service_id', $post->service_id)->where('deleted_at', '!=' , 1)->get(['provider_name','id']);

        return response()->json([

            'data' => $provider,

            'error_msg' => 'Fatch Successfuly.',

            'error' => 0,

        ]);



    }



    public function getApis()

    {

        $apis = DB::table('apis')->where('deleted_at', '!=' , 1)->get(['api_name','id']);

        return response()->json([

            'data' => $apis,

            'error_msg' => 'Fatch Successfuly.',

            'error' => 0,

        ]);

    }



    public function changeOperatorId(Request $post)

    {



        $rules = array(

            'id' => 'required|numeric',

            'operator_id' => 'required',

        );



        $validator = \Validator::make($post->all(), array_reverse($rules));

        if ($validator->fails()) {

            foreach ($validator->errors()->messages() as $key => $value) {

                $error = $value[0];

            }

            return response()->json([

                'error_msg' => $error,

                'error' => 1,

            ]);

        }



        $report = DB::table('reports')->where('id', $post->id)->update(['operator_id' => $post->operator_id]);

        if($report){

            return response()->json([

                'error_msg' => 'Change Successfuly.',

                'error' => 0,

            ]);

        }else{

            return response()->json([

                'error_msg' => 'Somethng went wrong.',

                'error' => 1,

            ]);

        }

    }

    public function getComplaint(Request $post) {



        $rules = array(

            'id' => 'required|numeric',

        );



        $validator = \Validator::make($post->all(), array_reverse($rules));

        if ($validator->fails()) {

            foreach ($validator->errors()->messages() as $key => $value) {

                $error = $value[0];

            }

            return response()->json([

                'error_msg' => $error,

                'error' => 1,

            ]);

        }

        $complaint = DB::table('complaints')->where('id', $post->id)->first();

        if($complaint){

            return response()->json([

                'data' => $complaint,

                'error_msg' => 'Fatch Successfuly.',

                'error' => 0,

            ]);

        }else{

            $data['error'] = 0;

            $data['error_msg'] = "Something went wrong!";

            return response()->json( $data);

        }

        

    }

    public function updateComplaint(Request $post) {

        $rules = array(

            'id' => 'required|numeric',

            'remark' => 'required|string|max:255',

            'status' => 'required|in:Closed,Sloved,Under Review',

        );



        $validator = \Validator::make($post->all(), array_reverse($rules));

        if ($validator->fails()) {

            foreach ($validator->errors()->messages() as $key => $value) {

                $error = $value[0];

            }

            return response()->json([

                'message' => $error,

                'type' => 'error',

            ]);

        }



        $complaint = DB::table('complaints')->where('id', $post->id)->first();

        if($complaint){

            if($post->status == "Sloved"){

                DB::beginTransaction();
                try {
                $report = DB::table('reports')->where('id', $complaint->report_id)->lockForUpdate()->first();
                if (! $report) {
                    DB::rollBack();

                    return response()->json([
                        'message' => 'reports record not found',
                        'type' => 'error',
                    ]);
                }

                $api_result['status'] = "Refunded";

                $api_result['operator_id'] = "";

                ////$update['api_operator_id'] = "";

                $api_result['remark'] = "Recharge Refunded For Rs. ".$report->total_amount." Number ".$report->number;

                $api_result['api_partner_order_id'] = $report->api_partner_order_id;

                $api_result['order_id'] = $report->order_id;

                DB::table('reports')->where('id', $report->id)->update($api_result);

                $this->refund_row($report->id);

                $this->ReverseCommission($report->id);

                DB::table('reports')->where('id', $complaint->report_id)->update([

                    'complaint_id' => 0

                ]);
                DB::commit();
                } catch (\Throwable $e) {
                    DB::rollBack();

                    $message = 'Unable to refund this complaint. Please try again.';
                    if ($e instanceof \RuntimeException && str_starts_with($e->getMessage(), 'Wallet')) {
                        $message = $e->getMessage();
                    }

                    return response()->json([
                        'message' => $message,
                        'type' => 'error',
                    ]);
                }



                //////Send Sms By Cron Job Start

                //Recharge Refund {NUMBER} Amt {AMOUNT}.00 Oprater {OPERATOR} OPID   Txid {ORDER_ID}.Your current balance is {CURRENT_BALNCE}.00 Thanks! 

                $user_data = DB::table('users')->where('id', $report->user_id)->first(['id','first_name','mobile_number','wallet_balance']);

                $slug = 'recharge_refund';

                $sms_tmp = DB::table('sms_templates')->where('slug', $slug)->first(['template_id','content','status']);

                $content = $sms_tmp->content;

                $content = str_replace('{NAME}', '' . $user_data->first_name . '', $content);

                $content = str_replace('{NUMBER}', '' . $report->number . '', $content);

                $content = str_replace('{AMOUNT}', '' . $report->total_amount . '', $content);

                $content = str_replace('{ORDER_ID}', '' . $report->order_id . '', $content);

                $content = str_replace('{OPERATOR}', '' . Str::upper(DB::table('providers')->where('id', $report->provider_id)->first(['provider_name'])->provider_name) . '', $content);

                $content = str_replace('{CURRENT_BALANCE}', '' . $user_data->wallet_balance . '', $content);

                Common::sendQueuedWhatsapp($slug, $user_data->id, (string) $user_data->mobile_number, $content, $sms_tmp);

                //////Send Sms By Cron Job End

            }else if($post->status == "Closed"){

                DB::table('reports')->where('id', $complaint->report_id)->update([

                    'complaint_id' => 0

                ]);

            }else{

                DB::table('reports')->where('id', $complaint->report_id)->update([

                    'complaint_id' => $complaint->id

                ]);

            }

            try {

                $complaint_u = DB::table('complaints')->where('id', $complaint->id)->update([

                    'decision_by' =>Session::get('user_id'),

                    'decision_remark' => $post->remark,

                    'status' => $post->status,

                    'decision_date' => Carbon::now(),

                    'updated_at' => Carbon::now()

                ]);

                return response()->json([

                    'message' => 'Update Successfuly.',

                    'type' => 'success',

                ]);

            } catch (\Throwable $th) {

                return response()->json(array(

                    'type' => 'error',  

                    'message' => $th

                )); 

            }

        }else{

            return response()->json([

                'message' => 'complaint record not found',

                'type' => 'error',

            ]);

        }

    }





    public function refund_row($report){
        $reportId = is_object($report) ? ($report->id ?? 0) : $report;
        $locked = DB::table('reports')->where('id', $reportId)->lockForUpdate()->first();
        if (! $locked || \Helper::provenRechargeDebit($locked) <= 0 || $this->settledRefundNet($locked) > 0) {
            return 0;
        }

        $report = $locked;
        $user = DB::table('users')->where('id', $report->user_id)->lockForUpdate()->first();
        $credit = \Helper::provenRechargeDebit($report);
        if ($credit <= 0 || ! $user) {
            return 0;
        }

        //$this->Ptd($user);

        $refund['user_id'] = $user->id;

        $refund['parent__Id'] = $report->id;

        $refund['order_id'] = $report->order_id;

        $refund['number'] = $report->number;

        $refund['amount'] = $report->amount;

        $refund['total_amount'] = $report->total_amount;  

        $refund['admin_commission'] = $report->admin_commission;

        $refund['api_commission'] = $report->api_commission;

        $refund['commission'] = $report->commission;

        $refund['fund_type'] = "Credit";

        $refund['transaction_type'] = "Refund";

        $refund['provider_id'] = $report->provider_id;

        $refund['service_id'] = $report->service_id;

        $refund['api_id'] = $report->api_id;

        $refund['remark'] = "Refund For Rs. ".$report->total_amount." Number ".$report->number;

        $refund['status'] = "Success";

        $refund['path'] = $report->path;

        $refund['ip_address'] = $report->ip_address;

        $refund['amount'] = $credit;
        $refund['opening_balance'] = $user->wallet_balance;

        DB::table('users')->where('id', $report->user_id)->increment('wallet_balance', $credit);

        $user = DB::table('users')->where('id',$report->user_id)->first();

        $refund['closing_balance'] = $user->wallet_balance;  

        $refund['transaction_date'] = Carbon::now().":".rand(111,999);

        $refund['created_at'] = Carbon::now();    

        $refund['updated_at'] = Carbon::now();                  

        DB::table('reports')->insertGetId($refund);

        return $credit;

     }







     public function updateStatus(Request $post) {

        $requested = (string) $post->status;
        if ($requested === 'Failure') {
            $requested = 'Failed';
        }
        if ($requested === 'Force Success') {
            $requested = 'Success';
        }

        $rules = array(
            'id' => 'required|numeric',
            'operator_id' => 'max:255',
            'status' => 'required',
        );

        $validator = \Validator::make($post->all(), array_reverse($rules));
        if ($validator->fails()) {
            foreach ($validator->errors()->messages() as $key => $value) {
                $error = $value[0];
            }
            return response()->json([
                'message' => $error,
                'type' => 'error',
            ]);
        }

        if (!in_array($requested, ['Pending', 'Success', 'Failed', 'Refunded'], true)) {
            return response()->json([
                'message' => 'Please select Pending, Success or Failure.',
                'type' => 'error',
            ]);
        }

        $report = DB::table('reports')->where('id', $post->id)->first();
        if (!$report) {
            return response()->json([
                'message' => 'reports record not found',
                'type' => 'error',
            ]);
        }

        try {
            $current = (string) $report->status;
            if ($current === 'Failure') {
                $current = 'Failed';
            }
            if (in_array($current, ['Under Process', 'Under Proces', 'Processing'], true)) {
                $current = 'Pending';
            }

            $wasSuccess = $current === 'Success';
            $wasFailed = in_array($current, ['Failed', 'Refunded'], true);
            $wasPending = $current === 'Pending';
            $credited = 0.0;
            $refundState = '';

            $this->ensureManualColumn();
            DB::beginTransaction();
            $locked = DB::table('reports')->where('id', $report->id)->lockForUpdate()->first();
            if (! $locked) {
                DB::rollBack();

                return response()->json([
                    'message' => 'reports record not found',
                    'type' => 'error',
                ]);
            }

            if ($requested === 'Success') {
                DB::table('reports')->where('id', $locked->id)->update($this->manualStatusPayload([
                    'status' => 'Success',
                    'operator_id' => $post->operator_id,
                    'api_operator_id' => $locked->api_operator_id,
                    'remark' => 'Recharge Successful For Rs. '.$locked->total_amount.' Number '.$locked->number,
                    'updated_at' => Carbon::now(),
                ]));
                if ($wasFailed && $this->settledRefundNet($locked) > 0) {
                    $this->debitRefundBack($locked);
                }
                if (!$wasSuccess && !$this->relatedTxnExists($locked->id, 'Commission')) {
                    $this->SetCommission($locked->id);
                }
            } elseif ($requested === 'Failed') {
                DB::table('reports')->where('id', $locked->id)->update($this->manualStatusPayload([
                    'status' => 'Failed',
                    'operator_id' => $post->operator_id ?: '',
                    'remark' => 'Recharge Failed For Rs. '.$locked->total_amount.' Number '.$locked->number,
                    'updated_at' => Carbon::now(),
                ]));
                if ($wasSuccess) {
                    $this->ReverseCommission($locked->id);
                }
                $credited = $this->refundRetailerIfDue($locked, $refundState);
            } elseif ($requested === 'Pending') {
                DB::table('reports')->where('id', $locked->id)->update($this->manualStatusPayload([
                    'status' => 'Pending',
                    'operator_id' => $post->operator_id ?: $locked->operator_id,
                    'remark' => 'Recharge Pending For Rs. '.$locked->total_amount.' Number '.$locked->number,
                    'updated_at' => Carbon::now(),
                ]));
                if ($wasSuccess) {
                    $this->ReverseCommission($locked->id);
                }
                if ($wasFailed && $this->settledRefundNet($locked) > 0) {
                    $this->debitRefundBack($locked);
                }
            } elseif ($requested === 'Refunded') {
                DB::table('reports')->where('id', $locked->id)->update($this->manualStatusPayload([
                    'status' => 'Refunded',
                    'operator_id' => '',
                    'remark' => 'Recharge Refunded For Rs. '.$locked->total_amount.' Number '.$locked->number,
                    'updated_at' => Carbon::now(),
                ]));
                if ($wasSuccess) {
                    $this->ReverseCommission($locked->id);
                }
                $credited = $this->refundRetailerIfDue($locked, $refundState);
            }
            DB::commit();

            if ($wasFailed && $requested === 'Success') {
                \Helper::recordFailToSuccess($report, 'admin_status', $current.' → Success', 'Admin changed '.$current.' to Success');
            }

            AdminAudit::log('recharge_status', 'report_status', [
                'ref_type' => 'report',
                'ref_id' => $report->id,
                'old' => $current,
                'new' => $requested,
            ]);

            $message = 'Status updated to '.$requested.'.';
            if (! empty($credited) && $credited > 0) {
                $message = 'Status updated to '.$requested.'. ₹'.number_format($credited, 2, '.', '').' returned to the retailer wallet.';
            } elseif ($refundState === 'already') {
                $message = 'Status updated to '.$requested.'. Retailer wallet was already refunded, so it was not credited again.';
            } elseif ($refundState === 'not_debited') {
                $message = 'Status updated to '.$requested.'. This recharge did not debit the wallet, so no refund was added.';
            }

            return response()->json([
                'message' => $message,
                'type' => 'success',
            ]);
        } catch (\Throwable $e) {
            try {
                DB::rollBack();
            } catch (\Throwable $x) {
            }

            $message = 'Unable to update status. Please try again.';
            if ($e instanceof \RuntimeException && str_starts_with($e->getMessage(), 'Wallet')) {
                $message = $e->getMessage();
            }

            return response()->json([
                'message' => $message,
                'type' => 'error',
            ]);
        }
    }

    private function ensureManualColumn(): void
    {
        if (!Schema::hasColumn('reports', 'is_manual')) {
            Schema::table('reports', function ($table) {
                $table->unsignedTinyInteger('is_manual')->default(0)->index();
            });
        }
    }

    private function manualStatusPayload(array $data): array
    {
        $this->ensureManualColumn();
        $data['is_manual'] = 1;

        return $data;
    }

    private function modeLabel($list): string
    {
        $mode = strtoupper((string) (($list->path ?? '') ?: ($list->fund_type ?? 'WEB') ?: 'WEB'));
        if (!empty($list->is_manual)) {
            return trim($mode . ' / MANUAL');
        }

        return $mode;
    }

    private function modeCellHtml($list, bool $hasPath): string
    {
        $raw = strtoupper((string) ($hasPath ? ($list->path ?: '-') : ($list->fund_type ?: 'WEB')));
        $html = '<span class="recharge-mode">' . e($raw) . '</span>';
        if (!empty($list->is_manual)) {
            $html .= '<span class="recharge-mode-manual">MANUAL</span>';
        }

        return $html;
    }

    /**
     * Edit Status button with data-* attrs (avoids broken inline JSON onclick).
     */
    private function editStatusButtonHtml(
        $list,
        array $overrides = [],
        string $class = 'btn btn-soft-primary btn-edit-status',
        string $innerHtml = '<i class="ri-pencil-line"></i>'
    ): string {
        $meta = array_merge([
            'number' => (string) ($list->number ?? '-'),
            'order_id' => (string) ($list->order_id ?: ('R'.$list->id)),
            'row_id' => (string) ($list->id ?? ''),
            'amount' => number_format((float) ($list->total_amount ?? $list->amount ?? 0), 2, '.', ''),
            'provider' => (string) ($list->provider_name ?? '-'),
            'circle' => (string) ($list->circle_name ?? '-'),
            'user' => (string) ($list->outlet_name ?: $list->first_name ?: '-'),
            'api' => (string) ($list->api_name ?? '-'),
            'date' => (string) ($list->transaction_date ?: $list->created_at ?: ''),
        ], $overrides);

        $metaAttr = htmlspecialchars(
            (string) json_encode($meta, JSON_UNESCAPED_UNICODE),
            ENT_QUOTES,
            'UTF-8'
        );

        return '<a href="javascript:void(0)" class="'.e($class).'" title="Edit Status"'
            .' data-id="'.e((string) ($list->id ?? '')).'"'
            .' data-status="'.e((string) ($list->status ?? '')).'"'
            .' data-operator-id="'.e((string) ($list->operator_id ?? '')).'"'
            .' data-meta="'.$metaAttr.'">'
            .$innerHtml
            .'</a>';
    }

    /**
     * Action column: which number + which stage (status / callback).
     */
    private function actionStageHtml($list): string
    {
        $number = trim((string) ($list->number ?? ''));
        $number = $number !== '' ? $number : '-';
        $statusRaw = trim((string) ($list->status ?? ''));
        $status = strtolower($statusRaw);
        $stage = $statusRaw !== '' ? strtoupper($statusRaw) : 'UNKNOWN';
        $cls = 'recharge-stage--muted';

        if ($status === 'success') {
            $stage = 'SUCCESS';
            $cls = 'recharge-stage--success';
            try {
                if (\Helper::isApiPartnerPath($list->path ?? '') && (int) ($list->callback_status ?? 0) !== 1) {
                    $stage = 'SUCCESS · Partner CB Pending';
                    $cls = 'recharge-stage--warn';
                }
            } catch (\Throwable $e) {
            }
        } elseif (in_array($status, ['failed', 'failure'], true)) {
            $stage = 'FAILED';
            $cls = 'recharge-stage--fail';
        } elseif (in_array($status, ['refunded', 'refund'], true)) {
            $stage = 'REFUNDED';
            $cls = 'recharge-stage--refund';
        } elseif (in_array($status, ['pending', 'under proces', 'under process', 'processing'], true)) {
            $hasInboundCb = trim((string) ($list->callback_response ?? '')) !== ''
                && trim((string) ($list->callback_response ?? '')) !== 'null'
                && trim((string) ($list->callback_response ?? '')) !== '[]';
            if ($hasInboundCb) {
                $stage = 'PENDING · Callback In';
                $cls = 'recharge-stage--warn';
            } else {
                $stage = 'PENDING · Waiting Callback';
                $cls = 'recharge-stage--pending';
            }
        }

        return '<div class="recharge-action-meta">'
            .'<div class="recharge-action-number" title="Number">'.e($number).'</div>'
            .'<div class="recharge-action-stage '.e($cls).'" title="Stage">'.e($stage).'</div>'
            .'</div>';
    }

    private function relatedTxnExists($reportId, $type): bool
    {
        return DB::table('reports')
            ->where('parent__Id', $reportId)
            ->where('transaction_type', $type)
            ->exists();
    }

    /**
     * Credit the retailer once for the recharge debit. A balance snapshot that
     * does not exactly match the debit must not block a manual Failure refund.
     */
    private function refundRetailerIfDue(object $report, ?string &$reason = null): float
    {
        if (\Helper::provenRechargeDebit($report) <= 0) {
            $reason = 'not_debited';

            return 0.0;
        }
        if ($this->settledRefundNet($report) > 0) {
            $reason = 'already';

            return 0.0;
        }
        $reason = 'paid';

        return (float) $this->refund_row($report->id);
    }

    private function rechargeWalletWasDebited(object $report): bool
    {
        $amount = round((float) ($report->amount ?? 0), 2);
        $total = round((float) ($report->total_amount ?? 0), 2);
        if ($amount <= 0 && $total <= 0) {
            return false;
        }
        $debited = round((float) ($report->opening_balance ?? 0) - (float) ($report->closing_balance ?? 0), 2);

        return ($amount > 0 && abs($debited - $amount) < 0.02)
            || ($total > 0 && abs($debited - $total) < 0.02);
    }

    /**
     * Real wallet refunds minus real refund reversals.
     * A Refund row whose balance did not increase is not treated as paid.
     */
    private function settledRefundNet(object $report): int
    {
        $rows = DB::table('reports')
            ->where('order_id', $report->order_id)
            ->where('user_id', $report->user_id)
            ->whereIn('transaction_type', ['Refund', 'Refund Reverse'])
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['transaction_type', 'status', 'amount', 'opening_balance', 'closing_balance']);

        $credits = 0;
        $reverses = 0;
        foreach ($rows as $row) {
            if ((string) $row->status !== 'Success') {
                continue;
            }
            $amount = (float) $row->amount;
            $delta = (float) $row->closing_balance - (float) $row->opening_balance;
            if ((string) $row->transaction_type === 'Refund' && abs($delta - $amount) < 0.02) {
                $credits++;
            } elseif ((string) $row->transaction_type === 'Refund Reverse' && abs($delta + $amount) < 0.02) {
                $reverses++;
            }
        }

        return $credits - $reverses;
    }

    private function debitRefundBack($report): void
    {
        $user = DB::table('users')->where('id', $report->user_id)->lockForUpdate()->first();
        if (!$user) {
            throw new \RuntimeException('Wallet user was not found. Status was not changed.');
        }
        $amount = round((float) $report->amount, 2);
        $opening = (float) $user->wallet_balance;
        if ($amount <= 0) {
            return;
        }
        if (round($opening, 2) < $amount) {
            throw new \RuntimeException('Wallet balance is too low to take back the refund. Status was not changed.');
        }
        $debited = DB::table('users')->where('id', $user->id)->where('wallet_balance', '>=', $amount)->decrement('wallet_balance', $amount);
        if (! $debited) {
            throw new \RuntimeException('Wallet balance is too low to take back the refund. Status was not changed.');
        }
        $user = DB::table('users')->where('id', $user->id)->first();
        DB::table('reports')->insert([
            'user_id' => $user->id,
            'parent__Id' => $report->id,
            'order_id' => $report->order_id,
            'number' => $report->number,
            'amount' => $amount,
            'total_amount' => $report->total_amount,
            'commission' => $report->commission,
            'fund_type' => 'Debit',
            'transaction_type' => 'Refund Reverse',
            'provider_id' => $report->provider_id,
            'service_id' => $report->service_id,
            'api_id' => $report->api_id,
            'remark' => 'Refund reversed for Rs. '.$report->total_amount.' Number '.$report->number,
            'status' => 'Success',
            'path' => $report->path,
            'ip_address' => $report->ip_address,
            'opening_balance' => $opening,
            'closing_balance' => $user->wallet_balance,
            'transaction_date' => Carbon::now().':'.rand(111, 999),
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    }





    public function ReverseCommission($report)
    {
        $report = DB::table('reports')->where('id', $report)->first();

        $reports = DB::table('reports')->where('order_id', $report->order_id)->where('total_amount', $report->total_amount)->where('transaction_type', 'Commission')->get();
        if(!$reports){
            return 0;
        }
        //echo "<pre>";print_r($reports);die;
        foreach($reports as $report){
            $alreadyReversed = DB::table('reports')
                ->where('parent__Id', $report->id)
                ->where('transaction_type', 'Reverse Commission')
                ->where('status', 'Success')
                ->exists();
            if ($alreadyReversed) {
                continue;
            }
            $user = DB::table('users')->where('id', $report->user_id)->lockForUpdate()->first();
            if (! $user) {
                throw new \RuntimeException('Wallet user was not found. Status was not changed.');
            }
            $commissionAmount = round((float) $report->commission, 2);
            if ($commissionAmount <= 0) {
                continue;
            }
            if (round((float) $user->wallet_balance, 2) < $commissionAmount) {
                throw new \RuntimeException('Wallet balance is too low to reverse commission. Status was not changed.');
            }
            $data['user_id'] = $report->user_id;

             $data['parent__Id'] = $report->id;

             $data['order_id'] = $report->order_id;

             $data['number'] = $report->number;

             $data['amount'] = $report->amount;

             $data['total_amount'] = $report->total_amount;  

             $data['commission'] = $report->commission;

             $data['fund_type'] = "Debit";

             $data['transaction_type'] = "Reverse Commission";

             $data['provider_id'] = $report->provider_id;

             $data['service_id'] = $report->service_id;

             $data['api_id'] = $report->api_id;

             $data['remark'] = "Reverse Commission For Rs. ".$report->total_amount." Number ".$report->number." Recharge Refunded";

             $data['status'] = "Success";

             $data['path'] = $report->path;

             $data['ip_address'] = $report->ip_address;

             $data['opening_balance'] = $user->wallet_balance;

             $data['transaction_date'] = Carbon::now().":".rand(111,999);

             $data['created_at'] = Carbon::now();

             $data['updated_at'] = Carbon::now();

             $reversed = DB::table('users')->where('id', $user->id)->where('wallet_balance', '>=', $commissionAmount)->decrement('wallet_balance', $commissionAmount);
             if (! $reversed) {
                 throw new \RuntimeException('Wallet balance is too low to reverse commission. Status was not changed.');
             }

             $user = DB::table('users')->where('id', $user->id)->first();

             $data['closing_balance'] = $user->wallet_balance;

             $update = DB::table('reports')->insertGetId($data);
        }
        return 0;
    }





    public static function SetCommission($report)

     {

        $report_id_com = $report;

         ///1 Level Commission

         $report = DB::table('reports')->where('id', $report)->first();

         $user = DB::table('users')->where('id', $report->user_id)->first();
         $scheme_id = $user->scheme_id;
 

         if($user->parent_id !=0 && $user->parent_id !=1){

             $parent = DB::table('users')->where('id', $user->parent_id)->first();

            //  $commission_user = \helpers::getCommission($report->total_amount, $user->scheme_id, $report->provider_id,$user->role_id);

            //  $commission_parent = \helpers::getCommission($report->total_amount, $parent->scheme_id, $report->provider_id,$parent->role_id);

            //  $commission =  $commission_parent - $commission_user;

            $commission_parent = Common::getCommission($report->total_amount,$scheme_id, $report->provider_id,$parent->role_id);
            $commission =  $commission_parent;

             $data['user_id'] = $parent->id;

             $data['parent__Id'] = $report->id;

             $data['order_id'] = $report->order_id;

             $data['number'] = $report->number;

             $data['amount'] = $commission;

             $data['total_amount'] = $report->total_amount;  

             //$data['admin_commission'] = $report->admin_commission;

             //$data['api_commission'] = $report->api_commission;

             $data['commission'] = $commission;

             $data['fund_type'] = "Credit";

             $data['transaction_type'] = "Commission";

             $data['provider_id'] = $report->provider_id;

             $data['service_id'] = $report->service_id;

             $data['api_id'] = $report->api_id;

             $data['remark'] = "Commission For Rs. ".$report->total_amount." Number ".$report->number;

             $data['status'] = "Success";

             $data['path'] = $report->path;

             $data['ip_address'] = $report->ip_address;

             $data['opening_balance'] = $parent->wallet_balance;

             $data['transaction_date'] = Carbon::now().":".rand(111,999);

             $data['created_at'] = Carbon::now();

             $data['updated_at'] = Carbon::now();

             DB::table('users')->where('id', $parent->id)->increment('wallet_balance', $commission);

             $parent = DB::table('users')->where('id', $parent->id)->first();

             $data['closing_balance'] = $parent->wallet_balance;                    

             $report = DB::table('reports')->insertGetId($data);

             ////

             DB::table('reports')->where('id', $report_id_com)->update(['dt_commission' => $commission]);

             ///

             ///2 Level Commission

             $report = DB::table('reports')->where('id', $report)->first();

             $user = DB::table('users')->where('id', $report->user_id)->first();

             if($user->parent_id !=0 && $user->parent_id !=1){

                 $parent = DB::table('users')->where('id', $user->parent_id)->first();

                //  $commission_user = \helpers::getCommission($report->total_amount, $user->scheme_id, $report->provider_id,$user->role_id);

                //  $commission_parent = \helpers::getCommission($report->total_amount, $parent->scheme_id, $report->provider_id,$parent->role_id);

                //  $commission =  $commission_parent - $commission_user;

                $commission_parent = Common::getCommission($report->total_amount,$scheme_id, $report->provider_id,$parent->role_id);
                $commission =  $commission_parent;

                 $data['user_id'] = $parent->id;

                 $data['parent__Id'] = $report->id;

                 $data['order_id'] = $report->order_id;

                 $data['number'] = $report->number;

                 $data['amount'] = $commission;

                 $data['total_amount'] = $report->total_amount;  

                 //$data['admin_commission'] = $report->admin_commission;

                 //$data['api_commission'] = $report->api_commission;

                 $data['commission'] = $commission;

                 $data['fund_type'] = "Credit";

                 $data['transaction_type'] = "Commission";

                 $data['provider_id'] = $report->provider_id;

                 $data['service_id'] = $report->service_id;

                 $data['api_id'] = $report->api_id;

                 $data['remark'] = "Commission For Rs. ".$report->total_amount." Number ".$report->number;

                 $data['status'] = "Success";

                 $data['path'] = $report->path;

                 $data['ip_address'] = $report->ip_address;

                 $data['opening_balance'] = $parent->wallet_balance;

                 $data['transaction_date'] = Carbon::now().":".rand(111,999);

                 $data['created_at'] = Carbon::now();

                 $data['updated_at'] = Carbon::now();

                 DB::table('users')->where('id', $parent->id)->increment('wallet_balance', $commission);

                 $parent = DB::table('users')->where('id', $parent->id)->first();

                 $data['closing_balance'] = $parent->wallet_balance;                    

                 $report = DB::table('reports')->insertGetId($data);

                 ////

                DB::table('reports')->where('id', $report_id_com)->update(['md_commission' => $commission]);

                ///

                 ///3 Level Commission

                 $report = DB::table('reports')->where('id', $report)->first();

                 $user = DB::table('users')->where('id', $report->user_id)->first();

                 if($user->parent_id !=0 && $user->parent_id !=1){

                     $parent = DB::table('users')->where('id', $user->parent_id)->first();

                    //  $commission_user = \helpers::getCommission($report->total_amount, $user->scheme_id, $report->provider_id,$user->role_id);

                    //  $commission_parent = \helpers::getCommission($report->total_amount, $parent->scheme_id, $report->provider_id,$parent->role_id);

                    //  $commission =  $commission_parent - $commission_user;

                    $commission_parent = Common::getCommission($report->total_amount,$scheme_id, $report->provider_id,$parent->role_id);
                    $commission =  $commission_parent;

                     $data['user_id'] = $parent->id;

                     $data['parent__Id'] = $report->id;

                     $data['order_id'] = $report->order_id;

                     $data['number'] = $report->number;

                     $data['amount'] = $commission;

                     $data['total_amount'] = $report->total_amount;  

                     //$data['admin_commission'] = $report->admin_commission;

                     //$data['api_commission'] = $report->api_commission;

                     $data['commission'] = $commission;

                     $data['fund_type'] = "Credit";

                     $data['transaction_type'] = "Commission";

                     $data['provider_id'] = $report->provider_id;

                     $data['service_id'] = $report->service_id;

                     $data['api_id'] = $report->api_id;

                     $data['remark'] = "Commission For Rs. ".$report->total_amount." Number ".$report->number;

                     $data['status'] = "Success";

                     $data['path'] = $report->path;

                     $data['ip_address'] = $report->ip_address;

                     $data['opening_balance'] = $parent->wallet_balance;

                     $data['transaction_date'] = Carbon::now().":".rand(111,999);

                     $data['created_at'] = Carbon::now();

                     $data['updated_at'] = Carbon::now();

                     DB::table('users')->where('id', $parent->id)->increment('wallet_balance', $commission);

                     $parent = DB::table('users')->where('id', $parent->id)->first();

                     $data['closing_balance'] = $parent->wallet_balance;                    

                     $report = DB::table('reports')->insertGetId($data);

                     ////

                    DB::table('reports')->where('id', $report_id_com)->update(['wt_commission' => $commission]);

                    ///

                     ///4 Level Commission

                     $report = DB::table('reports')->where('id', $report)->first();

                     $user = DB::table('users')->where('id', $report->user_id)->first();     

                 }  

             }

         }

     }





     public function getCommission($amount, $scheme, $provider_id, $role_id)

    {

        $myscheme = DB::table('schemes')->where('id', $scheme)->first();

        

        if($myscheme && $myscheme->status == "1"){

            $comdata = DB::table('scheme_commissions')->where('provider_id', $provider_id)->where('scheme_id', $scheme)->first();

            if ($comdata) {

                if($role_id== 6){

                    if ($comdata->rt_amount_type == "Commission Percent") {

                        $commission = $amount * $comdata->rt_amount_value / 100;

                    }else{

                        $commission = $comdata->rt_amount_value;

                    }

                }else if($role_id== 3){

                    $apType = $comdata->ap_amount_type ?? '';
                    $apValue = $comdata->ap_amount_value ?? null;
                    if ($apType === '' || $apType === '0' || $apType === 0) {
                        $apType = $comdata->rt_amount_type;
                        $apValue = $comdata->rt_amount_value;
                    }
                    if ($apType == "Commission Percent") {
                        $commission = $amount * $apValue / 100;
                    } else {
                        $commission = $apValue;
                    }

                }else if($role_id== 5){

                    if ($comdata->dt_amount_type == "Commission Percent") {

                        $commission = $amount * $comdata->dt_amount_value / 100;

                    }else{

                        $commission = $comdata->dt_amount_value;

                    }

                }else if($role_id== 4){

                    if ($comdata->md_amount_type == "Commission Percent") {

                        $commission = $amount * $comdata->md_amount_value / 100;

                    }else{

                        $commission = $comdata->md_amount_value;

                    }

                }else if($role_id== 2){

                    if ($comdata->wt_amount_type == "Commission Percent") {

                        $commission = $amount * $comdata->wt_amount_value / 100;

                    }else{

                        $commission = $comdata->wt_amount_value;

                    }

                }else{

                    $commission = 0;

                }

                if($commission == null){

                    $commission = 0;

                }

            }else{

                $commission = 0;

            }

        }else{

            $commission = 0;

        }

        

        return $commission;

    }





    public function checkApiLog(Request $post) {

        $rules = array(

            'id' => 'string|max:255',

        );



        $validator = \Validator::make($post->all(), array_reverse($rules));

        if ($validator->fails()) {

            foreach ($validator->errors()->messages() as $key => $value) {

                $error = $value[0];

            }

            return response()->json([

                'message' => $error,

                'type' => 'error',

            ]);

        }

        $key = trim((string) ($post->id ?? ''));
        if ($key === '') {
            return response()->json(['type' => 'error', 'message' => 'Invalid transaction.']);
        }

        $report = DB::table('reports')->where('order_id', $key)->first();
        if (! $report && ctype_digit($key)) {
            $report = DB::table('reports')->where('id', (int) $key)->first();
        }
        if (! $report && Schema::hasTable('backup_reports')) {
            $report = DB::table('backup_reports')->where('order_id', $key)->first();
            if (! $report && ctype_digit($key)) {
                $report = DB::table('backup_reports')->where('id', (int) $key)->first();
            }
        }

        $txnids = array_values(array_unique(array_filter([
            $key,
            $report->order_id ?? null,
            isset($report->id) ? (string) $report->id : null,
            $report->request_order_id ?? null,
            $report->operator_id ?? null,
        ], function ($v) {
            return $v !== null && $v !== '' && $v !== 'none';
        })));

        $logs = collect();
        if (Schema::hasTable('apilogs') && $txnids) {
            $logs = DB::table('apilogs')
                ->where(function ($q) use ($txnids, $report) {
                    $q->whereIn('txnid', $txnids);
                    if ($report && ! empty($report->order_id)) {
                        $q->orWhere('url', 'like', '%'.$report->order_id.'%');
                    }
                    if ($report && ! empty($report->request_order_id)) {
                        $q->orWhere('url', 'like', '%'.$report->request_order_id.'%');
                    }
                })
                ->where(function ($q) {
                    $q->whereNotIn('modal', [
                        'Roffer', 'ROFFER', 'ROF', 'DTH INFO', 'PLAN', 'Plan', 'Plans', 'MROBOTICS_SESSION',
                        'USER_RECHARGE_CALLBACK', 'RechargeCallback', 'RechargeCallbackError',
                    ])
                        ->where('modal', 'not like', '%CALLBACK%')
                        ->where('url', 'not like', 'mrobotics-session%')
                        ->where('url', 'not like', '%/callback/%')
                        ->where('url', 'not like', '%recharge-callback%')
                        ->where('txnid', 'not like', 'ROF%')
                        ->where('url', 'not like', '%plans.php%')
                        ->where('url', 'not like', '%offer=roffer%')
                        ->where('url', 'not like', '%/plans%')
                        ->where('url', 'not like', '%Dthinfo%')
                        ->where('url', 'not like', '%/apiv2/dth_info%')
                        ->where('url', 'not like', '%/dth_info%')
                        ->where('url', 'not like', '%Dthheavy%');
                })
                ->orderByDesc('id')
                ->limit(40)
                ->get();
            $providerLogs = $logs->filter(function ($log) {
                return in_array((string) ($log->modal ?? ''), [
                    'Recharge', 'Bill Pay', 'Bill Payment', 'REHIT', 'RESEND', 'StatusCheck',
                ], true);
            })->values();
            if ($providerLogs->isNotEmpty()) {
                $logs = $providerLogs->take(8);
            }
        }

        $dupMeta = \App\Services\DuplicateRechargeBlockService::detailForReport($report);
        $dupHtml = '<div class="border rounded p-3 mb-3" style="border-color:#0d6efd !important;">'
            .'<h6 class="text-primary mb-3">Duplicate Recharge Check</h6>'
            .'<div class="row g-2 small">'
            .'<div class="col-md-6"><strong>Duplicate Check Status:</strong> '.e($dupMeta['duplicate_check_status']).'</div>'
            .'<div class="col-md-6"><strong>Previous Transaction ID:</strong> '.e($dupMeta['previous_transaction_id']).'</div>'
            .'<div class="col-md-6"><strong>Previous Recharge Date &amp; Time:</strong> '.e($dupMeta['previous_recharge_at']).'</div>'
            .'<div class="col-md-6"><strong>Mobile Number:</strong> '.e(\App\Services\DuplicateRechargeBlockService::maskMobile((string) ($dupMeta['mobile_number'] ?? ''))).'</div>'
            .'<div class="col-md-6"><strong>Recharge Amount:</strong> '.e((string) $dupMeta['recharge_amount']).'</div>'
            .'<div class="col-md-6"><strong>Configured Interval:</strong> '.e((string) $dupMeta['configured_interval']).'</div>'
            .'<div class="col-md-6"><strong>Remaining Block Time:</strong> '.e((string) $dupMeta['remaining_block_time']).'</div>'
            .'</div></div>';

        if ($logs->isEmpty()) {
            return response()->json([
                'type' => 'success',
                'message' => 'Duplicate check loaded. API log not found for this recharge.',
                'data' => [],
                'duplicate_check' => $dupMeta,
                'html' => $dupHtml.'<div class="text-muted small">API log not found for this recharge.</div>',
            ]);
        }

        $html = $dupHtml;
        $n = 1;
        foreach ($logs as $log) {
            $html .= $this->apiLogCardHtml($n++, $log);
        }

        return response()->json([
            'type' => 'success',
            'message' => 'Fetched successfully.',
            'data' => $logs,
            'duplicate_check' => $dupMeta,
            'html' => $html,
        ]);
    }

    private function apiLogCardHtml(int $index, object $log): string
    {
        $pretty = function ($value): string {
            $raw = is_string($value) ? $value : json_encode($value);
            $raw = (string) $raw;
            $decoded = json_decode($raw, true);
            if (is_array($decoded) || is_object($decoded)) {
                return json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }

            return $raw !== '' ? $raw : '-';
        };

        $pre = function ($label, $value) use ($pretty): string {
            return '<div class="mb-2"><div class="fw-semibold text-muted small">'.e($label).'</div>'
                .'<pre class="bg-light border rounded p-2 small mb-0" style="white-space:pre-wrap;word-break:break-word;max-height:280px;overflow:auto;">'
                .e($pretty($value)).'</pre></div>';
        };

        return '<div class="border rounded p-3 mb-3" style="border-color:#865ce2 !important;">'
            .'<h6 class="text-primary mb-3">API LOG : '.$index.'</h6>'
            .$pre('Order / Txn ID', $log->txnid ?? '-')
            .$pre('Date & Time', $log->created_at ?? '-')
            .$pre('Type', $log->modal ?? '-')
            .$pre('Request URL', $log->url ?? '-')
            .$pre('Header', $log->header ?? '-')
            .$pre('Post Data', $log->request ?? '-')
            .$pre('Response Data', $log->response ?? '-')
            .'</div>';
    }

    public function checkCallback(Request $post)
    {
        $key = trim((string) ($post->id ?? $post->report_id ?? ''));
        if ($key === '') {
            return response()->json(['type' => 'error', 'message' => 'Invalid transaction.']);
        }

        $report = null;
        $fromBackup = false;
        if (ctype_digit($key)) {
            $report = DB::table('reports')->where('id', (int) $key)->first();
        }
        if (! $report) {
            $report = DB::table('reports')->where('order_id', $key)->first();
        }
        if (! $report && Schema::hasTable('backup_reports')) {
            if (ctype_digit($key)) {
                $report = DB::table('backup_reports')->where('id', (int) $key)->first();
            }
            if (! $report) {
                $report = DB::table('backup_reports')->where('order_id', $key)->first();
            }
            if ($report) {
                $fromBackup = true;
            }
        }
        if (! $report) {
            return response()->json(['type' => 'error', 'message' => 'Transaction not found.']);
        }

        $api = null;
        if (! empty($report->api_id)) {
            try {
                $apiCols = ['id', 'api_name'];
                if (Schema::hasColumn('apis', 'callback_switch')) {
                    $apiCols[] = 'callback_switch';
                }
                $api = DB::table('apis')->where('id', (int) $report->api_id)->first($apiCols);
            } catch (\Throwable $e) {
                $api = DB::table('apis')->where('id', (int) $report->api_id)->first(['id', 'api_name']);
            }
        }

        $user = null;
        try {
            $user = DB::table('users')->where('id', (int) ($report->user_id ?? 0))->first(['id', 'outlet_name', 'callback_url']);
        } catch (\Throwable $e) {
        }

        $partnerPath = false;
        try {
            $partnerPath = \Helper::isApiPartnerPath($report->path ?? '');
        } catch (\Throwable $e) {
        }

        $callbackSent = (int) ($report->callback_status ?? 0) === 1;
        $inboundFull = ! empty($report->api_id)
            ? (function_exists('user_portal_callback_url')
                ? user_portal_callback_url('recharge-callback', (int) $report->api_id)
                : ('/recharge-callback/'.(int) $report->api_id))
            : '-';
        $inboundWarn = (is_string($inboundFull) && str_contains($inboundFull, '/admin/'))
            ? '<div class="text-danger small mt-1">Wrong URL: must NOT include /admin. Set USER_HOST=https://netcellpay.in in admin .env</div>'
            : '';

        $txnids = array_values(array_unique(array_filter([
            (string) ($report->order_id ?? ''),
            (string) ($report->id ?? ''),
            (string) ($report->request_order_id ?? ''),
            (string) ($report->operator_id ?? ''),
        ], function ($v) {
            return $v !== '' && $v !== 'none';
        })));

        $logs = collect();
        if (Schema::hasTable('apilogs') && $txnids !== []) {
            try {
                $logs = DB::table('apilogs')
                    ->where(function ($q) use ($txnids, $report) {
                        $q->whereIn('txnid', $txnids);
                        if (! empty($report->order_id)) {
                            $q->orWhere('url', 'like', '%'.$report->order_id.'%');
                        }
                    })
                    ->where(function ($q) {
                        $q->whereIn('modal', [
                            'RechargeCallback',
                            'RechargeCallbackError',
                            'USER_RECHARGE_CALLBACK',
                        ])->orWhere('url', 'like', '%recharge-callback%')
                            ->orWhere('modal', 'like', '%CALLBACK%');
                    })
                    ->orderByDesc('id')
                    ->limit(20)
                    ->get();
            } catch (\Throwable $e) {
                $logs = collect();
            }
        }

        $row = function (string $label, string $value): string {
            return '<tr><th style="width:38%;background:#f8f9fa">'.e($label).'</th><td>'.$value.'</td></tr>';
        };

        $pretty = function ($raw): string {
            $raw = is_string($raw) ? $raw : json_encode($raw);
            $decoded = json_decode((string) $raw, true);
            if (is_array($decoded)) {
                return (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }

            return (string) ($raw !== '' && $raw !== 'null' ? $raw : '-');
        };

        $partnerUrl = (property_exists($report, 'api_partner_call_back_url') || isset($report->api_partner_call_back_url))
            ? (string) ($report->api_partner_call_back_url ?? '')
            : '';
        $partnerResp = (property_exists($report, 'api_partner_callback_response') || isset($report->api_partner_callback_response))
            ? (string) ($report->api_partner_callback_response ?? '')
            : '';
        $inboundBody = (string) ($report->callback_response ?? '');
        $partnerCallbackUrl = trim((string) ($user->callback_url ?? ''));

        $canResend = ! $fromBackup
            && $partnerPath
            && ! in_array((string) ($report->status ?? ''), ['Pending', 'Under Proces', 'Under Process', 'Processing'], true)
            && $partnerCallbackUrl !== ''
            && filter_var($partnerCallbackUrl, FILTER_VALIDATE_URL);

        $html = '<div class="mb-3">'
            .'<table class="table table-bordered table-sm mb-0">'
            .$row('Order ID', e((string) ($report->order_id ?: ('R'.$report->id))))
            .$row('Report ID', e((string) $report->id).($fromBackup ? ' <span class="badge bg-secondary">backup</span>' : ''))
            .$row('Status', e((string) ($report->status ?? '-')))
            .$row('API', e((string) ($api->api_name ?? ('#'.($report->api_id ?? '-')))))
            .$row('API Callback Switch', e($api && (int) ($api->callback_switch ?? 0) === 1 ? 'ON' : 'OFF'))
            .$row('Supplier Callback URL', '<code>'.e($inboundFull).'</code>'.$inboundWarn)
            .$row('Partner Mode', $partnerPath ? 'Yes (API partner path)' : 'No')
            .$row('Partner Callback URL', e($partnerCallbackUrl !== '' ? $partnerCallbackUrl : 'Not set'))
            .$row('Partner Callback Sent', $callbackSent
                ? '<span class="badge bg-success">Yes (callback_status=1)</span>'
                : '<span class="badge bg-warning text-dark">No / Pending (callback_status=0)</span>')
            .'</table></div>';

        $html .= '<div class="mb-3"><h6 class="text-primary">Inbound Supplier Callback (stored on report)</h6>'
            .'<pre class="bg-light border rounded p-2 small mb-0" style="white-space:pre-wrap;word-break:break-word;max-height:260px;overflow:auto;">'
            .e($pretty($inboundBody)).'</pre></div>';

        if ($partnerUrl !== '' || $partnerResp !== '') {
            $html .= '<div class="mb-3"><h6 class="text-primary">Outbound Partner Callback</h6>'
                .'<div class="small text-muted mb-1">Last URL</div>'
                .'<pre class="bg-light border rounded p-2 small mb-2" style="white-space:pre-wrap;word-break:break-word;">'
                .e($partnerUrl !== '' ? $partnerUrl : '-').'</pre>'
                .'<div class="small text-muted mb-1">Last Response</div>'
                .'<pre class="bg-light border rounded p-2 small mb-0" style="white-space:pre-wrap;word-break:break-word;max-height:200px;overflow:auto;">'
                .e($pretty($partnerResp)).'</pre></div>';
        }

        $html .= '<div class="mb-2"><h6 class="text-primary">Callback API Logs</h6>';
        if ($logs->isEmpty()) {
            $html .= '<p class="text-muted mb-0">No RechargeCallback / USER_RECHARGE_CALLBACK logs found for this txn.</p>';
        } else {
            $i = 1;
            foreach ($logs as $log) {
                $html .= $this->apiLogCardHtml($i++, $log);
            }
        }
        $html .= '</div>';

        if ($fromBackup) {
            $html .= '<div class="alert alert-secondary py-2 mb-0">This transaction is in backup archive. Partner callback resend is disabled.</div>';
        } elseif ($canResend) {
            $html .= '<div class="alert alert-info py-2 mb-0">'
                .'You can resend the partner callback with the button below.'
                .'</div>';
        } elseif ($partnerPath && in_array((string) ($report->status ?? ''), ['Pending', 'Under Proces', 'Under Process', 'Processing'], true)) {
            $html .= '<div class="alert alert-warning py-2 mb-0">Partner callback is sent only after Success / Failed / Refunded.</div>';
        }

        return response()->json([
            'type' => 'success',
            'html' => $html,
            'report_id' => (int) $report->id,
            'order_id' => (string) ($report->order_id ?? ''),
            'can_resend_partner' => $canResend,
            'from_backup' => $fromBackup,
            'callback_status' => (int) ($report->callback_status ?? 0),
        ]);
    }

    public function resendPartnerCallback(Request $post)
    {
        $id = (int) ($post->report_id ?? $post->id ?? 0);
        if ($id <= 0) {
            return response()->json(['type' => 'error', 'message' => 'Invalid transaction.']);
        }

        $report = DB::table('reports')->where('id', $id)->first();
        if (! $report) {
            if (Schema::hasTable('backup_reports') && DB::table('backup_reports')->where('id', $id)->exists()) {
                return response()->json([
                    'type' => 'error',
                    'message' => 'Cannot resend callback for backup/archive transactions.',
                ]);
            }

            return response()->json(['type' => 'error', 'message' => 'Transaction not found.']);
        }

        if (in_array((string) $report->status, ['Pending', 'Under Proces', 'Under Process', 'Processing'], true)) {
            return response()->json([
                'type' => 'error',
                'message' => 'Cannot send partner callback while status is Pending.',
            ]);
        }

        try {
            $ok = \Helper::sendApiPartnerRechargeCallback($report->id, true);
        } catch (\Throwable $e) {
            return response()->json([
                'type' => 'error',
                'message' => 'Callback send failed: '.$e->getMessage(),
            ], 500);
        }

        try {
            AdminAudit::log('recharge_callback', 'partner_resend', [
                'ref_type' => 'report',
                'ref_id' => $report->id,
                'meta' => ['ok' => $ok],
            ]);
        } catch (\Throwable $e) {
        }

        if (! $ok) {
            $cbUrl = '';
            try {
                $cbUrl = trim((string) (DB::table('users')->where('id', $report->user_id)->value('callback_url') ?? ''));
            } catch (\Throwable $e) {
            }
            if ($cbUrl !== '' && \Helper::isUnusableCallbackUrl($cbUrl)) {
                return response()->json([
                    'type' => 'error',
                    'message' => 'Callback URL is a placeholder ('.$cbUrl.'). Update this user\'s Callback URL, then resend.',
                ]);
            }

            return response()->json([
                'type' => 'error',
                'message' => 'Partner callback not delivered (DNS/network error, missing URL, or not API partner path). Check Callback Report → Sent for details.',
            ]);
        }

        return response()->json([
            'type' => 'success',
            'message' => 'Partner callback resent successfully.',
        ]);
    }
}

