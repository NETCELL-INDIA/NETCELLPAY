<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Session;

class ExtraReportsController extends Controller
{
    public function billIndex()
    {
        return view('users.user-reports.simple-report', [
            'title' => 'Bill Payment Report',
            'listRoute' => 'billPaymentReportsList',
            'downloadRoute' => 'billPaymentReportsDownload',
        ]);
    }

    public function billList(Request $post)
    {
        return $this->list($post, ['Bill Payment', 'Bill Pay']);
    }

    public function daybookIndex()
    {
        return view('users.user-reports.daybook', [
            'title' => 'Daybook',
            'mode' => 'daybook',
        ]);
    }

    public function profitIndex()
    {
        return view('users.user-reports.daybook', [
            'title' => 'Profit Report',
            'mode' => 'profit',
        ]);
    }

    public function daybookList(Request $post)
    {
        if (trim((string) $post->get('category')) === '') {
            return $this->list($post, null);
        }

        return $this->rows($post);
    }

    public function summary(Request $post)
    {
        $userId = (int) Session::get('user_id');
        if ($userId <= 0) {
            return response()->json(['message' => 'Login required'], 403);
        }

        $mode = $this->reportMode($post);
        [, , $fromDt, $toDt] = $this->reportRange($post);
        $cards = $this->summaryCards($userId, $fromDt, $toDt, $mode);
        $balance = DB::table('users')->where('id', $userId)->value('wallet_balance');
        $period = report_period_balances($userId, $fromDt, $toDt);

        return response()->json([
            'balance' => $this->money($balance),
            'opening_balance' => $this->money($period['opening']),
            'closing_balance' => $this->money($period['closing']),
            'cards' => $cards,
        ]);
    }

    public function rows(Request $post)
    {
        $userId = (int) Session::get('user_id');
        if ($userId <= 0) {
            return '<h4 class="text-center text-secondary my-3">Login required</h4>';
        }

        $mode = $this->reportMode($post);
        $category = $this->cleanCategory($post, $mode);
        if ($category === '') {
            return '<h4 class="text-center text-secondary my-3">Choose a card</h4>';
        }

        [, , $fromDt, $toDt] = $this->reportRange($post);
        $page = max(1, (int) $post->page);
        $limit = min(50, max(1, (int) ($post->limit ?: 20)));
        $query = $this->drillQuery($userId, $fromDt, $toDt, $category, $post);
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('id')->offset(($page - 1) * $limit)->limit($limit)->get();

        return $this->rowsTable($rows, $category, $page, $limit, $total);
    }

    public function billDownload(Request $post)
    {
        return $this->download($post, ['Bill Payment', 'Bill Pay'], 'bill-payment-report');
    }

    public function daybookDownload(Request $post)
    {
        return $this->summaryDownload($post, 'daybook');
    }

    public function profitDownload(Request $post)
    {
        $post->merge(['mode' => 'profit']);

        return $this->summaryDownload($post, 'profit');
    }

    public function fundReceiveIndex()
    {
        return view('users.user-reports.fund-receive');
    }

    public function fundReceiveList(Request $post)
    {
        $userId = (int) Session::get('user_id');
        if ($userId <= 0) {
            return '<h4 class="text-center text-secondary my-3">Login required</h4>';
        }

        [, , $fromDt, $toDt] = $this->reportRange($post);
        $page = max(1, (int) $post->page);
        $limit = min(50, max(1, (int) ($post->limit ?: 20)));
        $query = $this->fundQuery($userId, $fromDt, $toDt, $post);
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('reports.id')->offset(($page - 1) * $limit)->limit($limit)->get();

        return report_opening_banner($userId, $fromDt, $toDt).$this->fundTable($rows, $page, $limit, $total);
    }

