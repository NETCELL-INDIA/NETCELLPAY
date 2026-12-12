<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use App\Services\SimplePdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;

class ReportDownloadsController extends Controller
{
    public function index(Request $request)
    {
        $user = $this->user();
        abort_unless($user, 403);
        [$day, $monthFrom, $monthTo, $month] = $this->ranges($request);
        $dayFrom = $day.' 00:00:00';
        $dayTo = $day.' 23:59:59';
        $monthStart = $monthFrom.' 00:00:00';
        $monthEnd = $monthTo.' 23:59:59';

        return view('users.user-reports.downloads', [
            'day' => $day,
            'month' => $month,
            'monthFrom' => $monthFrom,
            'monthTo' => $monthTo,
            'dailyCount' => $this->countRows($user->id, $dayFrom, $dayTo),
            'monthlyCount' => $this->countRows($user->id, $monthStart, $monthEnd),
            'wallet' => report_period_balances($user->id, $dayFrom, $dayTo),
            'operators' => $this->operators($user->id, $dayFrom, $dayTo),
            'statuses' => $this->statuses($user->id, $dayFrom, $dayTo),
            'commission' => $this->commission($user->id, $dayFrom, $dayTo),
            'invoices' => $this->invoices($user->id, $monthStart, $monthEnd),
        ]);
    }

    public function file(Request $request)
    {
        $user = $this->user();
        abort_unless($user, 403);
        $name = (string) $request->query('report');
        $allowed = ['daily', 'monthly', 'wallet', 'operator', 'status', 'commission', 'gst'];
        if (! in_array($name, $allowed, true)) {
            abort(404);
        }
        [$day, $monthFrom, $monthTo] = $this->ranges($request);
        $from = $name === 'monthly' || $name === 'gst' ? $monthFrom : $day;
        $to = $name === 'monthly' || $name === 'gst' ? $monthTo : $day;
        $pack = $this->pack($user->id, $name, $from.' 00:00:00', $to.' 23:59:59');
        $format = $request->query('format') === 'pdf' ? 'pdf' : 'xls';
        if ($format === 'pdf') {
            $lines = array_merge([$pack['title'], $from.' to '.$to], $pack['notes']);
            foreach (array_slice($pack['rows'], 0, 35) as $row) {
                $lines[] = implode(' | ', $row);
            }
            if (count($pack['rows']) > 35) {
                $lines[] = 'Excel download has the rest of the rows. This PDF keeps the first 35.';
            }

            return response(SimplePdf::render($lines), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$name.'-'.$from.'.pdf"',
            ]);
        }

