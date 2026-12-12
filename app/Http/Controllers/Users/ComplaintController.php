<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Redirect;
use Validator;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Session;
use Illuminate\Support\Str;
class ComplaintController extends Controller
{
    public function index(Request $post)
    {
        return view('users.support.complaint');
    }

    public function fetchAll(Request $post)
    {

        $rules = array(
            'page' => 'required|numeric',
            'limit' => 'required|numeric',
        );

        $validator = \Validator::make($post->all(), array_reverse($rules));
        if ($validator->fails()) {
            foreach ($validator->errors()->messages() as $key => $value) {
                $error = $value[0];
            }
            return '<h4 class="text-center text-secondary my-3">'.$error.'</h4>';
        }

        $table = ((int) ($post->tbl_type ?? 0) === 1 && \Illuminate\Support\Facades\Schema::hasTable('backup_complaints'))
            ? 'backup_complaints'
            : 'complaints';

        if($post->page){
            $page = $post->page; 
        }else{
            $page = 1; 
        }

        $limit = (int) ($post->limit ?: 50);
        if ($limit < 1 || $limit > 50) {
            $limit = 50;
        }
        $start= ($page-1) * $limit;
        $countQuery = DB::table($table)->where('user_id', Session::get('user_id'));
        if ($post->filled('from_date') && $post->filled('to_date')) {
            $countQuery->whereBetween('created_at', [$post->from_date.' 00:00:00', $post->to_date.' 23:59:59']);
        }
        $total_row_count = (int) $countQuery->count();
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
        
        $listQuery = DB::table($table)->where('user_id', Session::get('user_id'));
        if ($post->filled('from_date') && $post->filled('to_date')) {
            $listQuery->whereBetween('created_at', [$post->from_date.' 00:00:00', $post->to_date.' 23:59:59']);
        }
        $list = $listQuery->orderByDesc('id')->offset($start)->limit($limit)->get();
        //echo "<pre>";print_r($list);die;
        $list_count = $list->count();
        $output = '';
		if ($list->count() > 0) {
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
                    <th>Request ID</th>
                    <th>Date & Time</th>
                    <th>Service</th>
                    <th>Transaction Details</th>
                    <th>Subject</th>
                    <th>Action Details</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>';
            $i=1;
			foreach ($list as $list) {
                $service = DB::table('services')->where('id', $list->service_id)->first();
                $serviceName = ($service && isset($service->service_name) && $service->service_name !== '')
                    ? Str::of($service->service_name)->upper()
                    : 'SUPPORT';
                $action_user = DB::table('users')->where('id', $list->decision_by)->first();
                if($action_user){
                    $d_first_name = $action_user->first_name;
                    $d_middle_name = $action_user->middle_name;
                    $d_last_name = $action_user->last_name;
                    $d_outlet_name = $action_user->outlet_name;
                    $d_mobile_number = $action_user->mobile_number;
                }else{
                    $d_first_name = "-";
                    $d_middle_name = "";
                    $d_last_name = "";
                    $d_outlet_name = "-";
                    $d_mobile_number = "-";
                }

                $shownStatus = \helpers::complaintDisplayStatus((string) $list->status);
                if($shownStatus == "Clear"){
                    $bg = "success";
                }elseif ($shownStatus == "Open") {
                    $bg = "warning";    
                }else{
                    $bg = "primary";
                }
				$output .= '<tr>
                    <td>' . $i . '</td>
                    <td>' . $list->request_id . '</td>
                    <td>' . $list->created_at . '</td>
                    <td>' . $serviceName . '</td>
                    <td><button type="button" class="btn btn-secondary" id="report_view_btn" onclick="reportsView(`' . (int) $list->report_id . '`)"><i class="ri-file-list-3-line"></i> Check Transaction</button>
                        <button type="button" class="btn btn-primary btn-sm" onclick="openTicketChat(' . (int) $list->id . ')">Chat</button></td>
                    <td>' . $list->subject . '</td>
                    <td>
                        Name : '.$d_first_name.' '.$d_middle_name.' '.$d_last_name.' </br>
                        Date : ' . $list->decision_date . ' </br>
                        Remark : ' . $list->decision_remark . ' </br>
                    </td>
                    <td>
                        <span class="badge rounded-pill text-bg-' . $bg . '">' . e($shownStatus) . '</span>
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

    public function getReport(Request $post){
        $report = $list = DB::table('reports')
        ->where('user_id', Session::get('user_id'))
        ->where('id', $post->id)
        ->first();
        $output = '';
        if($report){
            $provider = DB::table('providers')->where('id', $list->provider_id)->first();
            $service = DB::table('services')->where('id', $list->service_id)->first();
            if($report->status == "Success"){
                $table_bg = "success";
                $bg = "success";
            }elseif ($report->status == "Failed") {
                $table_bg = "danger";
                $bg = "danger";
            }elseif ($report->status == "Refunded") {
                $table_bg = "secondary";
                $bg = "secondary";
            }else{
                $table_bg = "warning";
                $bg = "warning";
            }

            //$table_bg = 'success';
            // $table_bg = 'info';
            // $table_bg = 'danger';
            // $table_bg = 'warning';
            $output = '<table class="table table-nowrap">
                <tbody>
                    <tr class="table-'.$table_bg.'">
                        <td>Date & Time : </td>
                        <td>'.$report->transaction_date.'</td>
                    </tr>
                    <tr class="table-'.$table_bg.'">
                        <td>Number : </td>
                        <td>'.$report->number.'</td>
                    </tr>
                    <tr class="table-'.$table_bg.'">
                        <td>Provider : </td>
                        <td>' . Str::of($provider->provider_name)->upper() . 
                        ' - ' . Str::of($service->service_name)->upper() . 
                        ' - ' . Str::of($list->path)->upper() . '</td>
                    </tr>
                    <tr class="table-'.$table_bg.'">
                        <td>Order Id : </td>
                        <td>'.$report->order_id.'</td>
                    </tr>
                    <tr class="table-'.$table_bg.'">
                        <td>Operator Id : </td>
                        <td>'.$report->operator_id.'</td>
                    </tr>
                    <tr class="table-'.$table_bg.'">
                        <td>Status : </td>
                        <td>
                            <span class="badge rounded-pill text-bg-' . $bg . '">' . $report->status . '</span>
                        </td>
                    </tr>
                    <tr class="table-'.$table_bg.'">
                        <td>Total Amount : </td>
                        <td> ₹ '.$report->total_amount.'</td>
                    </tr>
                    <tr class="table-'.$table_bg.'">
                        <td>Amount : </td>
                        <td> ₹ '.$report->amount.'</td>
                    </tr>
                    <tr class="table-'.$table_bg.'">
                        <td>Commission/Surcharge : </td>
                        <td> ₹ '.$report->commission.'</td>
                    </tr>
                    
                </tbody>
            </table>';
        }else{
            $output = '<h4 class="text-center text-secondary my-3">No Data found</h4>';
        }

        return $output;
    }

    public function storeTicket(Request $post)
    {
        $user = $this->sessionUser();
        if (! $user || (int) $user->status !== 1) {
            return response()->json(['type' => 'error', 'message' => 'Account not active.']);
        }

        $kinds = [
            'pending_recharge' => 'Pending Recharge Complaint',
            'refund' => 'Refund Complaint',
            'api_support' => 'API Technical Support',
            'dispute' => 'Transaction Dispute',
        ];
        $kind = (string) $post->input('kind');
        if (! isset($kinds[$kind])) {
            return response()->json(['type' => 'error', 'message' => 'Choose a support type.']);
        }
        $message = trim(strip_tags((string) $post->input('message')));
        if ($message === '' || mb_strlen($message) > 1000) {
            return response()->json(['type' => 'error', 'message' => 'Message is required and must be under 1000 characters.']);
        }

        $report = null;
        if ($kind !== 'api_support') {
            $report = DB::table('reports')
                ->where('id', (int) $post->input('report_id'))
                ->where('user_id', $user->id)
                ->first();
            if (! $report) {
                return response()->json(['type' => 'error', 'message' => 'Transaction not found.']);
            }
            if ($kind === 'pending_recharge') {
                $pending = \helpers::rechargePendingStatuses();
                if ((string) $report->transaction_type !== 'Recharge' || ! in_array((string) $report->status, $pending, true)) {
                    return response()->json(['type' => 'error', 'message' => 'Pending recharge complaint is only for your own pending recharge.']);
                }
            }
            if ($kind === 'refund' && (string) $report->transaction_type !== 'Refund') {
                return response()->json(['type' => 'error', 'message' => 'Refund complaint is only for your own refund row.']);
            }
        }

        $reportId = $report ? (int) $report->id : 0;
        $open = DB::table('complaints')
            ->where('user_id', $user->id)
            ->where('report_id', $reportId)
            ->whereIn('status', ['Open', 'Under Review']);
        if (Schema::hasColumn('complaints', 'category')) {
            $open->where('category', $kind);
        } else {
            $open->where('subject', $kinds[$kind]);
        }
        if ($open->exists()) {
            return response()->json(['type' => 'error', 'message' => 'An open ticket already exists for this request.']);
        }

        $now = Carbon::now();
        $requestId = 'ST'.date('YmdHis').rand(11111, 999999);
        $row = [
            'user_id' => $user->id,
            'service_id' => $report ? (int) $report->service_id : 0,
            'order_id' => $report ? (string) $report->order_id : '',
            'report_id' => $reportId,
            'request_id' => $requestId,
            'subject' => $kinds[$kind],
            'status' => 'Open',
            'path' => 'Web',
            'callback_status' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        if (Schema::hasColumn('complaints', 'category')) {
            $row['category'] = $kind;
        }
        if (Schema::hasColumn('complaints', 'description')) {
            $row['description'] = $message;
        }

        try {
            $id = DB::table('complaints')->insertGetId($row);
            if (Schema::hasTable('complaint_messages')) {
                DB::table('complaint_messages')->insert([
                    'complaint_id' => $id,
                    'sender_role' => 'customer',
                    'sender_id' => $user->id,
                    'body' => $message,
                    'visibility' => 'customer',
                    'delivery_status' => null,
                    'delivery_error' => null,
                    'created_at' => $now,
                ]);
            }
        } catch (\Throwable $e) {
            return response()->json(['type' => 'error', 'message' => 'Unable to create the ticket. Please try again.']);
        }

        return response()->json([
            'type' => 'success',
            'message' => 'Ticket '.$requestId.' created. Wallet was not changed.',
            'request_id' => $requestId,
            'status' => 'Open',
        ]);
    }

    public function thread(Request $post)
    {
        $user = $this->sessionUser();
        $complaint = $this->ownedTicket($user, (int) $post->input('complaint_id'));
        if (! $complaint) {
            return response()->json(['type' => 'error', 'message' => 'Ticket not found.']);
        }
        $messages = [];
        if (Schema::hasTable('complaint_messages')) {
            $messages = DB::table('complaint_messages')
                ->where('complaint_id', $complaint->id)
                ->where('visibility', 'customer')
                ->orderBy('id')
                ->get(['sender_role', 'body', 'created_at']);
        }

        return response()->json([
            'type' => 'success',
            'request_id' => $complaint->request_id,
            'status' => \helpers::complaintDisplayStatus((string) $complaint->status),
            'messages' => $messages,
        ]);
    }

    public function reply(Request $post)
    {
        $user = $this->sessionUser();
        $complaint = $this->ownedTicket($user, (int) $post->input('complaint_id'));
        if (! $complaint) {
            return response()->json(['type' => 'error', 'message' => 'Ticket not found.']);
        }
        $shown = \helpers::complaintDisplayStatus((string) $complaint->status);
        if ($shown === 'Clear' || strcasecmp((string) $complaint->status, 'Rejected') === 0) {
            return response()->json(['type' => 'error', 'message' => 'This ticket is closed.']);
        }
        $body = trim(strip_tags((string) $post->input('message')));
        if ($body === '' || mb_strlen($body) > 1000) {
            return response()->json(['type' => 'error', 'message' => 'Message is required and must be under 1000 characters.']);
        }
        if (! Schema::hasTable('complaint_messages')) {
            return response()->json(['type' => 'error', 'message' => 'Support chat is not ready.']);
        }
        $existing = DB::table('complaint_messages')
            ->where('complaint_id', $complaint->id)
            ->where('sender_role', 'customer')
            ->where('body', $body)
            ->where('created_at', '>=', Carbon::now()->subMinute())
            ->exists();
        if ($existing) {
            return response()->json(['type' => 'error', 'message' => 'This reply was already received.']);
        }
        DB::table('complaint_messages')->insert([
            'complaint_id' => $complaint->id,
            'sender_role' => 'customer',
            'sender_id' => $user->id,
            'body' => $body,
            'visibility' => 'customer',
            'delivery_status' => null,
            'delivery_error' => null,
            'created_at' => Carbon::now(),
        ]);

        return response()->json(['type' => 'success', 'message' => 'Reply saved.']);
    }

    private function sessionUser(): ?object
    {
        return DB::table('users')
            ->where('id', Session::get('user_id'))
            ->where('login_key', Session::get('login_key'))
            ->whereNotIn('role_id', [1, 2])
            ->where('deleted_at', 0)
            ->first();
    }

    private function ownedTicket(?object $user, int $id): ?object
    {
        if (! $user || $id < 1) {
            return null;
        }

        return DB::table('complaints')->where('id', $id)->where('user_id', $user->id)->first();
    }

}
