<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Backend source of truth for Interval Recharge (Minute) duplicate prevention.
 * Setting interval_recharge_minute = 0 disables the interval restriction.
 */
class DuplicateRechargeGuard
{
    public const BLOCKED_STATUSES = [
        'Success', 'Successful', 'Pending', 'Under Process', 'Under Proces', 'Processing',
    ];

    public const ALLOWED_RETRY_STATUSES = [
        'Failed', 'Failure', 'Fail', 'Refund', 'Refunded', 'Refund Reverse',
        'Cancelled', 'Canceled', 'Reversed',
    ];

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
        // Admin UI allows 1–30 only. Cap oversized legacy values safely without rewriting DB.
        // Values < 1 (legacy 0) still mean "disabled" until an admin saves 1–30.
        $minutes = max(0, (int) SystemSettingService::get('interval_recharge_minute', 30));
        if ($minutes > 30) {
            return 30;
        }

        return $minutes;
    }

    /**
     * @return array<string,mixed>|null Block payload when request must stop.
     */
    public static function checkAndLog(int $userId, $number, $amount, $providerId, string $channel = 'WEB'): ?array
    {
        $result = self::evaluate($userId, $number, $amount, $providerId);
        if ($result === null) {
            return null;
        }
        self::logBlock($userId, $number, $amount, $providerId, $result, $channel);

        return $result;
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function evaluate(int $userId, $number, $amount, $providerId): ?array
    {
        $minutes = self::intervalMinutes();
        $number = trim((string) $number);
        $amount = round((float) $amount, 2);
        $providerId = (int) $providerId;
        if ($userId <= 0 || $number === '' || $providerId <= 0) {
            return null;
        }

        // 0 = restriction disabled (per System Setting).
        if ($minutes <= 0) {
            return null;
        }

        $since = Carbon::now()->subMinutes($minutes);
        $prev = DB::table('reports')
            ->where('user_id', $userId)
            ->where('number', $number)
            ->where('provider_id', $providerId)
            ->whereBetween('total_amount', [$amount - 0.01, $amount + 0.01])
            ->where('created_at', '>=', $since)
            ->whereIn('status', self::BLOCKED_STATUSES)
            ->orderByDesc('id')
            ->first();

        if (! $prev) {
            return null;
        }

        $created = Carbon::parse($prev->created_at);
        $elapsed = max(0, $created->diffInSeconds(Carbon::now()));
        $window = $minutes * 60;
        $remaining = max(0, $window - $elapsed);

        return [
            'blocked' => true,
            'reason' => 'interval_duplicate',
            'message' => 'Same number and same amount was recharged recently. Please wait '.$minutes.' minutes. Check history before retrying.',
            'previous' => $prev,
            'previous_report_id' => (int) $prev->id,
            'previous_order_id' => (string) ($prev->order_id ?? ''),
            'previous_status' => (string) ($prev->status ?? ''),
            'previous_at' => (string) ($prev->created_at ?? ''),
            'mobile_number' => $number,
            'amount' => $amount,
            'interval_minutes' => $minutes,
            'remaining_seconds' => $remaining,
            'duplicate_check_status' => 'BLOCKED',
        ];
    }

    /**
     * Meta for admin transaction detail (never blocks).
     *
     * @return array<string,mixed>
     */
    public static function detailMeta(?object $report): array
    {
        $minutes = self::intervalMinutes();
        $empty = [
            'duplicate_check_status' => $minutes <= 0 ? 'DISABLED' : 'CLEAR',
            'previous_transaction_id' => null,
            'previous_recharge_at' => null,
            'mobile_number' => $report->number ?? null,
            'recharge_amount' => isset($report->total_amount) ? (float) $report->total_amount : null,
            'configured_interval' => $minutes,
            'remaining_block_time' => '0s',
            'remaining_seconds' => 0,
        ];
        if (! $report || (int) ($report->user_id ?? 0) <= 0) {
            return $empty;
        }

        // detailMeta for an EXISTING txn: find earlier sibling, not itself.
        if ($minutes <= 0) {
            return $empty;
        }
        $amount = round((float) ($report->total_amount ?? 0), 2);
        $prev = DB::table('reports')
            ->where('user_id', (int) $report->user_id)
            ->where('number', (string) ($report->number ?? ''))
            ->where('provider_id', (int) ($report->provider_id ?? 0))
            ->whereBetween('total_amount', [$amount - 0.01, $amount + 0.01])
            ->where('id', '<', (int) $report->id)
            ->where('created_at', '>=', Carbon::parse($report->created_at)->subMinutes($minutes))
            ->whereIn('status', self::BLOCKED_STATUSES)
            ->orderByDesc('id')
            ->first();

        if (! $prev) {
            // Also show if this txn itself caused later blocks.
            $block = null;
            try {
                self::ensureTable();
                if (Schema::hasTable('duplicate_recharge_blocks')) {
                    $block = DB::table('duplicate_recharge_blocks')
                        ->where('previous_report_id', (int) $report->id)
                        ->orderByDesc('id')
                        ->first();
                }
            } catch (\Throwable $e) {
            }

            return [
                'duplicate_check_status' => $block ? 'BLOCKED_OTHERS' : 'CLEAR',
                'previous_transaction_id' => null,
                'previous_recharge_at' => null,
                'mobile_number' => (string) ($report->number ?? ''),
                'recharge_amount' => $amount,
                'configured_interval' => $minutes,
                'remaining_block_time' => '0s',
                'remaining_seconds' => 0,
                'blocks_after' => $block ? (int) ($block->id ?? 0) : 0,
            ];
        }

        $created = Carbon::parse($prev->created_at);
        $elapsed = max(0, $created->diffInSeconds(Carbon::now()));
        $remaining = max(0, ($minutes * 60) - $elapsed);

        return [
            'duplicate_check_status' => $remaining > 0 ? 'WITHIN_INTERVAL' : 'CLEAR',
            'previous_transaction_id' => (string) ($prev->order_id ?: $prev->id),
            'previous_recharge_at' => (string) $prev->created_at,
            'mobile_number' => (string) ($report->number ?? ''),
            'recharge_amount' => $amount,
            'configured_interval' => $minutes,
            'remaining_block_time' => self::formatWait($remaining),
            'remaining_seconds' => $remaining,
        ];
    }

    public static function formatWait(int $seconds): string
    {
        if ($seconds <= 0) {
            return '0s';
        }
        $m = intdiv($seconds, 60);
        $s = $seconds % 60;
        if ($m <= 0) {
            return $s.'s';
        }

        return $m.'m '.$s.'s';
    }

    /**
     * @param  array<string,mixed>  $result
     */
    public static function logBlock(int $userId, $number, $amount, $providerId, array $result, string $channel = 'WEB'): void
    {
        try {
            self::ensureTable();
            if (! Schema::hasTable('duplicate_recharge_blocks')) {
                return;
            }
            $name = '';
            $user = DB::table('users')->where('id', $userId)->first(['first_name', 'last_name', 'outlet_name']);
            if ($user) {
                $name = trim((string) (($user->outlet_name ?: '') !== ''
                    ? $user->outlet_name
                    : trim(($user->first_name ?? '').' '.($user->last_name ?? ''))));
            }
            DB::table('duplicate_recharge_blocks')->insert([
                'user_id' => $userId,
                'user_name' => mb_substr($name !== '' ? $name : 'User #'.$userId, 0, 120),
                'mobile_number' => mb_substr(trim((string) $number), 0, 32),
                'amount' => round((float) $amount, 2),
                'provider_id' => (int) $providerId ?: null,
                'previous_report_id' => (int) ($result['previous_report_id'] ?? 0) ?: null,
                'previous_order_id' => mb_substr((string) ($result['previous_order_id'] ?? ''), 0, 64) ?: null,
                'previous_status' => mb_substr((string) ($result['previous_status'] ?? ''), 0, 40) ?: null,
                'block_reason' => mb_substr((string) ($result['reason'] ?? 'interval_duplicate'), 0, 80),
                'interval_minutes' => (int) ($result['interval_minutes'] ?? self::intervalMinutes()),
                'remaining_seconds' => (int) ($result['remaining_seconds'] ?? 0),
                'channel' => mb_substr($channel, 0, 20),
                'created_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
        }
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

    public static function latestBlocked(int $limit = 5): array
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
                ->map(function ($row) {
                    return [
                        'id' => (int) $row->id,
                        'created_at' => (string) $row->created_at,
                        'user_id' => (int) $row->user_id,
                        'user_name' => (string) ($row->user_name ?? ''),
                        'mobile_number' => self::maskMobile((string) ($row->mobile_number ?? '')),
                        'amount' => (float) $row->amount,
                        'previous_order_id' => (string) ($row->previous_order_id ?? ''),
                        'previous_status' => (string) ($row->previous_status ?? ''),
                        'block_reason' => (string) ($row->block_reason ?? ''),
                        'remaining_seconds' => (int) ($row->remaining_seconds ?? 0),
                    ];
                })
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function maskMobile(string $mobile): string
    {
        $digits = preg_replace('/\D+/', '', $mobile) ?: '';
        if (strlen($digits) < 6) {
            return $mobile !== '' ? '****' : '';
        }

        return substr($digits, 0, 2).str_repeat('*', max(0, strlen($digits) - 4)).substr($digits, -2);
    }
}
