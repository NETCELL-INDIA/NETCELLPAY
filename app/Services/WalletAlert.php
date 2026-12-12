<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class WalletAlert
{
    public static function ensure(): void
    {
        static $ready = false;
        if ($ready) {
            return;
        }
        try {
            if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'wallet_alert_below')) {
                DB::statement('ALTER TABLE `users` ADD COLUMN `wallet_alert_below` DECIMAL(14,2) NULL');
            }
            if (! Schema::hasTable('wallet_notices')) {
                Schema::create('wallet_notices', function ($table) {
                    $table->id();
                    $table->unsignedBigInteger('user_id');
                    $table->date('notice_date');
                    $table->string('kind', 30);
                    $table->string('message', 255);
                    $table->timestamp('created_at')->nullable();
                    $table->unique(['user_id', 'notice_date', 'kind']);
                });
            }
            $ready = true;
        } catch (\Throwable $e) {
        }
    }

    public static function company(): float
    {
        $amount = (float) SystemSettingService::get('balance_alert_below', 500);

        return $amount > 0 ? round($amount, 2) : 0.0;
    }

    public static function personal(object $user): float
    {
        if (! isset($user->wallet_alert_below) || ! is_numeric($user->wallet_alert_below)) {
            return 0.0;
        }
        $amount = round((float) $user->wallet_alert_below, 2);

        return $amount > 0 ? $amount : 0.0;
    }

    public static function effective(object $user): float
    {
        self::ensure();

        return max(self::company(), self::personal($user));
    }

    public static function recordPortalNotice(object $user, ?float $balance = null): void
    {
        try {
            self::ensure();
            $threshold = self::effective($user);
            if ($threshold <= 0 || (int) ($user->id ?? 0) <= 0) {
                return;
            }
            $balance = $balance === null ? (float) ($user->wallet_balance ?? 0) : $balance;
            if ($balance >= $threshold || ! Schema::hasTable('wallet_notices')) {
                return;
            }
            DB::table('wallet_notices')->insertOrIgnore([
                'user_id' => (int) $user->id,
                'notice_date' => Carbon::today()->toDateString(),
                'kind' => 'low_balance',
                'message' => 'Wallet balance is Rs '.number_format($balance, 2, '.', '').', below Rs '.number_format($threshold, 2, '.', '').'. Please add money.',
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
        }
    }
}
