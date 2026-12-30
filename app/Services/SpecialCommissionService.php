<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only list of fixed-amount denomination commissions for the app.
 * Mirrors helpers::getCommission() lookup rules without changing them.
 */
class SpecialCommissionService
{
    private const TYPES = [
        'Commission Percent' => 'percent',
        'Commission Flat' => 'flat',
    ];

    /**
     * @param  iterable<object>  $providers
     * @return array<int, array<int, array<string, mixed>>> keyed by provider id
     */
    public static function forRequest(Request $request, iterable $providers): array
    {
        try {
            $loginKey = $request->input('login_key');
            if (! is_string($loginKey) || trim($loginKey) === '') {
                return [];
            }

            $user = DB::table('users')
                ->where('login_key', $loginKey)
                ->whereNotIn('role_id', [1, 2])
                ->first();

            return $user ? self::forUser($user, $providers) : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * @param  iterable<object>  $providers
     * @return array<int, array<int, array<string, mixed>>>
     */
    public static function forUser(object $user, iterable $providers): array
    {
        $userId = (int) ($user->id ?? 0);
        $schemeId = (int) ($user->scheme_id ?? 0);
        $roleId = (int) ($user->role_id ?? 0);
        if ($schemeId <= 0 || ! in_array($roleId, [3, 4, 5, 6], true)) {
            return [];
        }
        if (! Schema::hasTable('scheme_commission_denominations') || ! Schema::hasTable('schemes')) {
            return [];
        }

        $scheme = DB::table('schemes')->where('id', $schemeId)->first();
        if (! $scheme || (int) ($scheme->status ?? 0) !== 1 || (int) ($scheme->deleted_at ?? 0) === 1) {
            return [];
        }

        $active = [];
        foreach ($providers as $provider) {
            if ((int) ($provider->status ?? 0) === 1
                && (int) ($provider->provider_down ?? 0) !== 1
                && ! \helpers::providerIsDeleted($provider)) {
                $active[(int) $provider->id] = $provider;
            }
        }
        if ($active === []) {
            return [];
        }

        $slabs = DB::table('scheme_commission_denominations')
            ->where('scheme_id', $schemeId)
            ->whereIn('provider_id', array_keys($active))
            ->whereColumn('min_amount', 'max_amount')
            ->where('min_amount', '>', 0)
            ->orderBy('min_amount')
            ->orderByDesc('id')
            ->get()
            ->groupBy(fn ($row) => (int) $row->provider_id);

        $out = [];
        $serviceOff = [];
        foreach ($slabs as $providerId => $rows) {
            $providerId = (int) $providerId;
            $provider = $active[$providerId];
            $serviceId = (int) ($provider->service_id ?? 0);

            $serviceOff[$serviceId] ??= SystemSettingService::serviceDisabledMessage($provider) !== null
                || \helpers::isUserServiceLocked($userId, $serviceId);
            if ($serviceOff[$serviceId] || \helpers::isProviderDownForUser($providerId, $userId)) {
                continue;
            }

            $blocked = self::blockedAmounts($providerId);
            $seen = [];
            $items = [];
            foreach ($rows as $row) {
                $amount = round((float) $row->min_amount, 2);
                $key = number_format($amount, 2, '.', '');
                // Same precedence as getCommission(): the newest slab for this amount wins.
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;

                [$type, $value] = \helpers::commissionFieldsForRole($row, $roleId);
                $value = round((float) $value, 4);
                if (! isset(self::TYPES[$type]) || $value <= 0) {
                    continue;
                }
                if (\helpers::operatorAmountLimitMessage($provider, $amount) !== null
                    || in_array($amount, $blocked, true)
                    || \helpers::blockedDenominationMessage($userId, $providerId, $amount) !== null) {
                    continue;
                }

                $items[] = [
                    'amount' => self::number($amount),
                    'commission_type' => self::TYPES[$type],
                    'commission_value' => $value,
                    'label' => 'Special',
                ];
            }

            if ($items !== []) {
                $out[$providerId] = $items;
            }
        }

        return $out;
    }

    /** @return array<int, float> */
    private static function blockedAmounts(int $providerId): array
    {
        if (! Schema::hasTable('amount_blocks')) {
            return [];
        }
        $row = DB::table('amount_blocks')->where('provider_id', $providerId)->where('status', 1)->first();
        if (! $row) {
            return [];
        }

        $amounts = [];
        foreach (explode(',', (string) ($row->amount ?? '')) as $amount) {
            if (is_numeric(trim($amount))) {
                $amounts[] = round((float) $amount, 2);
            }
        }

        return $amounts;
    }

    private static function number(float $value)
    {
        return floor($value) == $value ? (int) $value : $value;
    }
}
