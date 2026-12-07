<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Contracts\Cache\Lock as CacheLockContract;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Backend source of truth for Interval Recharge (Minute) duplicate prevention.
 *
 * Rules:
 * - FAILURE / FAILED / CANCELLED / REVERSED / Refund*: allow an immediate retry. No prevention countdown.
 * - A newer failure also clears an older SUCCESS that is still inside the window.
 * - SUCCESS only: block inside interval_recharge_minute and return the remaining prevention time.
 * - PENDING / PROCESSING / Under Process*: block until verified status resolution, with no countdown.
 * - interval_recharge_minute < 1 disables the whole guard (legacy).
 *
 * Submit paths must use acquireSubmitLock / releaseSubmitLock (AUTO: Cache when safe, else MySQL GET_LOCK, else fail-closed).
 */
class DuplicateRechargeGuard
{
    public const PENDING_STATUSES = [
        'Pending', 'Under Process', 'Under Proces', 'Processing',
    ];

    public const SUCCESS_STATUSES = [
        'Success', 'Successful',
    ];

    /** @deprecated Prefer PENDING_STATUSES + SUCCESS_STATUSES; kept for admin detailMeta compat. */
    public const BLOCKED_STATUSES = [
        'Success', 'Successful', 'Pending', 'Under Process', 'Under Proces', 'Processing',
    ];

    public const ALLOWED_RETRY_STATUSES = [
        'Failed', 'Failure', 'Fail', 'Refund', 'Refunded', 'Refund Reverse',
        'Cancelled', 'Canceled', 'Reversed',
    ];

    /** Pending lookback ceiling (performance); never auto-FAIL after this — ops must resolve via status check. */
    public const PENDING_LOOKBACK_DAYS = 30;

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
     * Payload for home / login responses.
     *
     * @return array{interval_recharge_minute:int,interval_recharge_enabled:int}
     */
    public static function appIntervalPayload(): array
    {
        $minutes = self::intervalMinutes();

        return [
            'interval_recharge_minute' => $minutes,
            'interval_recharge_enabled' => $minutes > 0 ? 1 : 0,
        ];
    }