    public function fundReceiveDownload(Request $post)
    {
        $userId = (int) Session::get('user_id');
        abort_unless($userId > 0, 403);
        [$from, $to, $fromDt, $toDt] = $this->reportRange($post);
        $query = $this->fundQuery($userId, $fromDt, $toDt, $post);
        $filename = 'fund-receive-'.$from.'-to-'.$to.'.csv';

        return response()->streamDownload(function () use ($query, $userId, $fromDt, $toDt) {
            $out = fopen('php://output', 'w');
            $period = report_period_balances($userId, $fromDt, $toDt);
            fputcsv($out, ['Opening balance', $this->money($period['opening'])]);
            fputcsv($out, ['Closing balance', $this->money($period['closing'])]);
            fputcsv($out, ['Date', 'Type', 'Order', 'From', 'To', 'Amount', 'Credit/Debit', 'Opening', 'Closing', 'Remark']);
            foreach ($query->orderByDesc('reports.id')->limit(50000)->cursor() as $row) {
                fputcsv($out, $this->guardCells([
                    (string) ($row->transaction_date ?: $row->created_at),
                    (string) $row->transaction_type,
                    (string) ($row->order_id ?? ''),
                    $this->partyName($row, 'd'),
                    $this->partyName($row, 'c'),
                    $this->money($row->total_amount),
                    (string) ($row->fund_type ?? ''),
                    $this->money($row->opening_balance),
                    $this->money($row->closing_balance),
                    (string) ($row->remark ?? ''),
                ]));
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    private function list(Request $post, ?array $types)
    {
        $userId = (int) Session::get('user_id');
        if ($userId <= 0) {
            return '<h4 class="text-center text-secondary my-3">Login required</h4>';
        }

        $from = ($post->from_date ?: Carbon::today()->format('Y-m-d')).' 00:00:00';
        $to = ($post->to_date ?: Carbon::today()->format('Y-m-d')).' 23:59:59';
        $page = max(1, (int) $post->page);
        $limit = min(50, max(1, (int) ($post->limit ?: 20)));

        $query = DB::table('reports')
            ->where('user_id', $userId)
            ->whereBetween('created_at', [$from, $to]);

        if ($types) {
            $query->whereIn('transaction_type', $types);
        }
        if ($post->filled('order_id')) {
            $query->where('order_id', $post->order_id);
        }
        if ($post->filled('number')) {
            $query->where('number', $post->number);
        }
        $this->applyStatusFilter($query, $post);

        $rows = $query->orderByDesc('id')->offset(($page - 1) * $limit)->limit($limit)->get();
        $banner = report_opening_banner($userId, $from, $to);
        if ($rows->isEmpty()) {
            return $banner.'<h4 class="text-center text-secondary my-3">No records</h4>';
        }

        $bill = $types === ['Bill Payment', 'Bill Pay'];
        if ($bill) {
            $html = $banner.'<div class="table-responsive"><table class="table table-bordered table-sm"><thead><tr><th>Date</th><th>Type</th><th>Transaction ID</th><th>Request ID</th><th>Operator Reference</th><th>Number</th><th>Amount</th><th>Status</th><th>Opening</th><th>Balance</th></tr></thead><tbody>';
        } else {
            $html = $banner.'<div class="table-responsive"><table class="table table-bordered table-sm"><thead><tr><th>Date</th><th>Type</th><th>Order</th><th>Number</th><th>Amount</th><th>Status</th><th>Opening</th><th>Balance</th></tr></thead><tbody>';
        }
        foreach ($rows as $row) {
            $html .= '<tr><td>'.e($row->created_at).'</td><td>'.e($row->transaction_type ?? '').'</td><td>'.e($row->order_id ?? '').'</td>';
            if ($bill) {
                $html .= '<td>'.e($row->request_order_id ?? '').'</td><td>'.e($row->operator_id ?? '').'</td>';
            }
            $html .= '<td>'.e($row->number ?? '').'</td><td>'.e($row->amount ?? '').'</td><td>'.e($row->status ?? '').'</td><td>'.e($row->opening_balance ?? '').'</td><td>'.e($row->closing_balance ?? '').'</td></tr>';
        }
        $html .= '</tbody></table></div>';

        return $html;
    }

    private function download(Request $post, ?array $types, string $name)
    {
        $userId = (int) Session::get('user_id');
        abort_unless($userId > 0, 403);

        $from = (string) $post->get('from_date');
        $to = (string) $post->get('to_date');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $from = Carbon::today()->format('Y-m-d');
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $to = $from;
        }

        $query = DB::table('reports')
            ->where('user_id', $userId)
            ->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59']);
        if ($types) {
            $query->whereIn('transaction_type', $types);
        }
        if (trim((string) $post->get('order_id')) !== '') {
            $query->where('order_id', trim((string) $post->get('order_id')));
        }
        if (trim((string) $post->get('number')) !== '') {
            $query->where('number', trim((string) $post->get('number')));
        }
        $this->applyStatusFilter($query, $post);

        if ((string) $post->get('format') === 'xls') {
            $period = report_period_balances($userId, $from.' 00:00:00', $to.' 23:59:59');
            $rows = $query->orderByDesc('id')->limit(4000)->get();
            $html = '<html><head><meta charset="UTF-8"></head><body><table border="1">';
            $html .= '<tr><td>Opening balance</td><td>'.e($this->money($period['opening'])).'</td></tr>';
            $html .= '<tr><td>Closing balance</td><td>'.e($this->money($period['closing'])).'</td></tr>';
            $html .= '<tr><th>Date</th><th>Type</th><th>Transaction ID</th><th>Request ID</th><th>Operator Reference</th><th>Number</th><th>Amount</th><th>Status</th><th>Opening</th><th>Balance</th></tr>';
            foreach ($rows as $row) {
                $cells = [
                    (string) $row->created_at,
                    (string) ($row->transaction_type ?? ''),
                    (string) ($row->order_id ?? ''),
                    (string) ($row->request_order_id ?? ''),
                    (string) ($row->operator_id ?? ''),
                    (string) ($row->number ?? ''),
                    (string) ($row->amount ?? ''),
                    (string) ($row->status ?? ''),
                    $this->money($row->opening_balance ?? 0),
                    (string) ($row->closing_balance ?? ''),
                ];
                $html .= '<tr>';
                foreach ($cells as $value) {
                    $value = str_replace(["\r", "\n"], ' ', $value);
                    if ($value !== '' && in_array($value[0], ['=', '+', '-', '@'], true)) {
                        $value = "'".$value;
                    }
                    $html .= '<td>'.e($value).'</td>';
                }
                $html .= '</tr>';
            }
            $html .= '</table></body></html>';

            return response($html, 200, [
                'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$name.'-'.$from.'-to-'.$to.'.xls"',
            ]);
        }

        $filename = $name.'-'.$from.'-to-'.$to.'.csv';

        return response()->streamDownload(function () use ($query, $userId, $from, $to) {
            $out = fopen('php://output', 'w');
            $period = report_period_balances($userId, $from.' 00:00:00', $to.' 23:59:59');
            fputcsv($out, ['Opening balance', $this->money($period['opening']), '', '', '', '', '', '']);
            fputcsv($out, ['Date', 'Type', 'Transaction ID', 'Request ID', 'Operator Reference', 'Number', 'Amount', 'Status', 'Opening', 'Balance']);
            foreach ($query->orderByDesc('id')->limit(50000)->cursor() as $row) {
                $cells = [
                    (string) $row->created_at,
                    (string) ($row->transaction_type ?? ''),
                    (string) ($row->order_id ?? ''),
                    (string) ($row->request_order_id ?? ''),
                    (string) ($row->operator_id ?? ''),
                    (string) ($row->number ?? ''),
                    (string) ($row->amount ?? ''),
                    (string) ($row->status ?? ''),
                    $this->money($row->opening_balance ?? 0),
                    (string) ($row->closing_balance ?? ''),
                ];
                fputcsv($out, array_map(function ($value) {
                    $value = str_replace(["\r", "\n"], ' ', $value);
                    if ($value !== '' && in_array($value[0], ['=', '+', '-', '@'], true)) {
                        $value = "'".$value;
                    }

                    return $value;
                }, $cells));
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    private function applyStatusFilter($query, Request $post): void
    {
        $status = (string) $post->input('status', '');
        if (in_array($status, ['Success', 'Failed', 'Pending'], true)) {
            $query->where('status', $status);
        }
    }

    private function reportMode(Request $post): string
    {
        return (string) $post->get('mode') === 'profit' ? 'profit' : 'daybook';
    }

    private function cleanCategory(Request $post, string $mode): string
    {
        $category = strtolower(trim((string) $post->get('category')));
        $allowed = $mode === 'profit'
            ? ['commission', 'receive']
            : ['success', 'pending', 'failed', 'refund', 'commission', 'receive'];

        return in_array($category, $allowed, true) ? $category : '';
    }

    /** @return array{0:string,1:string,2:string,3:string} */
    private function reportRange(Request $post): array
    {
        $from = (string) $post->get('from_date');
        $to = (string) $post->get('to_date');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $from = Carbon::today()->format('Y-m-d');
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $to = $from;
        }
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        return [$from, $to, $from.' 00:00:00', $to.' 23:59:59'];
    }

    private function summaryCards(int $userId, string $fromDt, string $toDt, string $mode): array
    {
        $grouped = DB::table('reports')
            ->selectRaw('transaction_type, status, COUNT(*) as hits, COALESCE(SUM(total_amount),0) as total_amount, COALESCE(SUM(amount),0) as amount, COALESCE(SUM(commission),0) as commission')
            ->where('user_id', $userId)
            ->whereBetween('created_at', [$fromDt, $toDt])
            ->groupBy('transaction_type', 'status')
            ->get();

        $pick = function (string $type, string $status) use ($grouped) {
            foreach ($grouped as $row) {
                if ((string) $row->transaction_type === $type && (string) $row->status === $status) {
                    return $row;
                }
            }

            return null;
        };

        $success = $pick('Recharge', 'Success');
        $pending = $pick('Recharge', 'Pending');
        $failed = $pick('Recharge', 'Failed');
        $refund = $pick('Refund', 'Success');
        $receiveMoney = $pick('Receive Money', 'Success');
        $upi = $pick('Upi Add Money', 'Success');
        $commissionRow = $pick('Commission', 'Success');
        $reverseRow = $pick('Reverse Commission', 'Success');
        $commission = (float) ($success ? $success->commission : 0)
            + (float) ($pending ? $pending->commission : 0)
            + (float) ($commissionRow ? $commissionRow->amount : 0)
            - (float) ($reverseRow ? $reverseRow->amount : 0);
        $received = (float) ($receiveMoney ? $receiveMoney->total_amount : 0) + (float) ($upi ? $upi->total_amount : 0);

        $cards = [
            ['key' => 'success', 'label' => 'Success', 'amount' => $this->money($success ? $success->total_amount : 0), 'hint' => 'Hits: '.(int) ($success ? $success->hits : 0)],
            ['key' => 'pending', 'label' => 'Pending', 'amount' => $this->money($pending ? $pending->total_amount : 0), 'hint' => 'Hits: '.(int) ($pending ? $pending->hits : 0)],
            ['key' => 'failed', 'label' => 'Failed', 'amount' => $this->money($failed ? $failed->total_amount : 0), 'hint' => 'Hits: '.(int) ($failed ? $failed->hits : 0)],
            ['key' => 'refund', 'label' => 'Refund', 'amount' => $this->money($refund ? $refund->total_amount : 0), 'hint' => 'Hits: '.(int) ($refund ? $refund->hits : 0)],
            ['key' => 'commission', 'label' => 'Commission', 'amount' => $this->money($commission), 'hint' => 'Earned commission'],
            ['key' => 'receive', 'label' => 'Money Received', 'amount' => $this->money($received), 'hint' => 'Fund received'],
        ];

        if ($mode === 'profit') {
            return array_values(array_filter($cards, function ($card) {
                return in_array($card['key'], ['commission', 'receive'], true);
            }));
        }

        return $cards;
    }

    private function drillQuery(int $userId, string $fromDt, string $toDt, string $category, Request $post)
    {
        $query = DB::table('reports')
            ->where('user_id', $userId)
            ->whereBetween('created_at', [$fromDt, $toDt]);

        if ($category === 'success') {
            $query->where('transaction_type', 'Recharge')->where('status', 'Success');
        } elseif ($category === 'pending') {
            $query->where('transaction_type', 'Recharge')->where('status', 'Pending');
        } elseif ($category === 'failed') {
            $query->where('transaction_type', 'Recharge')->where('status', 'Failed');
        } elseif ($category === 'refund') {
            $query->where('transaction_type', 'Refund');
        } elseif ($category === 'commission') {
            $query->whereIn('transaction_type', ['Commission', 'Reverse Commission']);
        } else {
            $query->whereIn('transaction_type', ['Receive Money', 'Upi Add Money']);
        }

        $orderId = trim((string) $post->get('order_id'));
        $number = trim((string) $post->get('number'));
        if ($orderId !== '') {
            $query->where('order_id', $orderId);
        }
        if ($number !== '') {
            $query->where('number', $number);
        }

        return $query;
    }

    private function rowsTable($rows, string $category, int $page, int $limit, int $total): string
    {
        if ($total === 0) {
            return '<h4 class="text-center text-secondary my-3">No records</h4>';
        }

        $recharge = in_array($category, ['success', 'pending', 'failed'], true);
        $html = '<div class="table-responsive"><table class="table table-bordered table-sm align-middle"><thead><tr>';
        $html .= '<th>Date</th><th>Type</th><th>Order</th><th>Number</th><th>Amount</th>';
        if ($recharge) {
            $html .= '<th>Commission</th>';
        }
        $html .= '<th>Status</th><th>Opening</th><th>Closing</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $amount = $category === 'commission' ? $row->amount : ($row->total_amount ?? $row->amount);
            $html .= '<tr><td>'.$this->h($row->transaction_date ?: $row->created_at).'</td>';
            $html .= '<td>'.$this->h($row->transaction_type).'</td>';
            $html .= '<td>'.$this->h($row->order_id).'</td>';
            $html .= '<td>'.$this->h($row->number).'</td>';
            $html .= '<td>'.$this->money($amount).'</td>';
            if ($recharge) {
                $html .= '<td>'.$this->money($row->commission).'</td>';
            }
            $html .= '<td>'.$this->h($row->status).'</td>';
            $html .= '<td>'.$this->money($row->opening_balance).'</td>';
            $html .= '<td>'.$this->money($row->closing_balance).'</td></tr>';
        }
        $html .= '</tbody></table></div>';
        $html .= $this->pager($page, $limit, $total, 'db-page');

        return $html;
    }

    private function fundQuery(int $userId, string $fromDt, string $toDt, Request $post)
    {
        $query = DB::table('reports')
            ->leftJoin('users as c', 'c.id', '=', 'reports.credit_user_id')
            ->leftJoin('users as d', 'd.id', '=', 'reports.debit_user_id')
            ->where('reports.user_id', $userId)
            ->whereBetween('reports.created_at', [$fromDt, $toDt])
            ->whereIn('reports.transaction_type', [
                'Transfer Money', 'Receive Money', 'Upi Add Money',
                'Self Money', 'Money Reverse', 'Reverse Money',
            ])
            ->select(
                'reports.id',
                'reports.transaction_date',
                'reports.created_at',
                'reports.transaction_type',
                'reports.order_id',
                'reports.remark',
                'reports.total_amount',
                'reports.fund_type',
                'reports.opening_balance',
                'reports.closing_balance',
                'reports.status',
                'c.first_name as c_first_name',
                'c.outlet_name as c_outlet_name',
                'c.mobile_number as c_mobile_number',
                'd.first_name as d_first_name',
                'd.outlet_name as d_outlet_name',
                'd.mobile_number as d_mobile_number'
            );

        $orderId = trim((string) $post->get('order_id'));
        if ($orderId !== '') {
            $query->where('reports.order_id', $orderId);
        }

        return $query;
    }

    private function fundTable($rows, int $page, int $limit, int $total): string
    {
        if ($total === 0) {
            return '<h4 class="text-center text-secondary my-3">No records</h4>';
        }

        $html = '<div class="table-responsive"><table class="table table-bordered table-sm align-middle"><thead><tr>';
        $html .= '<th>Date</th><th>Type</th><th>Order</th><th>From</th><th>To</th><th>Amount</th><th>Credit/Debit</th><th>Opening</th><th>Closing</th><th>Remark</th>';
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr><td>'.$this->h($row->transaction_date ?: $row->created_at).'</td>';
            $html .= '<td>'.$this->h($row->transaction_type).'</td>';
            $html .= '<td>'.$this->h($row->order_id).'</td>';
            $html .= '<td>'.$this->h($this->partyName($row, 'd')).'</td>';
            $html .= '<td>'.$this->h($this->partyName($row, 'c')).'</td>';
            $html .= '<td>'.$this->money($row->total_amount).'</td>';
            $html .= '<td>'.$this->h($row->fund_type).'</td>';
            $html .= '<td>'.$this->money($row->opening_balance).'</td>';
            $html .= '<td>'.$this->money($row->closing_balance).'</td>';
            $html .= '<td>'.$this->h($row->remark).'</td></tr>';
        }
        $html .= '</tbody></table></div>';
        $html .= $this->pager($page, $limit, $total, 'fund-page');

        return $html;
    }

    private function partyName(object $row, string $side): string
    {
        $name = trim((string) ($row->{$side.'_first_name'} ?? ''));
        $outlet = trim((string) ($row->{$side.'_outlet_name'} ?? ''));
        $mobile = trim((string) ($row->{$side.'_mobile_number'} ?? ''));
        $label = $outlet !== '' ? $outlet : $name;
        if ($label === '') {
            return 'Admin';
        }
        if ($mobile !== '') {
            $label .= ' ('.$mobile.')';
        }

        return $label;
    }

    private function pager(int $page, int $limit, int $total, string $class): string
    {
        $pages = (int) ceil($total / $limit);
        $from = (($page - 1) * $limit) + 1;
        $to = min($total, $page * $limit);
        $html = '<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2">';
        $html .= '<span class="text-muted">Showing '.$from.' to '.$to.' of '.$total.'</span><ul class="pagination mb-0">';
        for ($i = 1; $i <= $pages && $i <= 20; $i++) {
            $active = $i === $page ? ' active' : '';
            $html .= '<li class="page-item'.$active.'"><a href="javascript:void(0)" class="page-link '.$class.'" data-page="'.$i.'">'.$i.'</a></li>';
        }
        $html .= '</ul></div>';

        return $html;
    }

    private function summaryDownload(Request $post, string $fallbackMode)
    {
        $userId = (int) Session::get('user_id');
        abort_unless($userId > 0, 403);
        $mode = $this->reportMode($post);
        if ($post->get('mode') === null || $post->get('mode') === '') {
            $mode = $fallbackMode;
        }
        [$from, $to, $fromDt, $toDt] = $this->reportRange($post);
        $category = $this->cleanCategory($post, $mode);
        $name = $mode === 'profit' ? 'profit-report' : 'daybook';

        if ($category === '') {
            $cards = $this->summaryCards($userId, $fromDt, $toDt, $mode);
            $filename = $name.'-'.$from.'-to-'.$to.'.csv';

            return response()->streamDownload(function () use ($cards, $userId, $fromDt, $toDt) {
                $out = fopen('php://output', 'w');
                $period = report_period_balances($userId, $fromDt, $toDt);
                fputcsv($out, ['Opening balance', $this->money($period['opening']), '']);
                fputcsv($out, ['Closing balance', $this->money($period['closing']), '']);
                fputcsv($out, ['Card', 'Amount', 'Detail']);
                foreach ($cards as $card) {
                    fputcsv($out, $this->guardCells([$card['label'], $card['amount'], $card['hint']]));
                }
                fclose($out);
            }, $filename, ['Content-Type' => 'text/csv']);
        }

        $query = $this->drillQuery($userId, $fromDt, $toDt, $category, $post);
        $filename = $name.'-'.$category.'-'.$from.'-to-'.$to.'.csv';

        return response()->streamDownload(function () use ($query, $category) {
            $out = fopen('php://output', 'w');
            $recharge = in_array($category, ['success', 'pending', 'failed'], true);
            $head = ['Date', 'Type', 'Order', 'Number', 'Amount'];
            if ($recharge) {
                $head[] = 'Commission';
            }
            array_push($head, 'Status', 'Opening', 'Closing');
            fputcsv($out, $head);
            foreach ($query->orderByDesc('id')->limit(50000)->cursor() as $row) {
                $amount = $category === 'commission' ? $row->amount : ($row->total_amount ?? $row->amount);
                $cells = [
                    (string) ($row->transaction_date ?: $row->created_at),
                    (string) ($row->transaction_type ?? ''),
                    (string) ($row->order_id ?? ''),
                    (string) ($row->number ?? ''),
                    $this->money($amount),
                ];
                if ($recharge) {
                    $cells[] = $this->money($row->commission);
                }
                $cells[] = (string) ($row->status ?? '');
                $cells[] = $this->money($row->opening_balance);
                $cells[] = $this->money($row->closing_balance);
                fputcsv($out, $this->guardCells($cells));
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    private function money($value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function h($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    private function guardCells(array $cells): array
    {
        return array_map(function ($value) {
            $value = str_replace(["\r", "\n"], ' ', (string) $value);
            if ($value !== '' && in_array($value[0], ['=', '+', '-', '@'], true)) {
                $value = "'".$value;
            }

            return $value;
        }, $cells);
    }
}