        $html = '<html><head><meta charset="UTF-8"></head><body><p>'.e($pack['title']).'</p><table border="1">';
        foreach ($pack['notes'] as $note) {
            $html .= '<tr><td colspan="'.count($pack['headers']).'">'.e($note).'</td></tr>';
        }
        $html .= '<tr>';
        foreach ($pack['headers'] as $header) {
            $html .= '<th>'.e($header).'</th>';
        }
        $html .= '</tr>';
        foreach ($pack['rows'] as $row) {
            $html .= '<tr>';
            foreach ($row as $cell) {
                $html .= '<td>'.e($this->plain($cell)).'</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</table></body></html>';

        return response($html, 200, [
            'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'-'.$from.'.xls"',
        ]);
    }

    private function pack(int $userId, string $name, string $fromDt, string $toDt): array
    {
        if ($name === 'operator') {
            $rows = [];
            foreach ($this->operators($userId, $fromDt, $toDt) as $row) {
                $rows[] = [$row->provider_name, $row->status, (string) $row->hits, $this->money($row->total_amount), $this->money($row->commission)];
            }

            return ['title' => 'Operator-wise Report', 'headers' => ['Operator', 'Status', 'Hits', 'MRP', 'Commission'], 'notes' => ['Amounts are stored transaction totals.'], 'rows' => $rows];
        }
        if ($name === 'status') {
            $rows = [];
            foreach ($this->statuses($userId, $fromDt, $toDt) as $row) {
                $rows[] = [$row['type'], $row['status'], (string) $row['hits'], $this->money($row['amount'])];
            }

            return ['title' => 'Success / Failure Report', 'headers' => ['Type', 'Status', 'Hits', 'MRP'], 'notes' => ['Pending is not counted as failure.'], 'rows' => $rows];
        }
        if ($name === 'commission') {
            $totals = $this->commission($userId, $fromDt, $toDt);
            $rows = [[
                'Recharge commission',
                $this->money($totals['recharge']),
                'Credited',
                $this->money($totals['credited']),
                'Reversed',
                $this->money($totals['reversed']),
                'Net',
                $this->money($totals['net']),
            ]];

            return ['title' => 'Commission Report', 'headers' => ['Item', 'Amount', 'Item', 'Amount', 'Item', 'Amount', 'Item', 'Amount'], 'notes' => ['Net uses recharge success and pending commission, plus commission credits, minus reverse commission.'], 'rows' => $rows];
        }
        if ($name === 'gst') {
            $rows = [];
            foreach ($this->invoices($userId, $fromDt, $toDt) as $row) {
                $rows[] = [(string) $row->invoice_number, (string) $row->invoice_date, $this->money($row->taxable_amount), $this->money($row->grand_total), (string) $row->status];
            }

            return ['title' => 'GST Invoice list', 'headers' => ['Invoice', 'Date', 'Taxable', 'Total', 'Status'], 'notes' => ['Issued service-fee invoices only. Recharge is not taxed here.'], 'rows' => $rows];
        }

        $wallet = $name === 'wallet';
        $period = report_period_balances($userId, $fromDt, $toDt);
        $headers = $wallet
            ? ['Date', 'Order', 'Type', 'Credit', 'Debit', 'Opening', 'Closing']
            : ['Date', 'Order', 'Type', 'Status', 'Number', 'Amount', 'MRP', 'Commission'];
        $rows = [];
        $query = DB::table('reports')->where('user_id', $userId)->whereBetween('created_at', [$fromDt, $toDt])->orderByDesc('id')->limit(4000);
        foreach ($query->cursor() as $row) {
            if ($wallet) {
                $credit = strcasecmp((string) $row->fund_type, 'Credit') === 0;
                $rows[] = [
                    (string) ($row->transaction_date ?: $row->created_at),
                    (string) $row->order_id,
                    (string) $row->transaction_type,
                    $credit ? $this->money($row->amount) : '',
                    $credit ? '' : $this->money($row->amount),
                    $this->money($row->opening_balance),
                    $this->money($row->closing_balance),
                ];
            } else {
                $rows[] = [
                    (string) ($row->transaction_date ?: $row->created_at),
                    (string) $row->order_id,
                    (string) $row->transaction_type,
                    (string) $row->status,
                    (string) $row->number,
                    $this->money($row->amount),
                    $this->money($row->total_amount),
                    $this->money($row->commission),
                ];
            }
        }

        return [
            'title' => $wallet ? 'Wallet Statement' : ($name === 'monthly' ? 'Monthly Transaction Report' : 'Daily Transaction Report'),
            'headers' => $headers,
            'notes' => ['Opening '.$this->money($period['opening']), 'Closing '.$this->money($period['closing']), 'Debit and credit use the stored amount.'],
            'rows' => $rows,
        ];
    }

    private function operators(int $userId, string $fromDt, string $toDt)
    {
        return DB::table('reports as r')
            ->leftJoin('providers as p', 'p.id', '=', 'r.provider_id')
            ->where('r.user_id', $userId)
            ->whereBetween('r.created_at', [$fromDt, $toDt])
            ->where('r.transaction_type', 'Recharge')
            ->whereIn('r.status', ['Success', 'Failed'])
            ->groupBy('r.provider_id', 'r.status', 'p.provider_name')
            ->orderBy('p.provider_name')
            ->limit(400)
            ->get([
                DB::raw("COALESCE(p.provider_name, 'Unknown') as provider_name"),
                'r.status',
                DB::raw('COUNT(*) as hits'),
                DB::raw('COALESCE(SUM(r.total_amount), 0) as total_amount'),
                DB::raw('COALESCE(SUM(r.commission), 0) as commission'),
            ]);
    }

    private function statuses(int $userId, string $fromDt, string $toDt): array
    {
        $rows = [];
        foreach (['Recharge', 'Bill Pay'] as $type) {
            foreach (['Success', 'Failed'] as $status) {
                $query = DB::table('reports')
                    ->where('user_id', $userId)
                    ->whereBetween('created_at', [$fromDt, $toDt])
                    ->where('transaction_type', $type)
                    ->where('status', $status);
                $rows[] = [
                    'type' => $type,
                    'status' => $status,
                    'hits' => (int) (clone $query)->count(),
                    'amount' => (float) (clone $query)->sum('total_amount'),
                ];
            }
        }

        return $rows;
    }

    private function commission(int $userId, string $fromDt, string $toDt): array
    {
        $sum = function (string $type, string $status, string $column) use ($userId, $fromDt, $toDt): float {
            return (float) DB::table('reports')
                ->where('user_id', $userId)
                ->whereBetween('created_at', [$fromDt, $toDt])
                ->where('transaction_type', $type)
                ->where('status', $status)
                ->sum($column);
        };
        $recharge = $sum('Recharge', 'Success', 'commission') + $sum('Recharge', 'Pending', 'commission');
        $credited = $sum('Commission', 'Success', 'amount');
        $reversed = $sum('Reverse Commission', 'Success', 'amount');

        return [
            'recharge' => round($recharge, 2),
            'credited' => round($credited, 2),
            'reversed' => round($reversed, 2),
            'net' => round($recharge + $credited - $reversed, 2),
        ];
    }

    private function invoices(int $userId, string $fromDt, string $toDt)
    {
        if (! Schema::hasTable('gst_invoices') || ! Schema::hasColumn('gst_invoices', 'invoice_date')) {
            return collect();
        }

        return DB::table('gst_invoices')
            ->where('user_id', $userId)
            ->where('status', 'issued')
            ->whereBetween('invoice_date', [$fromDt, $toDt])
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'invoice_number', 'invoice_date', 'taxable_amount', 'grand_total', 'status']);
    }

    private function countRows(int $userId, string $fromDt, string $toDt): int
    {
        return (int) DB::table('reports')->where('user_id', $userId)->whereBetween('created_at', [$fromDt, $toDt])->count();
    }

    private function ranges(Request $request): array
    {
        $today = Carbon::today();
        $day = (string) $request->query('date', $today->format('Y-m-d'));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            $day = $today->format('Y-m-d');
        }
        $month = (string) $request->query('month', $today->format('Y-m'));
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = $today->format('Y-m');
        }
        try {
            $start = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfMonth();
        } catch (\Throwable $e) {
            $start = $today->copy()->startOfMonth();
            $month = $start->format('Y-m');
        }
        if ($start->greaterThan($today)) {
            $start = $today->copy()->startOfMonth();
            $month = $start->format('Y-m');
        }
        $end = $start->copy()->endOfMonth();
        if ($end->greaterThan($today)) {
            $end = $today->copy();
        }

        return [$day, $start->format('Y-m-d'), $end->format('Y-m-d'), $month];
    }

    private function user(): ?object
    {
        return DB::table('users')
            ->where('id', Session::get('user_id'))
            ->where('login_key', Session::get('login_key'))
            ->whereNotIn('role_id', [1, 2])
            ->first();
    }

    private function money($value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function plain($value): string
    {
        $value = str_replace(["\r", "\n"], ' ', (string) $value);
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@'], true)) {
            return "'".$value;
        }

        return $value;
    }
}