    /**
     * @return array<string,mixed>|null Block payload when request must stop.
     */
    public static function checkAndLog(int $userId, $number, $amount, $providerId, string $channel = 'WEB', bool $refreshPending = true): ?array
    {
        try {
            $result = self::evaluate($userId, $number, $amount, $providerId, $refreshPending);
        } catch (\Throwable $e) {
            // Fail-closed: do not allow submit when evaluation itself breaks.
            return [
                'blocked' => true,
                'reason' => 'evaluate_error',
                'message' => 'Could not verify previous recharge status. Please wait a moment and try again.',
                'previous' => null,
                'previous_report_id' => null,
                'previous_order_id' => '',
                'previous_status' => '',
                'previous_at' => '',
                'mobile_number' => trim((string) $number),
                'amount' => round((float) $amount, 2),
                'interval_minutes' => self::intervalMinutes(),
                'remaining_seconds' => 0,
                'duplicate_check_status' => 'ERROR',
            ];
        }
        if ($result === null) {
            return null;
        }
        self::logBlock($userId, $number, $amount, $providerId, $result, $channel);

        return $result;
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function evaluate(int $userId, $number, $amount, $providerId, bool $refreshPending = true): ?array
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

        $base = function ($q) use ($userId, $number, $providerId, $amount) {
            return $q->where('user_id', $userId)
                ->where('number', $number)
                ->where('provider_id', $providerId)
                ->whereBetween('total_amount', [$amount - 0.01, $amount + 0.01]);
        };

        // --- PENDING until verified resolution (refresh before final block) ---
        $prevPending = self::whereStatusIn(
            $base(DB::table('reports'))
                ->where('created_at', '>=', Carbon::now()->subDays(self::PENDING_LOOKBACK_DAYS)),
            self::PENDING_STATUSES
        )->orderByDesc('id')->first();

        if ($prevPending && $refreshPending) {
            try {
                if (! empty($prevPending->api_id) && (int) $prevPending->api_id > 0) {
                    PendingRechargeStatusService::checkOne((int) $prevPending->id);
                }
            } catch (\Throwable $e) {
            }
            $fresh = DB::table('reports')->where('id', (int) $prevPending->id)->first();
            if ($fresh) {
                $prevPending = $fresh;
            }
        }

        if ($prevPending && self::statusIn((string) ($prevPending->status ?? ''), self::PENDING_STATUSES)) {
            return [
                'blocked' => true,
                'reason' => 'pending_unresolved',
                'message' => 'Previous recharge still pending confirmation. Check history. Do not retry until Success or Failed.',
                'previous' => $prevPending,
                'previous_report_id' => (int) $prevPending->id,
                'previous_order_id' => (string) ($prevPending->order_id ?? ''),
                'previous_status' => (string) ($prevPending->status ?? ''),
                'previous_at' => (string) ($prevPending->created_at ?? ''),
                'mobile_number' => $number,
                'amount' => $amount,
                'interval_minutes' => $minutes,
                'remaining_seconds' => 0,
                'show_prevention_time' => false,
                'duplicate_check_status' => 'BLOCKED',
            ];
        }

        // Newest FAILURE / refund / cancel wins: allow retry even if an older SUCCESS is still inside the window.
        $latest = $base(DB::table('reports'))
            ->orderByDesc('id')
            ->first();
        if ($latest && self::statusIn((string) ($latest->status ?? ''), self::ALLOWED_RETRY_STATUSES)) {
            return null;
        }

        // --- SUCCESS inside interval (prevention countdown only here) ---
        $since = Carbon::now()->subMinutes($minutes);
        $prevSuccess = self::whereStatusIn(
            $base(DB::table('reports'))->where('created_at', '>=', $since),
            self::SUCCESS_STATUSES
        )->orderByDesc('id')->first();

        // If a just-refreshed pending became Success inside the window, treat as success block.
        if (
            $prevPending
            && self::statusIn((string) ($prevPending->status ?? ''), self::SUCCESS_STATUSES)
            && Carbon::parse($prevPending->created_at)->gte($since)
        ) {
            if (! $prevSuccess || (int) $prevPending->id >= (int) $prevSuccess->id) {
                $prevSuccess = $prevPending;
            }
        }

        if (! $prevSuccess) {
            return null;
        }

        $created = Carbon::parse($prevSuccess->created_at);
        $elapsed = max(0, $created->diffInSeconds(Carbon::now()));
        $window = $minutes * 60;
        $remaining = max(0, $window - $elapsed);
        $wait = self::formatWait($remaining);

        return [
            'blocked' => true,
            'reason' => 'interval_duplicate',
            'message' => 'Same number and same amount was recharged successfully. Prevention time remaining: '.$wait.'.',
            'previous' => $prevSuccess,
            'previous_report_id' => (int) $prevSuccess->id,
            'previous_order_id' => (string) ($prevSuccess->order_id ?? ''),
            'previous_status' => (string) ($prevSuccess->status ?? ''),
            'previous_at' => (string) ($prevSuccess->created_at ?? ''),
            'mobile_number' => $number,
            'amount' => $amount,
            'interval_minutes' => $minutes,
            'remaining_seconds' => $remaining,
            'show_prevention_time' => true,
            'duplicate_check_status' => 'BLOCKED',
        ];
    }

    /**
     * Case-insensitive status filter. FAILURE and SUCCESS must match either spelling.
     */
    private static function whereStatusIn($query, array $statuses)
    {
        $lowers = [];
        foreach ($statuses as $status) {
            $status = strtolower(trim((string) $status));
            if ($status !== '') {
                $lowers[$status] = $status;
            }
        }
        $lowers = array_values($lowers);
        if ($lowers === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function ($q) use ($lowers) {
            foreach ($lowers as $status) {
                $q->orWhereRaw('LOWER(status) = ?', [$status]);
            }
        });
    }

