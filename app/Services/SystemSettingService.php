<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SystemSettingService
{
    public static function defaults(): array
    {
        return [
            'fund_interval_minute' => '15',
            'min_fund_transfer' => '500',
            'balance_alert_below' => '500',
            'wrong_login_attempt' => '3',
            'interval_recharge_minute' => '30',
            'recharge_api_timeout' => '30',
            'max_fund_transfer' => '50000',
            'referral_amount' => '0',
            'max_payout_account' => '20',
            'stop_all_transactions' => '0',
            'app_without_login' => '0',
            'user_login_method' => 'USER',
            'admin_login_method' => 'OTP',
            'activation_charge' => '0',
            'activation_charge_status' => '0',
            'add_money_charge_type' => 'fixed',
            'add_money_charge_value' => '0',
            'add_money_charge_status' => '0',
            'min_add_money' => '100',
            'min_signup_amount' => '0',
            'pusher_app_id' => '',
            'pusher_key' => '',
            'pusher_secret' => '',
            'pusher_cluster' => 'ap2',
            'fcm_server_key' => '',
            'bbps_fetch_api_id' => '7',
            'bbps_params_api_id' => '22',
        ];
    }

    public static function ensureTable(): void
    {
        try {
            if (Schema::hasTable('system_settings')) {
                self::resolveStorage();

                return;
            }
        } catch (\Throwable $e) {
        }

        try {
            DB::statement("CREATE TABLE IF NOT EXISTS `system_settings` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `setting_key` VARCHAR(80) NOT NULL,
                `setting_value` TEXT NULL,
                `created_at` TIMESTAMP NULL DEFAULT NULL,
                `updated_at` TIMESTAMP NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `system_settings_setting_key_unique` (`setting_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            self::$storage = ['mode' => 'kv', 'key' => 'setting_key', 'value' => 'setting_value'];
        } catch (\Throwable $e) {
            \Log::warning('system_settings create failed: '.$e->getMessage());
        }
    }

    /** @var array{mode:string,key?:string,value?:string}|null */
    protected static ?array $storage = null;

    /** @var array<string, mixed>|null */
    protected static ?array $memo = null;

    /** @return array{mode:string,key?:string,value?:string} */
    protected static function resolveStorage(): array
    {
        if (self::$storage !== null) {
            return self::$storage;
        }

        foreach ([
            ['setting_key', 'setting_value'],
            ['key', 'value'],
            ['name', 'value'],
            ['setting_name', 'setting_value'],
        ] as [$keyCol, $valueCol]) {
            try {
                if (Schema::hasColumn('system_settings', $keyCol) && Schema::hasColumn('system_settings', $valueCol)) {
                    return self::$storage = ['mode' => 'kv', 'key' => $keyCol, 'value' => $valueCol];
                }
            } catch (\Throwable $e) {
            }
        }

        if (self::hasWideColumns()) {
            return self::$storage = ['mode' => 'wide'];
        }

        self::addKeyValueColumns();

        return self::$storage = ['mode' => 'kv', 'key' => 'setting_key', 'value' => 'setting_value'];
    }

    protected static function hasWideColumns(): bool
    {
        foreach (array_keys(self::defaults()) as $settingKey) {
            try {
                if (Schema::hasColumn('system_settings', $settingKey)) {
                    return true;
                }
            } catch (\Throwable $e) {
            }
        }

        return false;
    }

    protected static function addKeyValueColumns(): void
    {
        try {
            if (! Schema::hasColumn('system_settings', 'setting_key')) {
                DB::statement('ALTER TABLE `system_settings` ADD COLUMN `setting_key` VARCHAR(80) NULL');
            }
            if (! Schema::hasColumn('system_settings', 'setting_value')) {
                DB::statement('ALTER TABLE `system_settings` ADD COLUMN `setting_value` TEXT NULL');
            }
        } catch (\Throwable $e) {
            \Log::warning('system_settings add kv columns failed: '.$e->getMessage());
        }
    }

    public static function all(): array
    {
        if (is_array(self::$memo)) {
            return self::$memo;
        }

        try {
            self::$memo = Cache::remember('system_settings_all', 60, function () {
                self::ensureTable();
                $storage = self::resolveStorage();

                if ($storage['mode'] === 'wide') {
                    $row = DB::table('system_settings')->orderBy('id')->first();
                    if (! $row) {
                        return self::defaults();
                    }

                    $saved = [];
                    foreach (array_keys(self::defaults()) as $key) {
                        if (property_exists($row, $key) && $row->{$key} !== null && $row->{$key} !== '') {
                            $saved[$key] = $row->{$key};
                        }
                    }

                    $merged = array_merge(self::defaults(), $saved);
                    try {
                        if (Schema::hasColumn('system_settings', 'setting_key') && Schema::hasColumn('system_settings', 'setting_value')) {
                            $kv = DB::table('system_settings')
                                ->whereNotNull('setting_key')
                                ->where('setting_key', '!=', '')
                                ->pluck('setting_value', 'setting_key')
                                ->toArray();
                            if (is_array($kv) && $kv !== []) {
                                $merged = array_merge($merged, $kv);
                            }
                        }
                    } catch (\Throwable $e) {
                    }

                    return $merged;
                }

                $rows = DB::table('system_settings')
                    ->whereNotNull($storage['key'])
                    ->where($storage['key'], '!=', '')
                    ->pluck($storage['value'], $storage['key'])
                    ->toArray();
                if (! is_array($rows)) {
                    $rows = [];
                }

                return array_merge(self::defaults(), $rows);
            });
        } catch (\Throwable $e) {
            \Log::warning('system_settings read failed: '.$e->getMessage());
            self::$memo = self::defaults();
        }

        return self::$memo;
    }

    public static function forgetCache(): void
    {
        self::$memo = null;
        try {
            Cache::forget('system_settings_all');
        } catch (\Throwable $e) {
        }
    }

    public static function get(string $key, $default = null)
    {
        $all = self::all();
        if (array_key_exists($key, $all) && $all[$key] !== null && $all[$key] !== '') {
            return $all[$key];
        }

        return $default ?? (self::defaults()[$key] ?? null);
    }

    /**
     * Read one setting directly from DB (bypasses request/cache memo).
     * Used for recharge curl timeout so admin saves apply immediately.
     */
    public static function readKeyDirect(string $key): ?string
    {
        try {
            self::ensureTable();
            $storage = self::resolveStorage();

            if ($storage['mode'] === 'wide') {
                try {
                    $val = DB::table('system_settings')->orderBy('id')->value($key);
                    if ($val !== null && $val !== '') {
                        return (string) $val;
                    }
                } catch (\Throwable $e) {
                }
            }

            $keyCol = $storage['key'] ?? 'setting_key';
            $valueCol = $storage['value'] ?? 'setting_value';
            try {
                if (Schema::hasColumn('system_settings', $keyCol) && Schema::hasColumn('system_settings', $valueCol)) {
                    $val = DB::table('system_settings')->where($keyCol, $key)->value($valueCol);
                    if ($val !== null && $val !== '') {
                        return (string) $val;
                    }
                }
            } catch (\Throwable $e) {
            }

            // Wide table may still have KV columns for newer keys.
            try {
                if (Schema::hasColumn('system_settings', 'setting_key') && Schema::hasColumn('system_settings', 'setting_value')) {
                    $val = DB::table('system_settings')->where('setting_key', $key)->value('setting_value');
                    if ($val !== null && $val !== '') {
                        return (string) $val;
                    }
                }
            } catch (\Throwable $e) {
            }
        } catch (\Throwable $e) {
        }

        return null;
    }

    public static function rechargeApiTimeout(): int
    {
        $connect = max(3, (int) env('RECHARGE_API_CONNECT_TIMEOUT', 5));
        $timeout = (int) env('RECHARGE_API_TIMEOUT', 30);
        try {
            $direct = self::readKeyDirect('recharge_api_timeout');
            $saved = $direct !== null ? (int) $direct : (int) self::get('recharge_api_timeout', 0);
            if ($saved > 0) {
                $timeout = $saved;
            }
        } catch (\Throwable $e) {
        }

        return min(180, max($connect, $timeout, 8));
    }

    public static function isOn(string $key): bool
    {
        try {
            return (string) self::get($key, '0') === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function userLoginRequiresOtp($user): bool
    {
        return strtoupper((string) ($user->login_type ?? '')) === 'OTP';
    }

    public static function adminLoginRequiresOtp(): bool
    {
        return strtoupper((string) self::get('admin_login_method', 'OTP')) !== 'PASSWORD';
    }

    public static function blockedMessage(): ?string
    {
        if (self::isOn('stop_all_transactions')) {
            return 'All transactions are temporarily stopped. Please try later.';
        }

        return null;
    }

    /**
     * Recent Pending (any amount) or Failed "check history" hold on this number.
     * A new order_id still hits the same supplier lock.
     */
    public static function rechargeHoldReport($userId, $number, $providerId): ?object
    {
        $minutes = max(0, (int) self::get('interval_recharge_minute', 30));
        $holdMinutes = max($minutes > 0 ? $minutes : 30, 30);
        $number = trim((string) $number);
        if ($number === '' || (int) $userId <= 0) {
            return null;
        }

        return DB::table('reports')
            ->where('user_id', $userId)
            ->where('number', $number)
            ->where('provider_id', $providerId)
            ->where('created_at', '>=', Carbon::now()->subMinutes($holdMinutes))
            ->where(function ($q) {
                $q->whereIn('status', ['Pending', 'Under Process', 'Under Proces', 'Processing'])
                    ->orWhere(function ($q2) {
                        $q2->whereIn('status', ['Failed', 'Failure', 'Refund', 'Refunded', 'Refund Reverse'])
                            ->where(function ($q3) {
                                $q3->where('remark', 'like', '%could not be verified%')
                                    ->orWhere('remark', 'like', '%check history%')
                                    ->orWhere('remark', 'like', '%Check history before retrying%');
                            });
                    });
            })
            ->orderByDesc('id')
            ->first();
    }

    public static function rechargeRepeatMessage($userId, $number, $amount, $providerId): ?string
    {
        $minutes = max(0, (int) self::get('interval_recharge_minute', 30));
        $amount = (float) $amount;

        if (self::rechargeHoldReport($userId, $number, $providerId)) {
            return 'This number already has a recharge waiting for confirmation. Please check history. Do not retry until it shows Success or Failed.';
        }

        if ($minutes <= 0) {
            return null;
        }

        $exists = DB::table('reports')
            ->where('user_id', $userId)
            ->where('number', $number)
            ->where('created_at', '>=', Carbon::now()->subMinutes($minutes))
            ->where('provider_id', $providerId)
            ->whereBetween('total_amount', [$amount - 0.01, $amount + 0.01])
            ->whereNotIn('status', ['Failed', 'Failure', 'Refund', 'Refunded', 'Refund Reverse'])
            ->exists();

        if ($exists) {
            return 'Same number and same amount was recharged recently. Please wait '.$minutes.' minutes.';
        }

        return null;
    }

    public static function serviceDisabledMessage($provider): ?string
    {
        if (!$provider || empty($provider->service_id)) {
            return null;
        }

        $service = DB::table('services')->where('id', $provider->service_id)->first();
        if (!$service) {
            return null;
        }
        $name = $service->service_name ?? 'This service';
        if ((int) ($service->status ?? 1) !== 1) {
            return $name.' is currently OFF.';
        }
        if ((int) ($service->service_down ?? 0) === 1) {
            return $name.' is currently DOWN. Please try again.';
        }

        return null;
    }

    public static function fundTransferMessage($user, $amount): ?string
    {
        $stopped = self::blockedMessage();
        if ($stopped) {
            return $stopped;
        }

        $amount = (float) $amount;
        $min = (float) self::get('min_fund_transfer', 500);
        $max = (float) self::get('max_fund_transfer', 50000);
        if ($min > 0 && $amount < $min) {
            return 'Minimum fund transfer amount is '.$min;
        }
        if ($max > 0 && $amount > $max) {
            return 'Maximum fund transfer amount is '.$max;
        }

        $minutes = max(0, (int) self::get('fund_interval_minute', 15));
        if ($minutes > 0 && $user && !empty($user->id)) {
            $recent = DB::table('reports')
                ->where('user_id', $user->id)
                ->where('transaction_type', 'Transfer Money')
                ->where('status', 'Success')
                ->where('created_at', '>=', Carbon::now()->subMinutes($minutes))
                ->exists();
            if ($recent) {
                return 'Please wait '.$minutes.' minutes between fund transfers.';
            }
        }

        return null;
    }

    public static function failedLoginMessage($user): ?string
    {
        if (!$user) {
            return null;
        }

        $max = max(1, (int) self::get('wrong_login_attempt', 3));
        $key = 'login_fail_'.$user->id;
        $attempts = (int) Cache::get($key, 0);
        if ($attempts >= $max) {
            return 'Too many wrong login attempts. Try again after 15 minutes.';
        }

        return null;
    }

    public static function recordFailedLogin($user): string
    {
        if (!$user) {
            return 'password do not match';
        }

        $max = max(1, (int) self::get('wrong_login_attempt', 3));
        $key = 'login_fail_'.$user->id;
        $attempts = (int) Cache::get($key, 0) + 1;
        Cache::put($key, $attempts, now()->addMinutes(15));
        $left = max(0, $max - $attempts);
        if ($left <= 0) {
            return 'Too many wrong login attempts. Try again after 15 minutes.';
        }

        return 'password do not match. '.$left.' attempt(s) left.';
    }

    public static function clearFailedLogin($user): void
    {
        if ($user && !empty($user->id)) {
            Cache::forget('login_fail_'.$user->id);
        }
    }

    public static function payoutLimitMessage(int $userId): ?string
    {
        $max = max(0, (int) self::get('max_payout_account', 20));
        if ($max <= 0) {
            return null;
        }

        $count = DB::table('banks')
            ->where('user_id', $userId)
            ->where('deleted_at', '!=', 1)
            ->count();
        if ($count >= $max) {
            return 'Maximum payout accounts allowed is '.$max;
        }

        return null;
    }

    public static function creditReferral(int $parentId, int $newUserId): void
    {
        $amount = (float) self::get('referral_amount', 0);
        if ($amount <= 0 || $parentId <= 0 || $newUserId <= 0) {
            return;
        }

        $parent = DB::table('users')->where('id', $parentId)->first();
        $child = DB::table('users')->where('id', $newUserId)->first();
        if (!$parent || !$child) {
            return;
        }

        $orderId = 'REF'.date('YmdHis').rand(1000, 9999);
        $opening = (float) $parent->wallet_balance;
        DB::table('users')->where('id', $parentId)->update([
            'wallet_balance' => $opening + $amount,
        ]);

        $row = [
            'user_id' => $parentId,
            'credit_user_id' => $newUserId,
            'debit_user_id' => 0,
            'amount' => $amount,
            'total_amount' => $amount,
            'fund_type' => 'Credit',
            'transaction_type' => 'Referral Bonus',
            'remark' => 'Referral bonus for '.$child->mobile_number,
            'order_id' => $orderId,
            'status' => 'Success',
            'opening_balance' => $opening,
            'closing_balance' => $opening + $amount,
            'transaction_date' => Carbon::now().':'.rand(111, 999),
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ];

        if (class_exists('\helpers') && method_exists('\helpers', 'filterReportColumns')) {
            $row = \helpers::filterReportColumns($row);
        }

        DB::table('reports')->insert($row);
    }
}
