<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SpecialCommissionApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is required.');
        }
        config([
            'database.connections.sqlite_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'sqlite_test',
            'cache.default' => 'array',
        ]);
        DB::purge('sqlite_test');

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->integer('role_id');
            $t->integer('scheme_id');
            $t->string('login_key');
        });
        Schema::create('schemes', function (Blueprint $t) {
            $t->id();
            $t->integer('status')->default(1);
            $t->integer('deleted_at')->default(0);
        });
        Schema::create('services', function (Blueprint $t) {
            $t->id();
            $t->string('service_name');
            $t->integer('status')->default(1);
            $t->integer('deleted_at')->default(0);
        });
        Schema::create('providers', function (Blueprint $t) {
            $t->id();
            $t->string('provider_name');
            $t->string('provider_logo')->nullable();
            $t->integer('service_id')->default(1);
            $t->integer('status')->default(1);
            $t->integer('provider_down')->default(0);
            $t->integer('deleted_at')->default(0);
        });
        Schema::create('amount_blocks', function (Blueprint $t) {
            $t->id();
            $t->integer('provider_id');
            $t->string('amount');
            $t->integer('status')->default(1);
        });
        Schema::create('scheme_commissions', fn (Blueprint $t) => $t->id());
        \helpers::ensureDenominationCommissionTable();

        DB::table('schemes')->insert(['id' => 1]);
        DB::table('services')->insert(['id' => 1, 'service_name' => 'Mobile']);
        DB::table('providers')->insert([
            ['id' => 10, 'provider_name' => 'Airtel', 'status' => 1],
            ['id' => 11, 'provider_name' => 'Vi', 'status' => 1],
            ['id' => 12, 'provider_name' => 'Zed', 'status' => 0],
        ]);
        DB::table('users')->insert([
            ['id' => 1, 'role_id' => 6, 'scheme_id' => 1, 'login_key' => 'rt'],
            ['id' => 2, 'role_id' => 5, 'scheme_id' => 1, 'login_key' => 'dt'],
            ['id' => 3, 'role_id' => 4, 'scheme_id' => 1, 'login_key' => 'md'],
        ]);
    }

    private function slab(array $over = []): void
    {
        DB::table('scheme_commission_denominations')->insert($over + [
            'scheme_id' => 1, 'provider_id' => 10, 'min_amount' => 299, 'max_amount' => 299,
            'rt_amount_type' => 'Commission Percent', 'rt_amount_value' => 3.5,
            'dt_amount_type' => 'Commission Flat', 'dt_amount_value' => 2,
            'md_amount_type' => 'Commission Percent', 'md_amount_value' => 0,
        ]);
    }

    private function fetch(string $key, int $provider = 10): array
    {
        return $this->postJson('/api/v1/special-commissions', ['login_key' => $key, 'user_id' => 2, 'provider_id' => $provider])
            ->assertOk()->assertJsonPath('type', 'success')->json('special_commissions');
    }

    public function test_service_providers_includes_role_specific_commissions(): void
    {
        $this->slab();
        $this->slab(['provider_id' => 12]);

        $data = collect($this->postJson('/api/v1/service-providers', ['login_key' => 'rt', 'service_id' => 1])
            ->assertOk()->json('data'))->keyBy('id');

        $this->assertSame([['amount' => 299, 'commission_type' => 'percent', 'commission_value' => 3.5, 'label' => 'Special']], $data[10]['special_commissions']);
        $this->assertSame([], $data[11]['special_commissions']);
        $this->assertSame([], $data[12]['special_commissions']);
        $this->assertSame('Airtel', $data[10]['provider_name']);

        $this->assertSame([['amount' => 299, 'commission_type' => 'flat', 'commission_value' => 2, 'label' => 'Special']], $this->fetch('dt'));
        $this->assertSame([], $this->fetch('md'));
    }

    public function test_skips_ranges_charges_blocked_and_superseded_slabs(): void
    {
        $this->slab(['min_amount' => 100, 'max_amount' => 199]);
        $this->slab(['min_amount' => 399, 'max_amount' => 399, 'rt_amount_type' => 'Charge Flat']);
        $this->slab(['min_amount' => 499, 'max_amount' => 499]);
        $this->slab(['min_amount' => 499, 'max_amount' => 499, 'rt_amount_value' => 0]);
        $this->slab(['min_amount' => 599, 'max_amount' => 599]);
        $this->slab(['scheme_id' => 2, 'min_amount' => 699, 'max_amount' => 699]);
        DB::table('amount_blocks')->insert(['provider_id' => 10, 'amount' => '599']);
        $this->slab();

        $this->assertSame([299], array_column($this->fetch('rt'), 'amount'));
        $this->assertEqualsWithDelta(299 * 3.5 / 100, \helpers::getCommission(299, 1, 10, 6), 0.001);

        DB::table('schemes')->update(['status' => 0]);
        $this->assertSame([], $this->fetch('rt'));
    }

    public function test_dedicated_endpoint_requires_login(): void
    {
        $this->postJson('/api/v1/special-commissions', ['provider_id' => 10])->assertJsonPath('type', 'error');
    }
}