    public static function statusIn(string $status, array $allowed): bool
    {
        $status = strtolower(trim($status));
        if ($status === '') {
            return false;
        }
        foreach ($allowed as $item) {
            if ($status === strtolower((string) $item)) {
                return true;
            }
        }

        return false;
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

        if ($minutes <= 0) {
            return $empty;
        }

        if (self::statusIn((string) ($report->status ?? ''), self::ALLOWED_RETRY_STATUSES)) {
            $empty['duplicate_check_status'] = 'CLEAR';
            $empty['show_prevention_time'] = false;

            return $empty;
        }

        $amount = round((float) ($report->total_amount ?? 0), 2);
        $userId = (int) $report->user_id;
        $number = (string) ($report->number ?? '');
        $providerId = (int) ($report->provider_id ?? 0);
        $reportId = (int) $report->id;

        $prevPending = DB::table('reports')
            ->where('user_id', $userId)
            ->where('number', $number)
            ->where('provider_id', $providerId)
            ->whereBetween('total_amount', [$amount - 0.01, $amount + 0.01])
            ->where('id', '<', $reportId)
            ->whereIn('status', self::PENDING_STATUSES)
            ->where('created_at', '>=', Carbon::now()->subDays(self::PENDING_LOOKBACK_DAYS))
            ->orderByDesc('id')
            ->first();

        if ($prevPending) {
            return [
                'duplicate_check_status' => 'PENDING_UNRESOLVED',
                'previous_transaction_id' => (string) ($prevPending->order_id ?: $prevPending->id),
                'previous_recharge_at' => (string) $prevPending->created_at,
                'mobile_number' => $number,
                'recharge_amount' => $amount,
                'configured_interval' => $minutes,
                'remaining_block_time' => 'until resolved',
                'remaining_seconds' => 0,
            ];
        }

        $prev = DB::table('reports')
            ->where('user_id', $userId)
            ->where('number', $number)
            ->where('provider_id', $providerId)
            ->whereBetween('total_amount', [$amount - 0.01, $amount + 0.01])
            ->where('id', '<', $reportId)
            ->where('created_at', '>=', Carbon::parse($report->created_at)->subMinutes($minutes))
            ->whereIn('status', self::SUCCESS_STATUSES)
            ->orderByDesc('id')
            ->first();

        if (! $prev) {
            $block = null;
            try {
                self::ensureTable();
                if (Schema::hasTable('duplicate_recharge_blocks')) {
                    $block = DB::table('duplicate_recharge_blocks')
                        ->where('previous_report_id', $reportId)
                        ->orderByDesc('id')
                        ->first();
                }
            } catch (\Throwable $e) {
            }

            return [
                'duplicate_check_status' => $block ? 'BLOCKED_OTHERS' : 'CLEAR',
                'previous_transaction_id' => null,
                'previous_recharge_at' => null,
                'mobile_number' => $number,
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
            'mobile_number' => $number,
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

    // -------------------------------------------------------------------------
    // Atomic submit lock (AUTO)
    // -------------------------------------------------------------------------

    public static function lockName(int $userId, $number, $amount, $providerId): string
    {
        $raw = $userId.'|'.trim((string) $number).'|'.number_format(round((float) $amount, 2), 2, '.', '').'|'.(int) $providerId;

        // MySQL GET_LOCK name max 64 chars.
        return 'drc_'.substr(sha1($raw), 0, 40);
    }

    /**
     * Cache lock is safe when the store is shared across workers (redis/database/memcached/dynamodb)
     * or file on a single-node shared filesystem. array/null are never safe.
     */
    public static function cacheLockIsSafe(): bool
    {
        if (filter_var(env('DUP_RC_FORCE_MYSQL_LOCK', false), FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }
        $driver = (string) config('cache.default');
        if (in_array($driver, ['redis', 'memcached', 'dynamodb', 'database'], true)) {
            return true;
        }
        if ($driver === 'file') {
            // Single Hostinger node with shared storage/framework/cache — OK.
            // Multi-node without sticky shared FS must set DUP_RC_FORCE_MYSQL_LOCK=true or DUP_RC_LOCK=mysql.
            return true;
        }

        return false;
    }

    /**
     * Acquire exclusive submit lock. Returns handle or null (fail-closed — refuse recharge).
     *
     * @return array{backend:string,name:string,lock:?CacheLockContract}|null
     */
    public static function acquireSubmitLock(int $userId, $number, $amount, $providerId): ?array
    {
        $name = self::lockName($userId, $number, $amount, $providerId);
        $mode = strtolower(trim((string) env('DUP_RC_LOCK', 'auto')));
        if (! in_array($mode, ['auto', 'cache', 'mysql'], true)) {
            $mode = 'auto';
        }

        $tryCache = ($mode === 'cache') || ($mode === 'auto' && self::cacheLockIsSafe());
        $tryMysql = ($mode === 'mysql') || ($mode === 'auto');

        if ($tryCache) {
            try {
                /** @var CacheLockContract $lock */
                $lock = Cache::lock('dup-rc:'.$name, 15);
                if ($lock->block(3)) {
                    return ['backend' => 'cache', 'name' => $name, 'lock' => $lock];
                }
                // Contended — fail closed (do not silently skip).
                if ($mode === 'cache') {
                    return null;
                }
            } catch (\Throwable $e) {
                if ($mode === 'cache') {
                    return null;
                }
                // auto: fall through to MySQL
            }
        }

        if ($tryMysql) {
            try {
                $row = DB::selectOne('SELECT GET_LOCK(?, 3) AS l', [$name]);
                $got = $row ? (int) ($row->l ?? 0) : 0;
                if ($got === 1) {
                    return ['backend' => 'mysql', 'name' => $name, 'lock' => null];
                }

                return null;
            } catch (\Throwable $e) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param  array{backend:string,name:string,lock:?CacheLockContract}|null  $handle
     */
    public static function releaseSubmitLock(?array $handle): void
    {
        if ($handle === null) {
            return;
        }
        try {
            if (($handle['backend'] ?? '') === 'cache' && ! empty($handle['lock'])) {
                try {
                    $handle['lock']->release();
                } catch (\Throwable $e) {
                }

                return;
            }
            if (($handle['backend'] ?? '') === 'mysql' && ! empty($handle['name'])) {
                try {
                    DB::selectOne('SELECT RELEASE_LOCK(?) AS r', [$handle['name']]);
                } catch (\Throwable $e) {
                }
            }
        } catch (\Throwable $e) {
        }
    }

    /**
     * JSON body when lock cannot be acquired or lock backend is unavailable.
     *
     * @return array<string,mixed>
     */
    public static function lockUnavailablePayload(): array
    {
        return [
            'status' => 'Failed',
            'type' => 'error',
            'message' => 'Could not verify duplicate protection. Please wait a moment and try again.',
            'duplicate_check_status' => 'LOCK_UNAVAILABLE',
            'previous_transaction_id' => null,
            'previous_status' => null,
            'previous_recharge_at' => null,
            'configured_interval' => self::intervalMinutes(),
            'remaining_block_time' => '0s',
            'remaining_seconds' => 0,
        ];
    }

    /**
     * Build standard block JSON for recharge / check API responses.
     *
     * @param  array<string,mixed>  $dup
     * @return array<string,mixed>
     */
    public static function blockResponsePayload(array $dup): array
    {
        $prev = $dup['previous'] ?? null;
        $reason = (string) ($dup['reason'] ?? '');
        $previousStatus = (string) ($dup['previous_status'] ?? (is_object($prev) ? ($prev->status ?? '') : ''));
        $showTime = $reason === 'interval_duplicate' && self::statusIn($previousStatus, self::SUCCESS_STATUSES);
        $remaining = $showTime ? (int) ($dup['remaining_seconds'] ?? 0) : 0;
        $wait = self::formatWait($remaining);
        $msg = (string) ($dup['message'] ?? 'Duplicate recharge blocked.');

        return [
            'status' => 'Failed',
            'type' => 'error',
            'message' => $msg,
            'duplicate_check_status' => (string) ($dup['duplicate_check_status'] ?? 'BLOCKED'),
            'block_reason' => $reason !== '' ? $reason : 'interval_duplicate',
            'previous_transaction_id' => $dup['previous_order_id'] ?? (is_object($prev) ? ($prev->order_id ?? null) : null),
            'previous_status' => $previousStatus !== '' ? $previousStatus : null,
            'previous_recharge_at' => $dup['previous_at'] ?? (is_object($prev) ? ($prev->created_at ?? null) : null),
            'configured_interval' => (int) ($dup['interval_minutes'] ?? self::intervalMinutes()),
            'show_prevention_time' => $showTime,
            'remaining_block_time' => $showTime ? $wait : ($reason === 'pending_unresolved' ? 'until resolved' : '0s'),
            'remaining_seconds' => $remaining,
            'id' => is_object($prev) ? ($prev->id ?? null) : ($dup['previous_report_id'] ?? null),
            'order_id' => is_object($prev) ? ($prev->order_id ?? null) : ($dup['previous_order_id'] ?? null),
        ];
    }
}
