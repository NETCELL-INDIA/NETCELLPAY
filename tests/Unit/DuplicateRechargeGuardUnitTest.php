<?php

namespace Tests\Unit;

use App\Services\DuplicateRechargeGuard;
use Tests\TestCase;

class DuplicateRechargeGuardUnitTest extends TestCase
{
    public function test_array_cache_is_not_safe_for_locks(): void
    {
        config(['cache.default' => 'array']);
        putenv('DUP_RC_FORCE_MYSQL_LOCK=false');
        $_ENV['DUP_RC_FORCE_MYSQL_LOCK'] = 'false';
        $this->assertFalse(DuplicateRechargeGuard::cacheLockIsSafe());
    }

    public function test_redis_cache_is_safe_for_locks(): void
    {
        config(['cache.default' => 'redis']);
        putenv('DUP_RC_FORCE_MYSQL_LOCK=false');
        $_ENV['DUP_RC_FORCE_MYSQL_LOCK'] = 'false';
        $this->assertTrue(DuplicateRechargeGuard::cacheLockIsSafe());
    }

    public function test_force_mysql_disables_cache_lock(): void
    {
        config(['cache.default' => 'redis']);
        putenv('DUP_RC_FORCE_MYSQL_LOCK=true');
        $_ENV['DUP_RC_FORCE_MYSQL_LOCK'] = 'true';
        $_SERVER['DUP_RC_FORCE_MYSQL_LOCK'] = 'true';
        $this->assertFalse(DuplicateRechargeGuard::cacheLockIsSafe());
        putenv('DUP_RC_FORCE_MYSQL_LOCK');
        unset($_ENV['DUP_RC_FORCE_MYSQL_LOCK'], $_SERVER['DUP_RC_FORCE_MYSQL_LOCK']);
    }

    public function test_lock_name_is_stable_and_short(): void
    {
        $a = DuplicateRechargeGuard::lockName(12, '9876543210', 100.5, 3);
        $b = DuplicateRechargeGuard::lockName(12, '9876543210', 100.5, 3);
        $c = DuplicateRechargeGuard::lockName(12, '9876543210', 100.50, 3);
        $this->assertSame($a, $b);
        $this->assertSame($a, $c);
        $this->assertLessThanOrEqual(64, strlen($a));
        $this->assertStringStartsWith('drc_', $a);
    }

    public function test_block_response_payload_for_pending(): void
    {
        $payload = DuplicateRechargeGuard::blockResponsePayload([
            'reason' => 'pending_unresolved',
            'message' => 'Previous recharge still pending confirmation.',
            'previous_order_id' => 'RC123',
            'previous_status' => 'Pending',
            'previous_at' => '2026-01-01 00:00:00',
            'previous_report_id' => 99,
            'interval_minutes' => 5,
            'remaining_seconds' => 0,
            'duplicate_check_status' => 'BLOCKED',
        ]);
        $this->assertSame('error', $payload['type']);
        $this->assertSame('pending_unresolved', $payload['block_reason']);
        $this->assertSame('until resolved', $payload['remaining_block_time']);
        $this->assertFalse($payload['show_prevention_time']);
        $this->assertSame(0, $payload['remaining_seconds']);
        $this->assertSame('RC123', $payload['previous_transaction_id']);
    }

    public function test_prevention_time_is_shown_only_for_success(): void
    {
        $payload = DuplicateRechargeGuard::blockResponsePayload([
            'reason' => 'interval_duplicate',
            'message' => 'Prevention time remaining: 4m 10s.',
            'previous_order_id' => 'RC999',
            'previous_status' => 'Success',
            'interval_minutes' => 5,
            'remaining_seconds' => 250,
        ]);
        $this->assertTrue($payload['show_prevention_time']);
        $this->assertSame(250, $payload['remaining_seconds']);
        $this->assertSame('4m 10s', $payload['remaining_block_time']);

        $failure = DuplicateRechargeGuard::blockResponsePayload([
            'reason' => 'interval_duplicate',
            'previous_status' => 'Failure',
            'remaining_seconds' => 250,
        ]);
        $this->assertFalse($failure['show_prevention_time']);
        $this->assertSame(0, $failure['remaining_seconds']);
        $this->assertSame('0s', $failure['remaining_block_time']);
    }

    public function test_lock_unavailable_payload_is_fail_closed(): void
    {
        $payload = DuplicateRechargeGuard::lockUnavailablePayload();
        $this->assertSame('error', $payload['type']);
        $this->assertSame('LOCK_UNAVAILABLE', $payload['duplicate_check_status']);
    }
}
