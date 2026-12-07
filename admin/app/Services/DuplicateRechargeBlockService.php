<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DuplicateRechargeBlockService
{
    public static function ensureTable(): void
    {
        try {
            if (Schema::hasTable('duplicate_recharge_blocks')) {
                return;
            }
            Schema::create('duplicate_recharge_blocks', function ($table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->default(0)->index();
                $table->string('user_name', 120)->nullable();
                $table->string('mobile_number', 32)->index();
                $table->decimal('amount', 12, 2)->default(0);
                $table->unsignedBigInteger('provider_id')->nullable()->index();
                $table->unsignedBigInteger('previous_report_id')->nullable()->index();
                $table->string('previous_order_id', 64)->nullable()->index();
                $table->string('previous_status', 40)->nullable();
                $table->string('block_reason', 80)->index();
                $table->unsignedInteger('interval_minutes')->default(0);
                $table->unsignedInteger('remaining_seconds')->default(0);
                $table->string('channel', 20)->nullable();
                $table->timestamp('created_at')->nullable()->index();
            });
        } catch (\Throwable $e) {
        }
    }

    public static function intervalMinutes(): int
    {
        $minutes = max(0, (int) SystemSettingService::get('interval_recharge_minute', 30));
        if ($minutes > 30) {
            return 30;
        }

        return $minutes;
    }

    public static function formatWait(int $seconds): string
    {
        if ($seconds <= 0) {
            return '0s';
        }
        $m = intdiv($seconds, 60);
        $s = $seconds % 60;

        return $m > 0 ? ($m.'m '.$s.'s') : ($s.'s');
    }

    public static function maskMobile(string $mobile): string
    {
        $digits = preg_replace('/\D+/', '', $mobile) ?: '';
        if (strlen($digits) < 6) {
            return $mobile !== '' ? '****' : '';
        }

        return substr($digits, 0, 2).str_repeat('*', max(0, strlen($digits) - 4)).substr($digits, -2);
    }

    public static function countBlocked(?Carbon $since = null): int
    {
        try {
            self::ensureTable();
            if (! Schema::hasTable('duplicate_recharge_blocks')) {
                return 0;
            }
            $q = DB::table('duplicate_recharge_blocks');
            if ($since) {
                $q->where('created_at', '>=', $since);
            }

            return (int) $q->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public static function latest(int $limit = 8): array
    {
        try {
            self::ensureTable();
            if (! Schema::hasTable('duplicate_recharge_blocks')) {
                return [];
            }

            return DB::table('duplicate_recharge_blocks')
                ->orderByDesc('id')
                ->limit(max(1, min($limit, 20)))
                ->get()
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * @return array<string,mixed>
     */
    public static function detailForReport(?object $report): array
    {
        $minutes = self::intervalMinutes();
        $base = [
            'duplicate_check_status' => $minutes <= 0 ? 'DISABLED' : 'CLEAR',
            'previous_transaction_id' => '-',
            'previous_recharge_at' => '-',
            'mobile_number' => $report->number ?? '-',
            'recharge_amount' => isset($report->total_amount) ? number_format((float) $report->total_amount, 2, '.', '') : '-',
            'configured_interval' => $minutes.' min',
            'remaining_block_time' => '0s',
        ];
        if (! $report) {
            return $base;
        }

        $status = strtolower(trim((string) ($report->status ?? '')));
        $isFailure = in_array($status, ['failed', 'failure', 'fail', 'refund', 'refunded', 'refund reverse', 'cancelled', 'canceled', 'reversed'], true);
        $isSuccess = in_array($status, ['success', 'successful'], true);
        $isPending = in_array($status, ['pending', 'under process', 'under proces', 'processing'], true);

        if ($isFailure || $minutes <= 0) {
            $base['duplicate_check_status'] = $minutes <= 0 ? 'DISABLED' : 'CLEAR';
            $base['remaining_block_time'] = '0s';
        } elseif ($isPending) {
            $base['duplicate_check_status'] = 'PENDING_UNRESOLVED';
            $base['remaining_block_time'] = 'until resolved';
        } elseif ($isSuccess) {
            $elapsed = max(0, Carbon::parse($report->created_at)->diffInSeconds(Carbon::now()));
            $remaining = max(0, ($minutes * 60) - $elapsed);
            $newerFailure = DB::table('reports')
                ->where('user_id', (int) $report->user_id)
                ->where('number', (string) ($report->number ?? ''))
                ->where('provider_id', (int) ($report->provider_id ?? 0))
                ->whereBetween('total_amount', [
                    round((float) ($report->total_amount ?? 0), 2) - 0.01,
                    round((float) ($report->total_amount ?? 0), 2) + 0.01,
                ])
                ->where('id', '>', (int) $report->id)
                ->whereRaw("LOWER(status) IN ('failed','failure','fail','refund','refunded','cancelled','canceled','reversed')")
                ->exists();
            if ($newerFailure || $remaining <= 0) {
                $base['duplicate_check_status'] = 'CLEAR';
                $base['remaining_block_time'] = '0s';
            } else {
                $base['duplicate_check_status'] = 'WITHIN_INTERVAL';
                $base['remaining_block_time'] = self::formatWait($remaining);
            }
        }

        try {
            self::ensureTable();
            if (Schema::hasTable('duplicate_recharge_blocks')) {
                $asPrev = DB::table('duplicate_recharge_blocks')
                    ->where('previous_report_id', (int) $report->id)
                    ->count();
                if ($asPrev > 0 && $base['duplicate_check_status'] === 'CLEAR') {
                    $base['duplicate_check_status'] = 'BLOCKED_OTHERS ('.$asPrev.')';
                }
            }
        } catch (\Throwable $e) {
        }

        return $base;
    }
}
