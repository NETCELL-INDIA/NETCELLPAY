<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WalletConcurrencyTest extends TestCase
{
    /** @var array<int, int> */
    private array $userIds = [];

    /** @var array<int, int> */
    private array $reportIds = [];

    /** @var array<int, int> */
    private array $schemeIds = [];

    /** @var array<int, string> */
    private array $orderIds = [];

    private int $providerId = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $host = (string) config('database.connections.mysql.host');
        $name = (string) config('database.connections.mysql.database');
        if ($host !== '127.0.0.1' || $name !== 'netcell_recharge') {
            $this->fail('Refusing wallet concurrency tests against '.$host.'/'.$name);
        }
        try {
            DB::connection()->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Local MySQL unavailable: '.$e->getMessage());
        }
        foreach (['users', 'reports'] as $table) {
            $engine = DB::selectOne(
                'SELECT ENGINE AS engine_name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$table]
            );
            if (! $engine || strcasecmp((string) $engine->engine_name, 'InnoDB') !== 0) {
                $this->markTestSkipped($table.' is not InnoDB; row locks cannot be verified');
            }
        }
        $provider = DB::table('providers')->orderBy('id')->value('id');
        if ($provider) {
            $this->providerId = (int) $provider;
        }
        $this->dropRollbackTrigger();
    }

    protected function tearDown(): void
    {
        $this->dropRollbackTrigger();
        try {
            DB::statement('SET @netcell_wallet_test_fail = 0');
        } catch (\Throwable $e) {
        }
        if ($this->orderIds !== []) {
            try {
                DB::table('reports')->whereIn('order_id', $this->orderIds)->delete();
            } catch (\Throwable $e) {
            }
        }
        if ($this->reportIds !== []) {
            try {
                DB::table('reports')->whereIn('id', $this->reportIds)->delete();
            } catch (\Throwable $e) {
            }
        }
        if ($this->userIds !== []) {
            try {
                DB::table('users')->whereIn('id', $this->userIds)->delete();
            } catch (\Throwable $e) {
            }
        }
        if ($this->schemeIds !== []) {
            try {
                DB::table('scheme_commissions')->whereIn('scheme_id', $this->schemeIds)->delete();
            } catch (\Throwable $e) {
            }
            try {
                DB::table('schemes')->whereIn('id', $this->schemeIds)->delete();
            } catch (\Throwable $e) {
            }
        }
        parent::tearDown();
    }

    public function test_refund_credits_once_and_records_matching_balances(): void
    {
        $userId = $this->user(6, 1, 80);
        $reportId = $this->recharge($userId, 15, 'WL-REFUND-OK');

        $inserted = \helpers::refund_row($reportId);
        $again = \helpers::refund_row($reportId);

        $this->assertGreaterThan(0, $inserted);
        $this->assertSame(0, $again);
        $this->assertSame(95.0, $this->balance($userId));
        $this->assertSame(1, $this->typeCount('WL-REFUND-OK', 'Refund'));
        $row = DB::table('reports')->where('id', $inserted)->first();
        $this->assertSame('Credit', (string) $row->fund_type);
        $this->assertSame('Success', (string) $row->status);
        $this->assertEqualsWithDelta(80.0, (float) $row->opening_balance, 0.001);
        $this->assertEqualsWithDelta(95.0, (float) $row->closing_balance, 0.001);
        $this->assertEqualsWithDelta((float) $row->opening_balance + 15, (float) $row->closing_balance, 0.001);
    }

    public function test_refund_ledger_without_wallet_movement_does_not_block_the_real_credit(): void
    {
        $userId = $this->user(6, 1, 80);
        $reportId = $this->recharge($userId, 15, 'WL-REFUND-PHANTOM');
        $phantomId = (int) DB::table('reports')->insertGetId(\helpers::filterReportColumns([
            'user_id' => $userId,
            'parent__Id' => $reportId,
            'order_id' => 'WL-REFUND-PHANTOM',
            'number' => '9999999999',
            'amount' => 15,
            'total_amount' => 15,
            'fund_type' => 'Credit',
            'transaction_type' => 'Refund',
            'status' => 'Success',
            'opening_balance' => 65,
            'closing_balance' => 65,
            'remark' => 'Refund For Rs. 15 Number 9999999999',
            'path' => 'WEB',
            'created_at' => now(),
            'updated_at' => now(),
        ]));
        $this->reportIds[] = $phantomId;

        $inserted = \helpers::refund_row($reportId);

        $this->assertGreaterThan(0, $inserted);
        $this->assertSame(95.0, $this->balance($userId));
        $this->assertSame(0, \helpers::refund_row($reportId));
        $this->assertSame(95.0, $this->balance($userId));
    }

    public function test_refund_reversal_is_single_and_allows_a_new_refund_cycle(): void
    {
        $userId = $this->user(6, 1, 80);
        $reportId = $this->recharge($userId, 15, 'WL-REFUND-REV');
        $this->assertGreaterThan(0, \helpers::refund_row($reportId));

        $this->assertTrue(\helpers::reverseRefund($reportId));
        $this->assertFalse(\helpers::reverseRefund($reportId));
        $this->assertSame(80.0, $this->balance($userId));
        $this->assertSame(1, $this->typeCount('WL-REFUND-REV', 'Refund Reverse'));

        $this->assertGreaterThan(0, \helpers::refund_row($reportId));
        $this->assertSame(0, \helpers::refund_row($reportId));
        $this->assertSame(95.0, $this->balance($userId));
        $this->assertSame(2, $this->typeCount('WL-REFUND-REV', 'Refund'));
    }

    public function test_refund_inside_outer_transaction_rolls_back_with_the_caller(): void
    {
        $userId = $this->user(6, 1, 40);
        $reportId = $this->recharge($userId, 10, 'WL-REFUND-OUTER');

        DB::beginTransaction();
        $inserted = \helpers::refund_row($reportId);
        $this->assertGreaterThan(0, $inserted);
        $this->assertSame(50.0, $this->balance($userId));
        DB::rollBack();

        $this->assertSame(40.0, $this->balance($userId));
        $this->assertSame(0, $this->typeCount('WL-REFUND-OUTER', 'Refund'));
    }

    public function test_failed_refund_insert_rolls_wallet_back(): void
    {
        $userId = $this->user(6, 1, 40);
        $reportId = $this->recharge($userId, 10, 'WL-REFUND-FAIL');
        try {
            DB::unprepared('DROP TRIGGER IF EXISTS netcell_wallet_test_fail');
            DB::unprepared(
                'CREATE TRIGGER netcell_wallet_test_fail BEFORE INSERT ON reports '
                .'FOR EACH ROW BEGIN '
                .'IF @netcell_wallet_test_fail = 1 AND NEW.transaction_type = \'Refund\' THEN '
                .'SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'forced wallet rollback\'; '
                .'END IF; END'
            );
        } catch (\Throwable $e) {
            $this->markTestSkipped('Local MySQL cannot create the rollback trigger: '.$e->getMessage());
        }
        DB::statement('SET @netcell_wallet_test_fail = 1');

        try {
            \helpers::refund_row($reportId);
            $this->fail('Refund insert failure did not roll back.');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('forced wallet rollback', $e->getMessage());
        } finally {
            DB::statement('SET @netcell_wallet_test_fail = 0');
            $this->dropRollbackTrigger();
        }

        $this->assertSame(40.0, $this->balance($userId));
        $this->assertSame(0, $this->typeCount('WL-REFUND-FAIL', 'Refund'));
    }

    public function test_commission_credit_and_reversal_are_not_duplicated(): void
    {
        [$retailer, $dt, $md, $wt] = $this->commissionChain();
        $reportId = $this->recharge($retailer, 100, 'WL-COM');

        \helpers::SetCommission($reportId);
        \helpers::SetCommission($reportId);

        $this->assertSame(500.0, $this->balance($retailer));
        $this->assertSame(102.0, $this->balance($dt));
        $this->assertSame(103.0, $this->balance($md));
        $this->assertSame(104.0, $this->balance($wt));
        $this->assertSame(1, $this->commissionCount('WL-COM', $dt));
        $this->assertSame(1, $this->commissionCount('WL-COM', $md));
        $this->assertSame(1, $this->commissionCount('WL-COM', $wt));
        $origin = DB::table('reports')->where('id', $reportId)->first();
        $this->assertEqualsWithDelta(2.0, (float) $origin->dt_commission, 0.001);
        $this->assertEqualsWithDelta(3.0, (float) $origin->md_commission, 0.001);
        $this->assertEqualsWithDelta(4.0, (float) $origin->wt_commission, 0.001);

        $this->assertSame(0, \helpers::ReverseCommission($reportId));
        $this->assertSame(0, \helpers::ReverseCommission($reportId));
        $this->assertSame(100.0, $this->balance($dt));
        $this->assertSame(100.0, $this->balance($md));
        $this->assertSame(100.0, $this->balance($wt));
        $this->assertSame(1, $this->typeCountForUser('WL-COM', 'Reverse Commission', $dt));

        \helpers::SetCommission($reportId);
        $this->assertSame(102.0, $this->balance($dt));
        $this->assertSame(103.0, $this->balance($md));
        $this->assertSame(104.0, $this->balance($wt));
        $this->assertSame(2, $this->commissionCount('WL-COM', $dt));
    }

    public function test_concurrent_refunds_credit_the_wallet_once(): void
    {
        $userId = $this->user(6, 1, 100);
        $reportId = $this->recharge($userId, 10, 'WL-REFUND-RACE');
        $results = $this->runTogether('refund', $reportId);

        $this->assertCount(2, $results);
        foreach ($results as $result) {
            $this->assertTrue($result['ok'], $result['error'] ?? 'concurrent refund failed');
        }
        $credits = array_map(static fn ($row) => (int) $row['result'], $results);
        sort($credits);
        $this->assertSame(0, $credits[0]);
        $this->assertGreaterThan(0, $credits[1]);
        $this->assertSame(110.0, $this->balance($userId));
        $this->assertSame(1, $this->typeCount('WL-REFUND-RACE', 'Refund'));
    }

    public function test_second_connection_waits_on_the_report_row_lock(): void
    {
        $userId = $this->user(6, 1, 70);
        $reportId = $this->recharge($userId, 5, 'WL-REFUND-LOCK');
        $status = sys_get_temp_dir().DIRECTORY_SEPARATOR.'netcell-wallet-'.$reportId.'.status';
        @unlink($status);

        DB::beginTransaction();
        DB::table('reports')->where('id', $reportId)->lockForUpdate()->first();
        $process = $this->startRunner('refund', $reportId, $status);
        try {
            $started = $this->waitForStatusPrefix($status, 'started', 10);
            $this->assertTrue($started, 'Concurrent refund process did not start');
            usleep(1200000);
            $mid = is_file($status) ? (string) file_get_contents($status) : '';
            $this->assertStringStartsWith('started', $mid, 'Refund finished while the source report lock was still held');
            $this->assertSame(70.0, $this->balanceOnFreshConnection($userId));
        } finally {
            DB::rollBack();
        }

        $finished = $this->finishRunner($process, 20);
        @unlink($status);
        $this->assertTrue($finished['ok'], $finished['error'] ?? 'locked refund failed');
        $this->assertGreaterThan(0, (int) $finished['result']);
        $this->assertSame(75.0, $this->balance($userId));
        $this->assertSame(1, $this->typeCount('WL-REFUND-LOCK', 'Refund'));
    }

    public function test_concurrent_commission_credits_each_parent_once(): void
    {
        [$retailer, $dt, $md, $wt] = $this->commissionChain();
        $reportId = $this->recharge($retailer, 100, 'WL-COM-RACE');
        $results = $this->runTogether('commission', $reportId);

        foreach ($results as $result) {
            $this->assertTrue($result['ok'], $result['error'] ?? 'concurrent commission failed');
        }
        $this->assertSame(102.0, $this->balance($dt));
        $this->assertSame(103.0, $this->balance($md));
        $this->assertSame(104.0, $this->balance($wt));
        $this->assertSame(1, $this->commissionCount('WL-COM-RACE', $dt));
        $this->assertSame(1, $this->commissionCount('WL-COM-RACE', $md));
        $this->assertSame(1, $this->commissionCount('WL-COM-RACE', $wt));
    }

    public function test_fund_transfer_still_moves_both_wallets_once(): void
    {
        $parent = $this->user(5, 1, 200);
        $child = $this->user(6, $parent, 20);
        $result = \helpers::transferFundToDownline($parent, $child, 25.0, 'wallet concurrency regression');

        $this->assertSame('success', $result['type']);
        $this->assertSame(175.0, $this->balance($parent));
        $this->assertSame(45.0, $this->balance($child));
        $this->orderIds[] = (string) $result['order_id'];
        $this->assertSame(1, $this->typeCount((string) $result['order_id'], 'Transfer Money'));
        $this->assertSame(1, $this->typeCount((string) $result['order_id'], 'Receive Money'));
    }

    private function commissionChain(): array
    {
        $schemeId = $this->scheme();
        $wt = $this->user(2, 1, 100, $schemeId);
        $md = $this->user(4, $wt, 100, $schemeId);
        $dt = $this->user(5, $md, 100, $schemeId);
        $retailer = $this->user(6, $dt, 500, $schemeId);

        return [$retailer, $dt, $md, $wt];
    }

    private function scheme(): int
    {
        $id = (int) DB::table('schemes')->insertGetId($this->onlyColumns('schemes', [
            'scheme_name' => 'WalletLock '.uniqid(),
            'status' => 1,
            'deleted_at' => 0,
            'user_id' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
        $this->schemeIds[] = $id;
        DB::table('scheme_commissions')->insert($this->onlyColumns('scheme_commissions', [
            'scheme_id' => $id,
            'provider_id' => $this->providerId,
            'wt_amount_type' => 'Commission Flat',
            'wt_amount_value' => 4,
            'md_amount_type' => 'Commission Flat',
            'md_amount_value' => 3,
            'dt_amount_type' => 'Commission Flat',
            'dt_amount_value' => 2,
            'rt_amount_type' => 'Commission Flat',
            'rt_amount_value' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]));

        return $id;
    }

    private function user(int $roleId, int $parentId, float $balance, int $schemeId = 0): int
    {
        $id = (int) DB::table('users')->insertGetId($this->onlyColumns('users', [
            'parent_id' => $parentId,
            'role_id' => $roleId,
            'scheme_id' => $schemeId,
            'mobile_number' => '7'.random_int(100000000, 999999999),
            'password' => 'wallet-lock-test',
            'login_key' => 'wallet-lock-'.uniqid(),
            'status' => 1,
            'deleted_at' => 0,
            'first_name' => 'WalletLockTest',
            'wallet_balance' => $balance,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
        $this->userIds[] = $id;

        return $id;
    }

    private function recharge(int $userId, float $amount, string $orderId): int
    {
        $this->orderIds[] = $orderId;
        $id = (int) DB::table('reports')->insertGetId(\helpers::filterReportColumns([
            'user_id' => $userId,
            'order_id' => $orderId,
            'number' => '9999999999',
            'amount' => $amount,
            'total_amount' => $amount,
            'commission' => 0,
            'admin_commission' => 0,
            'api_commission' => 0,
            'fund_type' => 'Debit',
            'transaction_type' => 'Recharge',
            'provider_id' => $this->providerId,
            'service_id' => 1,
            'api_id' => 0,
            'remark' => 'wallet concurrency fixture',
            'status' => 'Success',
            'path' => 'WEB',
            'ip_address' => '127.0.0.1',
            'opening_balance' => 0,
            'closing_balance' => 0,
            'transaction_date' => now()->format('Y-m-d H:i:s'),
            'created_at' => now(),
            'updated_at' => now(),
        ]));
        $this->reportIds[] = $id;

        return $id;
    }

    private function balance(int $userId): float
    {
        return round((float) DB::table('users')->where('id', $userId)->value('wallet_balance'), 2);
    }

    private function balanceOnFreshConnection(int $userId): float
    {
        return round((float) DB::connection('mysql')->table('users')->where('id', $userId)->value('wallet_balance'), 2);
    }

    private function typeCount(string $orderId, string $type): int
    {
        return (int) DB::table('reports')
            ->where('order_id', $orderId)
            ->where('transaction_type', $type)
            ->where('status', 'Success')
            ->count();
    }

    private function typeCountForUser(string $orderId, string $type, int $userId): int
    {
        return (int) DB::table('reports')
            ->where('order_id', $orderId)
            ->where('user_id', $userId)
            ->where('transaction_type', $type)
            ->where('status', 'Success')
            ->count();
    }

    private function commissionCount(string $orderId, int $userId): int
    {
        return $this->typeCountForUser($orderId, 'Commission', $userId);
    }

    private function onlyColumns(string $table, array $data): array
    {
        $columns = array_flip(Schema::getColumnListing($table));

        return array_intersect_key($data, $columns);
    }

    private function dropRollbackTrigger(): void
    {
        try {
            DB::unprepared('DROP TRIGGER IF EXISTS netcell_wallet_test_fail');
        } catch (\Throwable $e) {
        }
    }

    /**
     * @return array<int, array{ok: bool, result?: int, error?: string}>
     */
    private function runTogether(string $action, int $reportId): array
    {
        $first = $this->startRunner($action, $reportId, '');
        $second = $this->startRunner($action, $reportId, '');
        $results = [
            $this->finishRunner($first, 30),
            $this->finishRunner($second, 30),
        ];

        return $results;
    }

    /** @return array{process: resource, stdout: resource, stderr: resource} */
    private function startRunner(string $action, int $reportId, string $statusFile): array
    {
        $cmd = [PHP_BINARY, base_path('tests/Support/wallet_txn_runner.php'), $action, (string) $reportId];
        if ($statusFile !== '') {
            $cmd[] = $statusFile;
        }
        $pipes = [];
        $process = proc_open($cmd, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, base_path());
        if (! is_resource($process)) {
            $this->fail('Could not start a second PHP process for the MySQL lock test');
        }

        return ['process' => $process, 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
    }

    /** @param array{process: resource, stdout: resource, stderr: resource} $running */
    private function finishRunner(array $running, int $timeoutSeconds): array
    {
        $deadline = time() + $timeoutSeconds;
        $stdout = '';
        $stderr = '';
        stream_set_blocking($running['stdout'], false);
        stream_set_blocking($running['stderr'], false);
        do {
            $stdout .= (string) stream_get_contents($running['stdout']);
            $stderr .= (string) stream_get_contents($running['stderr']);
            $status = proc_get_status($running['process']);
            if (! $status['running']) {
                break;
            }
            usleep(100000);
        } while (time() < $deadline);
        $stdout .= (string) stream_get_contents($running['stdout']);
        $stderr .= (string) stream_get_contents($running['stderr']);
        fclose($running['stdout']);
        fclose($running['stderr']);
        if (proc_get_status($running['process'])['running']) {
            proc_terminate($running['process']);
            $this->fail('Wallet runner timed out. '.$stderr);
        }
        proc_close($running['process']);
        $decoded = json_decode(trim($stdout), true);
        if (! is_array($decoded)) {
            $this->fail('Wallet runner returned invalid output: '.$stdout.' '.$stderr);
        }

        return $decoded;
    }

    private function waitForStatusPrefix(string $file, string $prefix, int $seconds): bool
    {
        $deadline = time() + $seconds;
        do {
            if (is_file($file) && str_starts_with((string) file_get_contents($file), $prefix)) {
                return true;
            }
            usleep(100000);
        } while (time() < $deadline);

        return false;
    }
}
