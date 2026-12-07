<?php

namespace Tests\Feature;

use App\Services\DuplicateRechargeGuard;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DuplicateRechargeGuardTest extends TestCase
{
    /** @var array<int, int> */
    private array $reportIds = [];

    /** @var array<int, int> */
    private array $blockIds = [];

    private ?int $userId = null;

    private string $loginKey = '';

    private int $providerId = 0;

    private string $originalLoginKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        $host = (string) config('database.connections.mysql.host');
        $name = (string) config('database.connections.mysql.database');
        if ($host !== '127.0.0.1' || $name !== 'netcell_recharge') {
            $this->fail('Refusing duplicate-recharge tests against '.$host.'/'.$name);
        }

        try {
            DB::connection()->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Local MySQL unavailable: '.$e->getMessage());
        }

        \App\Services\SystemSettingService::forgetCache();
        if (DuplicateRechargeGuard::intervalMinutes() <= 0) {
            $this->markTestSkipped('interval_recharge_minute is disabled in local DB');
        }

        $user = DB::table('users')
            ->where('status', 1)
            ->whereNotIn('role_id', [1, 2])
            ->orderBy('id')
            ->first(['id', 'login_key']);
        if (! $user) {
            $this->markTestSkipped('Need at least one non-admin active user for tests');
        }
        $this->userId = (int) $user->id;
        $this->originalLoginKey = (string) ($user->login_key ?? '');
        $this->loginKey = 'dup-test-'.uniqid();
        DB::table('users')->where('id', $this->userId)->update(['login_key' => $this->loginKey]);

        $provider = DB::table('providers')->where('status', 1)->orderBy('id')->first(['id']);
        if (! $provider) {
            $this->markTestSkipped('Need at least one provider for tests');
        }
        $this->providerId = (int) $provider->id;
    }

    protected function tearDown(): void
    {
        if ($this->blockIds !== []) {
            try {
                DB::table('duplicate_recharge_blocks')->whereIn('id', $this->blockIds)->delete();
            } catch (\Throwable $e) {
            }
        }
        if ($this->reportIds !== []) {
            try {
                DB::table('reports')->whereIn('id', $this->reportIds)->delete();
            } catch (\Throwable $e) {
            }
        }
        if ($this->userId) {
            try {
                DB::table('users')->where('id', $this->userId)->update(['login_key' => $this->originalLoginKey]);
            } catch (\Throwable $e) {
            }
        }
        parent::tearDown();
    }

    private function insertReport(string $status, string $number, float $amount, ?Carbon $createdAt = null): int
    {
        $now = $createdAt ?: Carbon::now();
        $row = [
            'user_id' => $this->userId,
            'number' => $number,
            'provider_id' => $this->providerId,
            'amount' => $amount,
            'total_amount' => $amount,
            'commission' => 0,
            'status' => $status,
            'order_id' => 'TST'.uniqid(),
            'transaction_type' => 'Recharge',
            'fund_type' => 'Debit',
            'created_at' => $now,
            'updated_at' => $now,
        ];
        // Only keep columns that exist (schema varies slightly by env).
        $cols = Schema::getColumnListing('reports');
        $row = array_intersect_key($row, array_flip($cols));
        $id = (int) DB::table('reports')->insertGetId($row);
        $this->reportIds[] = $id;

        return $id;
    }

    public function test_pending_blocks_outside_interval_window(): void
    {
        $number = '90000'.random_int(10000, 99999);
        $this->insertReport('Pending', $number, 49.0, Carbon::now()->subMinutes(20));

        $dup = DuplicateRechargeGuard::evaluate((int) $this->userId, $number, 49.0, $this->providerId, false);
        $this->assertNotNull($dup);
        $this->assertSame('pending_unresolved', $dup['reason']);
        $this->assertSame(0, (int) $dup['remaining_seconds']);
    }

    public function test_failed_allows_retry(): void
    {
        $number = '90000'.random_int(10000, 99999);
        $this->insertReport('Failed', $number, 51.0, Carbon::now()->subMinute());

        $dup = DuplicateRechargeGuard::evaluate((int) $this->userId, $number, 51.0, $this->providerId, false);
        $this->assertNull($dup);
    }

    public function test_failure_label_allows_retry(): void
    {
        $number = '90000'.random_int(10000, 99999);
        $this->insertReport('FAILURE', $number, 54.0, Carbon::now()->subMinute());

        $dup = DuplicateRechargeGuard::evaluate((int) $this->userId, $number, 54.0, $this->providerId, false);
        $this->assertNull($dup);
    }

    public function test_newer_failure_clears_success_prevention_time(): void
    {
        $number = '90000'.random_int(10000, 99999);
        $this->insertReport('Success', $number, 55.0, Carbon::now()->subMinutes(2));
        $this->insertReport('Failure', $number, 55.0, Carbon::now()->subMinute());

        $dup = DuplicateRechargeGuard::evaluate((int) $this->userId, $number, 55.0, $this->providerId, false);
        $this->assertNull($dup);
    }

    public function test_success_blocks_inside_interval_only(): void
    {
        $minutes = DuplicateRechargeGuard::intervalMinutes();
        $number = '90000'.random_int(10000, 99999);
        $this->insertReport('Success', $number, 52.0, Carbon::now()->subMinutes(1));

        $dup = DuplicateRechargeGuard::evaluate((int) $this->userId, $number, 52.0, $this->providerId, false);
        $this->assertNotNull($dup);
        $this->assertSame('interval_duplicate', $dup['reason']);
        $this->assertGreaterThan(0, (int) $dup['remaining_seconds']);

        $number2 = '90000'.random_int(10000, 99999);
        $this->insertReport('Success', $number2, 53.0, Carbon::now()->subMinutes($minutes + 5));
        $this->assertNull(
            DuplicateRechargeGuard::evaluate((int) $this->userId, $number2, 53.0, $this->providerId, false)
        );
    }

    public function test_mysql_lock_acquire_and_release(): void
    {
        putenv('DUP_RC_FORCE_MYSQL_LOCK=true');
        $_ENV['DUP_RC_FORCE_MYSQL_LOCK'] = 'true';
        $_SERVER['DUP_RC_FORCE_MYSQL_LOCK'] = 'true';

        $handle = DuplicateRechargeGuard::acquireSubmitLock((int) $this->userId, '9999912345', 10.0, $this->providerId);
        $this->assertNotNull($handle);
        $this->assertSame('mysql', $handle['backend']);

        // Contended acquire must use a different MySQL connection (GET_LOCK is re-entrant on same conn).
        $cfg = config('database.connections.mysql');
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s', $cfg['host'], $cfg['port'] ?? 3306, $cfg['database']);
        $pdo2 = new \PDO($dsn, $cfg['username'], $cfg['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $stmt = $pdo2->prepare('SELECT GET_LOCK(?, 1) AS l');
        $stmt->execute([$handle['name']]);
        $got = (int) $stmt->fetch(\PDO::FETCH_ASSOC)['l'];
        $this->assertSame(0, $got, 'Second connection must not steal an held GET_LOCK');

        DuplicateRechargeGuard::releaseSubmitLock($handle);
        $stmt->execute([$handle['name']]);
        $gotAfter = (int) $stmt->fetch(\PDO::FETCH_ASSOC)['l'];
        $this->assertSame(1, $gotAfter);
        $pdo2->prepare('SELECT RELEASE_LOCK(?)')->execute([$handle['name']]);

        putenv('DUP_RC_FORCE_MYSQL_LOCK');
        unset($_ENV['DUP_RC_FORCE_MYSQL_LOCK'], $_SERVER['DUP_RC_FORCE_MYSQL_LOCK']);
    }

    public function test_array_cache_is_not_treated_as_safe_lock_store(): void
    {
        // phpunit.xml sets CACHE_DRIVER=array — must not silently use it for atomic locks.
        config(['cache.default' => 'array']);
        $this->assertFalse(DuplicateRechargeGuard::cacheLockIsSafe());
    }

    public function test_check_api_route_clear_and_blocked(): void
    {
        $number = '90000'.random_int(10000, 99999);

        $clear = $this->postJson('/api/v1/check-duplicate-recharge', [
            'login_key' => $this->loginKey,
            'user_id' => $this->userId,
            'number' => $number,
            'amount' => 77,
            'provider_id' => $this->providerId,
        ]);
        $clear->assertOk();
        $clear->assertJsonPath('type', 'success');
        $clear->assertJsonPath('duplicate_check_status', 'CLEAR');

        $this->insertReport('Pending', $number, 77.0, Carbon::now()->subMinutes(2));

        $blocked = $this->postJson('/api/v1/check-duplicate-recharge', [
            'login_key' => $this->loginKey,
            'user_id' => $this->userId,
            'number' => $number,
            'amount' => 77,
            'provider_id' => $this->providerId,
        ]);
        $blocked->assertOk();
        $blocked->assertJsonPath('type', 'error');
        $blocked->assertJsonPath('block_reason', 'pending_unresolved');

        DuplicateRechargeGuard::ensureTable();
        $log = DB::table('duplicate_recharge_blocks')
            ->where('user_id', $this->userId)
            ->where('mobile_number', $number)
            ->where('channel', 'CHECK')
            ->orderByDesc('id')
            ->first();
        if ($log) {
            $this->blockIds[] = (int) $log->id;
        }
        $this->assertNotNull($log);
    }
}
