<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;

class ApiPricingController extends Controller
{
    public function index(Request $request)
    {
        $user = DB::table('users')
            ->where('id', Session::get('user_id'))
            ->where('login_key', Session::get('login_key'))
            ->whereNotIn('role_id', [1, 2])
            ->first();
        abort_unless($user, 403);

        \helpers::ensureApiPartnerCommissionColumns();
        \helpers::ensureDenominationCommissionTable();

        $bucket = (string) $request->query('bucket', 'all');
        if (! in_array($bucket, ['all', 'prepaid', 'postpaid', 'dth', 'bbps'], true)) {
            $bucket = 'all';
        }
        [$from, $to] = $this->range($request);
        $fromDt = $from.' 00:00:00';
        $toDt = $to.' 23:59:59';

        $services = DB::table('services')->get();
        $bucketIds = ['prepaid' => [], 'postpaid' => [], 'dth' => [], 'bbps' => []];
        $serviceNames = [];
        foreach ($services as $service) {
            $name = $this->bucketName($service);
            $bucketIds[$name][] = (int) $service->id;
            $serviceNames[(int) $service->id] = (string) ($service->service_name ?? '');
        }

        $plan = $this->plan($user);
        $rates = $this->rates($user, $bucket === 'all' ? [] : $bucketIds[$bucket]);
        $slabs = $this->slabs((int) $user->scheme_id, $rates->pluck('provider_id')->filter()->all());
        $totals = $this->totals((int) $user->id, $fromDt, $toDt);

        return view('users.profile.api-pricing', [
            'bucket' => $bucket,
            'from' => $from,
            'to' => $to,
            'plan' => $plan,
            'rates' => $rates,
            'slabs' => $slabs,
            'serviceNames' => $serviceNames,
            'bucketNames' => $this->namesForServices($services),
            'roleId' => (int) $user->role_id,
            'totals' => $totals,
            'history' => $this->history((int) $user->id, $fromDt, $toDt),
        ]);
    }

    private function rates(object $user, array $serviceIds)
    {
        if ((int) $user->scheme_id <= 0) {
            return collect();
        }
        $query = DB::table('providers as p')
            ->leftJoin('scheme_commissions as sc', function ($join) use ($user) {
                $join->on('sc.provider_id', '=', 'p.id')
                    ->where('sc.scheme_id', (int) $user->scheme_id);
            })
            ->where('sc.scheme_id', (int) $user->scheme_id)
            ->where('p.deleted_at', 0)
            ->orderBy('p.service_id')
            ->orderBy('p.provider_name')
            ->limit(400);
        if ($serviceIds !== []) {
            $query->whereIn('p.service_id', $serviceIds);
        }

        return $query->get([
            'p.id as provider_id',
            'p.provider_name',
            'p.service_id',
            'p.status as provider_status',
            'sc.ap_amount_type',
            'sc.ap_amount_value',
            'sc.rt_amount_type',
            'sc.rt_amount_value',
            'sc.dt_amount_type',
            'sc.dt_amount_value',
            'sc.md_amount_type',
            'sc.md_amount_value',
        ]);
    }

    private function slabs(int $schemeId, array $providerIds)
    {
        if ($schemeId <= 0 || $providerIds === [] || ! Schema::hasTable('scheme_commission_denominations')) {
            return collect();
        }
        try {
            return DB::table('scheme_commission_denominations')
                ->where('scheme_id', $schemeId)
                ->whereIn('provider_id', $providerIds)
                ->orderBy('min_amount')
                ->get()
                ->groupBy('provider_id');
        } catch (\Throwable $e) {
            return collect();
        }
    }

    private function plan(object $user): array
    {
        $id = (int) ($user->scheme_id ?? 0);
        $name = '';
        if ($id > 0 && Schema::hasTable('schemes')) {
            $scheme = DB::table('schemes')->where('id', $id)->first();
            if ($scheme) {
                foreach (['scheme_name', 'name', 'title'] as $column) {
                    if (isset($scheme->{$column}) && trim((string) $scheme->{$column}) !== '') {
                        $name = trim((string) $scheme->{$column});
                        break;
                    }
                }
            }
        }

        return ['id' => $id, 'name' => $name !== '' ? $name : ($id > 0 ? 'Plan '.$id : '')];
    }

    private function totals(int $userId, string $fromDt, string $toDt): array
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
        $net = round($recharge + $credited - $reversed, 2);

        return [
            'recharge' => round($recharge, 2),
            'credited' => round($credited, 2),
            'reversed' => round($reversed, 2),
            'net' => $net,
        ];
    }

    private function history(int $userId, string $fromDt, string $toDt)
    {
        return DB::table('reports')
            ->where('user_id', $userId)
            ->whereBetween('created_at', [$fromDt, $toDt])
            ->where(function ($query) {
                $query->where(function ($row) {
                    $row->where('transaction_type', 'Recharge')
                        ->whereIn('status', ['Success', 'Pending'])
                        ->where('commission', '!=', 0);
                })->orWhere(function ($row) {
                    $row->where('transaction_type', 'Commission')->where('status', 'Success');
                })->orWhere(function ($row) {
                    $row->where('transaction_type', 'Reverse Commission')->where('status', 'Success');
                });
            })
            ->orderByDesc('id')
            ->limit(100)
            ->get(['created_at', 'order_id', 'number', 'transaction_type', 'status', 'commission', 'amount']);
    }

    private function range(Request $request): array
    {
        $today = Carbon::today()->format('Y-m-d');
        $from = (string) $request->query('from_date', $today);
        $to = (string) $request->query('to_date', $from);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $from = $today;
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $to = $from;
        }
        if ($to < $from) {
            $to = $from;
        }

        return [$from, $to];
    }

    private function bucketName(object $service): string
    {
        $id = (int) ($service->id ?? 0);
        $group = \helpers::serviceCatalogGroup($service);
        if ($id === 1) {
            return 'prepaid';
        }
        if ($id === 2) {
            return 'dth';
        }
        if ($id === 4 && $group === 'recharge') {
            return 'postpaid';
        }
        if ($group === 'bbps') {
            return 'bbps';
        }
        $name = strtolower((string) ($service->service_name ?? ''));
        if (str_contains($name, 'postpaid')) {
            return 'postpaid';
        }
        if (str_contains($name, 'dth')) {
            return 'dth';
        }
        if (str_contains($name, 'prepaid') || str_contains($name, 'mobile')) {
            return 'prepaid';
        }

        return 'bbps';
    }

    private function namesForServices($services): array
    {
        $names = [];
        foreach ($services as $service) {
            $names[(int) $service->id] = $this->bucketName($service);
        }

        return $names;
    }
}
