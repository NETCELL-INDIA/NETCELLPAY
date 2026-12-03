<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PlanLogsReportController extends Controller
{
    private array $planModals = ['Plans', 'Roffer', 'CHECK_MOBILE', 'DTH INFO', 'HLR', 'Plan', 'ROFFER'];

    public function index()
    {
        $defaultDate = Carbon::today()->format('Y-m-d');
        if (Schema::hasTable('apilogs')) {
            $last = DB::table('apilogs')
                ->whereIn('modal', $this->planModals)
                ->orderByDesc('id')->value('created_at');
            if (!$last) {
                $last = DB::table('apilogs')->orderByDesc('id')->value('created_at');
            }
            if ($last) {
                $defaultDate = Carbon::parse($last)->format('Y-m-d');
            }
        }

        return view('admin.recharge-reports.plan-logs-report', compact('defaultDate'));
    }

    public function list(Request $request)
    {
        $empty = [
            'type' => 'success',
            'rows' => '<tr><td colspan="6" class="text-center text-muted py-4">No data available in table</td></tr>',
            'pagination' => ['page' => 1, 'show' => 10, 'total' => 0, 'from' => 0, 'to' => 0, 'last_page' => 1],
            'summary' => ['total' => 0, 'plans' => 0, 'roffer' => 0, 'hlr' => 0, 'dth' => 0],
            'payloads' => new \stdClass(),
            'fallback' => false,
        ];

        if (! Schema::hasTable('apilogs')) {
            return response()->json($empty);
        }

        $limit = in_array((int) $request->show, [10, 25, 50, 100], true) ? (int) $request->show : 10;
        $page = max(1, (int) ($request->page ?: 1));
        $offset = ($page - 1) * $limit;
        $date = $request->from_date ?: Carbon::today()->format('Y-m-d');
        $fallback = false;

        $q = DB::table('apilogs')->whereDate('created_at', $date)
            ->whereIn('modal', $this->planModals);

        if ($request->type && $request->type !== 'All') {
            $q->where('modal', 'like', '%'.$request->type.'%');
        }
        if ($request->number) {
            $term = trim((string) $request->number);
            $q->where(function ($w) use ($term) {
                $w->where('txnid', 'like', "%{$term}%")
                    ->orWhere('url', 'like', "%{$term}%")
                    ->orWhere('request', 'like', "%{$term}%")
                    ->orWhere('response', 'like', "%{$term}%");
            });
        }

        $total = (clone $q)->count();
        if ($total === 0 && (! $request->type || $request->type === 'All') && ! $request->number) {
            $q = DB::table('apilogs')->whereDate('created_at', $date);
            $total = (clone $q)->count();
            $fallback = $total > 0;
        }

        $summaryBase = DB::table('apilogs')->whereDate('created_at', $date)->whereIn('modal', $this->planModals);
        $summary = [
            'total' => (clone $summaryBase)->count(),
            'plans' => (clone $summaryBase)->where(function ($w) {
                $w->where('modal', 'like', '%Plan%');
            })->count(),
            'roffer' => (clone $summaryBase)->where(function ($w) {
                $w->where('modal', 'like', '%Roffer%')->orWhere('modal', 'like', '%ROFFER%');
            })->count(),
            'hlr' => (clone $summaryBase)->where(function ($w) {
                $w->where('modal', 'like', '%CHECK_MOBILE%')->orWhere('modal', 'like', '%HLR%');
            })->count(),
            'dth' => (clone $summaryBase)->where('modal', 'like', '%DTH%')->count(),
        ];

        $logs = (clone $q)->orderByDesc('id')->offset($offset)->limit($limit)->get();
        $html = '';
        $payloads = [];

        if ($logs->count()) {
            foreach ($logs as $log) {
                $id = (string) $log->id;
                $req = (string) ($log->request ?: $log->url ?: '');
                $resp = (string) ($log->response ?: '');
                $created = (string) $log->created_at;
                $updated = (string) ($log->updated_at ?: $log->created_at);
                $diff = '-';
                try {
                    $diff = Carbon::parse($created)->diffInSeconds(Carbon::parse($updated)).'s';
                } catch (\Throwable $e) {
                }

                $modal = (string) ($log->modal ?: '-');
                $badgeClass = $this->typeBadgeClass($modal);
                $payloads[$id] = ['req' => $req, 'res' => $resp];

                $html .= '<tr>
                    <td><code>'.e($log->txnid ?: '-').'</code></td>
                    <td><span class="type-badge '.$badgeClass.'">'.e($modal).'</span></td>
                    <td style="max-width:360px;white-space:normal">
                        <div><b>REQ:</b> <small>'.e(Str::limit($req, 90)).'</small></div>
                        <div class="mt-1"><b>RES:</b> <small>'.e(Str::limit($resp, 90)).'</small></div>
                    </td>
                    <td><small>'.e($created).'<br>'.e($updated).'</small></td>
                    <td>'.e($diff).'</td>
                    <td>
                        <button type="button" class="btn btn-sm btn-primary btn-view-plan-log" data-id="'.e($id).'">
                            <i class="ri-eye-line"></i> View
                        </button>
                    </td>
                </tr>';
            }
        } else {
            $html = '<tr><td colspan="6" class="text-center text-muted py-4">No data available in table</td></tr>';
        }

        return response()->json([
            'type' => 'success',
            'rows' => $html,
            'pagination' => [
                'page' => $page,
                'show' => $limit,
                'total' => $total,
                'from' => $total ? $offset + 1 : 0,
                'to' => min($offset + $limit, $total),
                'last_page' => max(1, (int) ceil($total / max($limit, 1))),
            ],
            'summary' => $summary,
            'payloads' => $payloads ?: new \stdClass(),
            'fallback' => $fallback,
        ]);
    }

    private function typeBadgeClass(string $modal): string
    {
        $m = strtolower($modal);
        if (str_contains($m, 'roffer')) {
            return 'type-roffer';
        }
        if (str_contains($m, 'plan')) {
            return 'type-plans';
        }
        if (str_contains($m, 'check_mobile') || str_contains($m, 'hlr')) {
            return 'type-hlr';
        }
        if (str_contains($m, 'dth')) {
            return 'type-dth';
        }

        return 'type-other';
    }
}
