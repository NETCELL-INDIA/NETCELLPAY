<?php

namespace App\Http\Controllers\Admin;

use App\Common;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LoginHistoryReportController extends Controller
{
    public function index(Request $request)
    {
        return $this->render($request, false);
    }

    public function employees(Request $request)
    {
        return $this->render($request, true);
    }

    private function render(Request $request, bool $staffOnly)
    {
        Common::ensureLoginHistoriesTable();

        $mobile = preg_replace('/\D+/', '', trim((string) $request->get('mobile', '')));
        $fromDate = $request->get('from_date') ?: Carbon::today()->format('Y-m-d');
        $toDate = $request->get('to_date') ?: Carbon::today()->format('Y-m-d');
        $loginBy = strtoupper(trim((string) $request->get('login_by', '')));
        $perPage = in_array((int) $request->get('show'), [10, 25, 50, 100], true)
            ? (int) $request->get('show')
            : 25;

        if ($fromDate > $toDate) {
            [$fromDate, $toDate] = [$toDate, $fromDate];
        }

        $base = $this->baseQuery($staffOnly, $fromDate, $toDate, $mobile, $loginBy);
        $summary = $this->buildSummary(clone $base);

        if ($request->get('export') === '1') {
            return $this->exportCsv(clone $base, $staffOnly);
        }

        $logs = (clone $base)
            ->orderByDesc('lh.id')
            ->paginate($perPage)
            ->withQueryString();

        $logs->getCollection()->transform(fn ($row) => $this->transformRow($row));

        $pageTitle = $staffOnly ? 'Employee Login History' : 'Login History';
        $historyRoute = $staffOnly ? route('employeeLoginHistory') : route('usersLoginHistory');

        return view('admin.users.login-history', compact(
            'logs',
            'mobile',
            'fromDate',
            'toDate',
            'pageTitle',
            'historyRoute',
            'staffOnly',
            'summary',
            'loginBy',
            'perPage'
        ));
    }

    private function baseQuery(bool $staffOnly, string $fromDate, string $toDate, string $mobile, string $loginBy)
    {
        $query = DB::table('login_histories as lh')
            ->leftJoin('users as u', 'u.id', '=', 'lh.user_id')
            ->leftJoin('roles as r', 'r.id', '=', 'u.role_id');

        if ($staffOnly) {
            $query->whereIn('u.role_id', [1, 2, 4, 5]);
        }

        $query->whereBetween('lh.created_at', [$fromDate.' 00:00:00', $toDate.' 23:59:59']);

        if ($mobile !== '') {
            $query->where('u.mobile_number', 'like', '%'.$mobile.'%');
        }

        if ($loginBy !== '' && $loginBy !== 'ALL') {
            $query->whereRaw('UPPER(COALESCE(lh.login_path, "WEB")) = ?', [$loginBy]);
        }

        $select = [
            'lh.id',
            'lh.user_id',
            'lh.ip_address',
            'lh.login_path',
            'lh.created_at',
            'u.first_name',
            'u.middle_name',
            'u.last_name',
            'u.outlet_name',
            'u.mobile_number',
            'r.role_name',
        ];

        foreach (['latitude', 'longitude', 'browser', 'platform', 'device_type'] as $column) {
            if (Schema::hasColumn('login_histories', $column)) {
                $select[] = 'lh.'.$column;
            }
        }

        return $query->select($select);
    }

    private function buildSummary($query): array
    {
        $total = (clone $query)->count();
        $users = (int) ((clone $query)->selectRaw('COUNT(DISTINCT lh.user_id) as aggregate')->value('aggregate'));
        $web = (clone $query)->where(function ($w) {
            $w->whereNull('lh.login_path')
                ->orWhere('lh.login_path', '')
                ->orWhereRaw('UPPER(lh.login_path) = ?', ['WEB']);
        })->count();
        $withLocation = 0;
        if (Schema::hasColumn('login_histories', 'latitude') && Schema::hasColumn('login_histories', 'longitude')) {
            $withLocation = (clone $query)
                ->whereNotNull('lh.latitude')
                ->whereNotNull('lh.longitude')
                ->where(function ($w) {
                    $w->where('lh.latitude', '!=', 0)->orWhere('lh.longitude', '!=', 0);
                })
                ->count();
        }

        return [
            'total' => $total,
            'users' => $users,
            'with_location' => $withLocation,
            'web' => $web,
            'app' => max(0, $total - $web),
        ];
    }

    private function transformRow($row)
    {
        $name = trim(implode(' ', array_filter([
            $row->first_name ?? '',
            $row->middle_name ?? '',
            $row->last_name ?? '',
        ])));
        if ($name === '') {
            $name = $row->outlet_name ?: ('User #'.($row->user_id ?? $row->id ?? ''));
        }

        $lat = property_exists($row, 'latitude') ? $row->latitude : null;
        $lng = property_exists($row, 'longitude') ? $row->longitude : null;
        $row->latitude = $lat;
        $row->longitude = $lng;
        $row->display_name = $name;
        $row->maps_url = Common::googleMapsUrl($lat, $lng);
        $row->login_by = strtoupper((string) ($row->login_path ?: 'WEB'));
        $row->display_time = $row->created_at
            ? Carbon::parse($row->created_at)->format('d-m-Y h:i:s A')
            : '-';
        $row->device_label = trim(implode(' · ', array_filter([
            $row->device_type ?? null,
            $row->platform ?? null,
            $row->browser ?? null,
        ]))) ?: '-';

        return $row;
    }

    private function exportCsv($query, bool $staffOnly): StreamedResponse
    {
        $filename = ($staffOnly ? 'employee-login-history-' : 'login-history-').date('Ymd-His').'.csv';
        $rows = $query->orderByDesc('lh.id')->limit(5000)->get()->map(fn ($row) => $this->transformRow($row));

        return response()->streamDownload(function () use ($rows, $staffOnly) {
            $out = fopen('php://output', 'w');
            $header = ['#', 'Name'];
            if ($staffOnly) {
                $header[] = 'Role';
            }
            $header = array_merge($header, ['Mobile', 'IP Address', 'Login By', 'Date Time', 'Latitude', 'Longitude', 'Device', 'Maps URL']);
            fputcsv($out, $header);
            $i = 1;
            foreach ($rows as $row) {
                $line = [$i++, $row->display_name];
                if ($staffOnly) {
                    $line[] = $row->role_name ?: '-';
                }
                $line = array_merge($line, [
                    $row->mobile_number ?: '-',
                    $row->ip_address ?: '-',
                    $row->login_by,
                    $row->display_time,
                    $row->latitude ?: '-',
                    $row->longitude ?: '-',
                    $row->device_label,
                    $row->maps_url ?: '',
                ]);
                fputcsv($out, $line);
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
