<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\DuplicateRechargeBlockService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DuplicateRechargeBlockController extends Controller
{
    public function index()
    {
        DuplicateRechargeBlockService::ensureTable();
        $interval = DuplicateRechargeBlockService::intervalMinutes();

        return view('admin.recharge-reports.duplicate-recharge-blocks', [
            'intervalMinutes' => $interval,
            'intervalDisabled' => $interval <= 0,
        ]);
    }

    private function baseQuery(Request $request)
    {
        DuplicateRechargeBlockService::ensureTable();
        $q = DB::table('duplicate_recharge_blocks as d');

        $from = $request->from_date ?: Carbon::today()->subDays(7)->format('Y-m-d');
        $to = $request->to_date ?: Carbon::today()->format('Y-m-d');
        $q->whereBetween('d.created_at', [$from.' 00:00:00', $to.' 23:59:59']);

        if ($request->filled('mobile_number')) {
            $mobile = preg_replace('/\D+/', '', (string) $request->mobile_number);
            if ($mobile !== '') {
                $q->where('d.mobile_number', 'like', '%'.$mobile.'%');
            }
        }
        if ($request->filled('user_id')) {
            $q->where('d.user_id', (int) $request->user_id);
        }
        if ($request->filled('transaction_id')) {
            $txn = trim((string) $request->transaction_id);
            $q->where(function ($w) use ($txn) {
                $w->where('d.previous_order_id', $txn)
                    ->orWhere('d.previous_report_id', $txn);
                if (ctype_digit($txn)) {
                    $w->orWhere('d.id', (int) $txn)
                        ->orWhere('d.previous_report_id', (int) $txn);
                }
            });
        }
        if ($request->filled('blocked_status')) {
            $st = strtolower(trim((string) $request->blocked_status));
            if ($st === 'blocked') {
                $q->where('d.block_reason', '!=', '');
            } elseif ($st !== '' && $st !== 'all') {
                $q->where('d.previous_status', 'like', '%'.$request->blocked_status.'%');
            }
        }

        return $q;
    }

    public function list(Request $request)
    {
        if (! Schema::hasTable('duplicate_recharge_blocks')) {
            return response()->json([
                'type' => 'success',
                'rows' => '<tr><td colspan="10" class="text-center text-muted py-4">No duplicate blocks logged yet.</td></tr>',
                'pagination' => '',
                'summary' => ['total' => 0, 'today' => 0],
            ]);
        }

        $limit = (int) ($request->show ?: 25);
        if (! in_array($limit, [10, 25, 50, 100], true)) {
            $limit = 25;
        }
        $page = max(1, (int) ($request->page ?: 1));
        $offset = ($page - 1) * $limit;

        $base = $this->baseQuery($request);
        $total = (clone $base)->count();
        $rows = (clone $base)->orderByDesc('d.id')->offset($offset)->limit($limit)->get();

        $html = '';
        if ($rows->isEmpty()) {
            $html = '<tr><td colspan="10" class="text-center text-muted py-4">No data available in table</td></tr>';
        } else {
            $i = $offset + 1;
            foreach ($rows as $row) {
                $html .= '<tr>'
                    .'<td>'.$i++.'</td>'
                    .'<td>'.e((string) $row->created_at).'</td>'
                    .'<td>'.(int) $row->user_id.'</td>'
                    .'<td>'.e((string) ($row->user_name ?? '-')).'</td>'
                    .'<td>'.e(DuplicateRechargeBlockService::maskMobile((string) ($row->mobile_number ?? ''))).'</td>'
                    .'<td>'.number_format((float) $row->amount, 2).'</td>'
                    .'<td>'.e((string) ($row->previous_order_id ?: ($row->previous_report_id ?: '-'))).'</td>'
                    .'<td>'.e((string) ($row->previous_status ?? '-')).'</td>'
                    .'<td>'.e((string) ($row->block_reason ?? '-')).'</td>'
                    .'<td>'.e(self::waitCell($row)).'</td>'
                    .'</tr>';
            }
        }

        $pages = max(1, (int) ceil($total / $limit));
        $pagination = 'Showing '.($total ? ($offset + 1) : 0).' to '.min($offset + $limit, $total).' of '.$total
            .' &nbsp; Page '.$page.' / '.$pages;

        $today = DuplicateRechargeBlockService::countBlocked(Carbon::today());

        return response()->json([
            'type' => 'success',
            'rows' => $html,
            'pagination' => $pagination,
            'page' => $page,
            'pages' => $pages,
            'summary' => [
                'total' => $total,
                'today' => $today,
                'interval' => DuplicateRechargeBlockService::intervalMinutes(),
            ],
        ]);
    }

    public function download(Request $request)
    {
        if (! Schema::hasTable('duplicate_recharge_blocks')) {
            return response('No data', 200, [
                'Content-Type' => 'text/csv',
                'Content-Disposition' => 'attachment; filename="duplicate-recharge-blocks.csv"',
            ]);
        }

        $rows = $this->baseQuery($request)->orderByDesc('d.id')->limit(5000)->get();
        $fh = fopen('php://temp', 'w+');
        fputcsv($fh, [
            'Date & Time', 'User ID', 'User Name', 'Mobile Number', 'Recharge Amount',
            'Previous Transaction ID', 'Previous Transaction Status', 'Block Reason', 'Remaining Wait Time',
        ]);
        foreach ($rows as $row) {
            fputcsv($fh, [
                (string) $row->created_at,
                (int) $row->user_id,
                (string) ($row->user_name ?? ''),
                DuplicateRechargeBlockService::maskMobile((string) ($row->mobile_number ?? '')),
                number_format((float) $row->amount, 2, '.', ''),
                (string) ($row->previous_order_id ?: $row->previous_report_id),
                (string) ($row->previous_status ?? ''),
                (string) ($row->block_reason ?? ''),
                self::waitCell($row),
            ]);
        }
        rewind($fh);
        $csv = stream_get_contents($fh) ?: '';
        fclose($fh);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="duplicate-recharge-blocks-'.date('Ymd-His').'.csv"',
        ]);
    }

    /**
     * Prevention countdown is shown only when the blocked retry followed a SUCCESS.
     */
    private static function waitCell(object $row): string
    {
        $status = strtolower(trim((string) ($row->previous_status ?? '')));
        $reason = (string) ($row->block_reason ?? '');
        if ($reason === 'interval_duplicate' && in_array($status, ['success', 'successful'], true)) {
            return DuplicateRechargeBlockService::formatWait((int) ($row->remaining_seconds ?? 0));
        }

        return '—';
    }
}
