<?php

namespace Tests\Feature;

use App\Services\SystemSettingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class YoupiPaymentTest extends TestCase
{
    private const SECRET = 'whsec_test_secret';

    private const MERCHANT_KEY = 'mk_live_test_secret_key';

    protected function setUp(): void
    {
        parent::setUp();
        $this->useMemorySqlite();
        SystemSettingService::forgetCache();
        config([
            'youpi.base_url' => 'https://netcellupi.in',
            'youpi.merchant_id' => 'merchant-uuid',
            'youpi.merchant_key' => self::MERCHANT_KEY,
            'youpi.webhook_secret' => self::SECRET,
        ]);
        $this->migrate();
        DB::table('users')->insert([
            'id' => 7,
            'login_key' => 'youpi-login',
            'role_id' => 3,
            'first_name' => 'Ravi',
            'email' => 'ravi@example.com',
            'mobile_number' => '+91 98765 43210',
            'wallet_balance' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_create_payment_calls_gateway_and_hides_the_merchant_key(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://netcellupi.in/api/v1/payments' => Http::response([
                'paymentId' => 'pay_abc12345',
                'checkoutUrl' => 'https://netcellupi.in/checkout/pay_abc12345',
                'orderId' => 'ignored',
                'amount' => '499.00',
                'status' => 'INITIATED',
            ], 201),
        ]);

        $response = $this->postJson('/api/v1/netcell-pg/payments', [
            'login_key' => 'youpi-login',
            'user_id' => 7,
            'amount' => 499,
        ]);

        $response->assertCreated()
            ->assertJsonPath('paymentId', 'pay_abc12345')
            ->assertJsonPath('checkoutUrl', 'https://netcellupi.in/checkout/pay_abc12345')
            ->assertJsonPath('amount', 499)
            ->assertJsonPath('status', 'INITIATED');
        $this->assertStringNotContainsString(self::MERCHANT_KEY, $response->getContent());
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());

        Http::assertSent(function ($request) {
            $data = $request->data();

            return $request->method() === 'POST'
                && $request->url() === 'https://netcellupi.in/api/v1/payments'
                && $request->hasHeader('X-Merchant-Key', self::MERCHANT_KEY)
                && $request->hasHeader('X-Merchant-Id', 'merchant-uuid')
                && $request->hasHeader('Idempotency-Key', $data['orderId'] ?? '')
                && ($data['amount'] ?? '') === '499.00'
                && ($data['currency'] ?? '') === 'INR'
                && ($data['skipCustomerAuth'] ?? false) === true
                && ($data['customerName'] ?? '') === 'Ravi'
                && ($data['customerPhone'] ?? '') === '9876543210'
                && ($data['customer']['name'] ?? '') === 'Ravi'
                && ($data['customer']['email'] ?? '') === 'ravi@example.com'
                && ($data['customer']['phone'] ?? '') === '9876543210'
                && str_contains((string) ($data['returnUrl'] ?? ''), 'users/fund/add-money')
                && ($data['metadata']['source'] ?? '') === 'netcellpay'
                && ($data['metadata']['gateway'] ?? '') === 'NETCELL-PG';
        });

        $order = DB::table('youpi_payments')->where('payment_id', 'pay_abc12345')->first();
        $this->assertNotNull($order);
        $this->assertSame('INITIATED', $order->status);
        $this->assertSame(0.0, (float) DB::table('users')->where('id', 7)->value('wallet_balance'));
    }

    public function test_localhost_checkout_url_is_rewritten_to_the_public_gateway(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://netcellupi.in/api/v1/payments' => Http::response([
                'paymentId' => 'f88ba6cb-524d-4606-8408-07ec4384d9d1',
                'checkoutUrl' => 'http://localhost:7000/checkout/f88ba6cb-524d-4606-8408-07ec4384d9d1',
                'orderId' => 'ignored',
                'amount' => '100.00',
                'status' => 'INITIATED',
            ], 201),
        ]);

        $this->postJson('/api/v1/netcell-pg/payments', [
            'login_key' => 'youpi-login',
            'user_id' => 7,
            'amount' => 100,
        ])->assertCreated()
            ->assertJsonPath('checkoutUrl', 'https://netcellupi.in/checkout/f88ba6cb-524d-4606-8408-07ec4384d9d1');
    }

    public function test_retailer_add_money_opens_youpi_checkout(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://netcellupi.in/api/v1/payments' => Http::response([
                'paymentId' => 'pay_retailer1',
                'checkoutUrl' => 'https://netcellupi.in/checkout/pay_retailer1',
                'orderId' => 'ignored',
                'amount' => '499.00',
                'status' => 'INITIATED',
            ], 201),
        ]);

        $this->postJson('/api/v1/instant-add-money', [
            'login_key' => 'youpi-login',
            'user_id' => 7,
            'amount' => 499,
        ])->assertOk()
            ->assertJsonPath('type', 'success')
            ->assertJsonPath('paymentId', 'pay_retailer1')
            ->assertJsonPath('pay_url', 'https://netcellupi.in/checkout/pay_retailer1');

        $this->postJson('/api/v1/instant-add-money-qr-code', [
            'login_key' => 'youpi-login',
            'user_id' => 7,
            'amount' => 499,
        ])->assertOk()
            ->assertJsonPath('type', 'success')
            ->assertJsonPath('pay_url', 'https://netcellupi.in/checkout/pay_retailer1');

        $this->assertSame(0.0, (float) DB::table('users')->where('id', 7)->value('wallet_balance'));
    }

    public function test_add_money_stays_on_netcell_pg_when_the_merchant_key_is_missing(): void
    {
        config([
            'youpi.merchant_id' => '',
            'youpi.merchant_key' => '',
        ]);

        $response = $this->postJson('/api/v1/instant-add-money', [
            'login_key' => 'youpi-login',
            'user_id' => 7,
            'amount' => 499,
        ]);

        $response->assertStatus(503)
            ->assertJsonPath('type', 'error');
        $this->assertStringNotContainsString('pay/upi', $response->getContent());
        $this->assertStringNotContainsString('upi://', $response->getContent());
    }

    public function test_webhook_rejects_a_bad_signature_before_crediting(): void
    {
        $this->seedOrder('YPBAD', 'pay_bad12345');
        $raw = $this->payload('YPBAD', 'SUCCESS', 'UPI', '499.00', '123456789012');

        $this->postWebhook($raw, 'sha256='.str_repeat('ab', 32), 'del-bad')
            ->assertStatus(401)
            ->assertJsonPath('message', 'Invalid signature');
        $this->postWebhook($raw, 'sha256='.str_repeat('ab', 32), 'del-bad', '/api/youpi-webhook')
            ->assertStatus(401);

        $this->assertSame('INITIATED', DB::table('youpi_payments')->where('order_id', 'YPBAD')->value('status'));
        $this->assertSame(0.0, (float) DB::table('users')->where('id', 7)->value('wallet_balance'));
        $this->assertSame(0, DB::table('reports')->count());
    }

    public function test_webhook_marks_upi_paid_once_and_ignores_a_duplicate_delivery(): void
    {
        $this->seedOrder('YPOK', 'pay_ok123456');
        $raw = $this->payload('YPOK', 'SUCCESS', 'UPI', '499.00', '123456789012', 'pay_ok123456');
        $signature = $this->sign($raw);

        $this->postWebhook($raw, $signature, 'del-ok')
            ->assertOk()
            ->assertJsonPath('status', 'PAID')
            ->assertJsonPath('duplicate', false);

        $this->postWebhook($raw, $signature, 'del-ok')
            ->assertOk()
            ->assertJsonPath('duplicate', true);

        $this->assertSame('PAID', DB::table('youpi_payments')->where('order_id', 'YPOK')->value('status'));
        $this->assertSame('123456789012', DB::table('youpi_payments')->where('order_id', 'YPOK')->value('utr'));
        $this->assertSame(499.0, (float) DB::table('users')->where('id', 7)->value('wallet_balance'));
        $this->assertSame(1, DB::table('reports')->where('order_id', 'YPOK')->where('status', 'Success')->count());
        $this->assertSame(1, DB::table('youpi_webhook_deliveries')->where('delivery_id', 'del-ok')->count());
    }

    public function test_observed_success_upi_credits_the_wallet(): void
    {
        $this->seedOrder('YPOBS', 'pay_obs12345');
        $raw = $this->payload('YPOBS', 'OBSERVED_SUCCESS', 'UPI', '499.00', '', 'pay_obs12345');

        $this->postWebhook($raw, $this->sign($raw), 'del-obs')
            ->assertOk()
            ->assertJsonPath('status', 'PAID');

        $this->assertSame('PAID', DB::table('youpi_payments')->where('order_id', 'YPOBS')->value('status'));
        $this->assertSame(499.0, (float) DB::table('users')->where('id', 7)->value('wallet_balance'));
        $this->assertSame(1, DB::table('reports')->where('order_id', 'YPOBS')->where('transaction_type', 'Upi Add Money')->count());
    }

    public function test_a_formatted_gateway_slot_amount_is_accepted_and_the_wallet_amount_stays_selected(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://netcellupi.in/api/v1/payments' => Http::response([
                'paymentId' => 'pay_slotfmt1',
                'checkoutUrl' => 'https://netcellupi.in/checkout/pay_slotfmt1',
                'amount' => '₹1,001.00',
                'status' => 'INITIATED',
            ], 201),
        ]);

        $this->postJson('/api/v1/instant-add-money', [
            'login_key' => 'youpi-login',
            'user_id' => 7,
            'amount' => 1000,
        ])->assertOk()
            ->assertJsonPath('type', 'success')
            ->assertJsonPath('amount', 1000)
            ->assertJsonPath('payableAmount', 1001);

        $order = DB::table('youpi_payments')->where('payment_id', 'pay_slotfmt1')->first();
        $this->assertSame('1000.00', number_format((float) $order->amount, 2, '.', ''));
        $this->assertSame('1001.00', number_format((float) $order->payable_amount, 2, '.', ''));
    }

    public function test_two_retailers_can_start_the_same_amount_when_the_gateway_adds_a_slot_offset(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://netcellupi.in/api/v1/payments' => Http::sequence()
                ->push([
                    'paymentId' => 'pay_slot1000',
                    'checkoutUrl' => 'https://netcellupi.in/checkout/pay_slot1000',
                    'amount' => '1000.00',
                    'status' => 'INITIATED',
                ], 201)
                ->push([
                    'paymentId' => 'pay_slot1001',
                    'checkoutUrl' => 'https://netcellupi.in/checkout/pay_slot1001',
                    'amount' => '1001.00',
                    'status' => 'INITIATED',
                ], 201),
        ]);

        $this->postJson('/api/v1/instant-add-money', [
            'login_key' => 'youpi-login',
            'user_id' => 7,
            'amount' => 1000,
        ])->assertOk()
            ->assertJsonPath('amount', 1000)
            ->assertJsonPath('payableAmount', 1000);

        $this->postJson('/api/v1/instant-add-money', [
            'login_key' => 'youpi-login',
            'user_id' => 7,
            'amount' => 1000,
        ])->assertOk()
            ->assertJsonPath('amount', 1000)
            ->assertJsonPath('payableAmount', 1001)
            ->assertJsonPath('message', 'Pay ₹1001.00 in UPI. Wallet will be credited ₹1000.00.');

        $first = DB::table('youpi_payments')->where('payment_id', 'pay_slot1000')->first();
        $second = DB::table('youpi_payments')->where('payment_id', 'pay_slot1001')->first();
        $this->assertSame('1000.00', number_format((float) $first->amount, 2, '.', ''));
        $this->assertSame('1000.00', number_format((float) $second->amount, 2, '.', ''));
        $this->assertSame('1001.00', number_format((float) $second->payable_amount, 2, '.', ''));
        $this->assertSame(0.0, (float) DB::table('users')->where('id', 7)->value('wallet_balance'));

        $sent = [];
        foreach (Http::recorded() as [$request]) {
            if ($request->url() === 'https://netcellupi.in/api/v1/payments') {
                $sent[] = $request->data()['amount'] ?? null;
            }
        }
        $this->assertSame(['1000.00', '1001.00'], $sent);
    }

    public function test_we_change_the_upi_amount_before_the_gateway_when_a_slot_is_already_open(): void
    {
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            $amount = (string) ($request->data()['amount'] ?? '');

            return Http::response([
                'paymentId' => 'pay_echo'.str_replace('.', '', $amount),
                'checkoutUrl' => 'https://netcellupi.in/checkout/pay_echo',
                'amount' => $amount,
                'status' => 'INITIATED',
            ], 201);
        });

        $this->postJson('/api/v1/instant-add-money', [
            'login_key' => 'youpi-login',
            'user_id' => 7,
            'amount' => 1000,
        ])->assertOk()->assertJsonPath('payableAmount', 1000);

        $this->postJson('/api/v1/instant-add-money', [
            'login_key' => 'youpi-login',
            'user_id' => 7,
            'amount' => 1000,
        ])->assertOk()
            ->assertJsonPath('amount', 1000)
            ->assertJsonPath('payableAmount', 1001);
    }

    public function test_webhook_accepts_a_concurrent_upi_slot_offset_and_credits_the_original_amount(): void
    {
        $this->seedOrder('YPOFF', 'pay_off12345');
        $raw = $this->payload('YPOFF', 'SUCCESS', 'UPI', '502.00', '888777666555', 'pay_off12345');

        $this->postWebhook($raw, $this->sign($raw), 'del-off')
            ->assertOk()
            ->assertJsonPath('status', 'PAID');

        $row = DB::table('youpi_payments')->where('order_id', 'YPOFF')->first();
        $this->assertSame('PAID', $row->status);
        $this->assertSame('502.00', number_format((float) $row->paid_amount, 2, '.', ''));
        $this->assertSame('888777666555', $row->utr);
        $this->assertSame(499.0, (float) DB::table('users')->where('id', 7)->value('wallet_balance'));
        $this->assertSame(499.0, (float) DB::table('reports')->where('order_id', 'YPOFF')->value('amount'));
    }

    public function test_webhook_rejects_a_upi_amount_below_the_order_or_more_than_ten_rupees_above(): void
    {
        $this->seedOrder('YPLOW', 'pay_low12345');
        $low = $this->payload('YPLOW', 'SUCCESS', 'UPI', '498.00', '111222333444', 'pay_low12345');
        $this->postWebhook($low, $this->sign($low), 'del-low')->assertOk();
        $this->assertSame('INITIATED', DB::table('youpi_payments')->where('order_id', 'YPLOW')->value('status'));

        $this->seedOrder('YPHIGH', 'pay_high1234');
        $high = $this->payload('YPHIGH', 'SUCCESS', 'UPI', '510.00', '111222333445', 'pay_high1234');
        $this->postWebhook($high, $this->sign($high), 'del-high')->assertOk();
        $this->assertSame('INITIATED', DB::table('youpi_payments')->where('order_id', 'YPHIGH')->value('status'));
        $this->assertSame(0.0, (float) DB::table('users')->where('id', 7)->value('wallet_balance'));
    }

    public function test_webhook_does_not_treat_cod_as_paid(): void
    {
        $this->seedOrder('YPCOD', 'pay_cod12345');
        $raw = $this->payload('YPCOD', 'SUCCESS', 'COD', '499.00', '999999999999');

        $this->postWebhook($raw, $this->sign($raw), 'del-cod')->assertOk();

        $this->assertSame('INITIATED', DB::table('youpi_payments')->where('order_id', 'YPCOD')->value('status'));
        $this->assertSame(0.0, (float) DB::table('users')->where('id', 7)->value('wallet_balance'));
    }

    public function test_status_check_credits_a_reconciled_upi_payment_once(): void
    {
        $this->seedOrder('YPSYNC', 'pay_sync1234');
        Http::preventStrayRequests();
        Http::fake([
            'https://netcellupi.in/api/v1/payments/pay_sync1234' => Http::response([
                'paymentId' => 'pay_sync1234',
                'orderId' => 'YPSYNC',
                'amount' => '499.00',
                'currency' => 'INR',
                'status' => 'RECONCILED',
                'method' => 'UPI',
                'utr' => '555666777888',
            ], 200),
        ]);

        $this->postJson('/api/v1/youpi/payments/status', [
            'login_key' => 'youpi-login',
            'user_id' => 7,
            'paymentId' => 'pay_sync1234',
        ])->assertOk()->assertJsonPath('status', 'PAID')->assertJsonPath('utr', '555666777888');

        $this->postJson('/api/v1/youpi/payments/status', [
            'login_key' => 'youpi-login',
            'user_id' => 7,
            'paymentId' => 'pay_sync1234',
        ])->assertOk()->assertJsonPath('status', 'PAID');

        $this->assertSame(499.0, (float) DB::table('users')->where('id', 7)->value('wallet_balance'));
        $this->assertSame(1, DB::table('reports')->where('order_id', 'YPSYNC')->count());

        Http::assertSent(function ($request) {
            return $request->method() === 'GET'
                && $request->hasHeader('X-Merchant-Key', self::MERCHANT_KEY);
        });
    }

    public function test_portal_sync_credits_a_successful_upi_payment(): void
    {
        $this->seedOrder('YPPORTAL', 'pay_portal12');
        Http::preventStrayRequests();
        Http::fake([
            'https://netcellupi.in/api/v1/payments/pay_portal12' => Http::response([
                'paymentId' => 'pay_portal12',
                'orderId' => 'YPPORTAL',
                'amount' => '499.00',
                'currency' => 'INR',
                'status' => 'SUCCESS',
                'method' => 'UPI',
                'utr' => '444555666777',
            ], 200),
        ]);

        app(\App\Services\Youpi\YoupiPaymentService::class)->syncRecentForUser(7);

        $this->assertSame('PAID', DB::table('youpi_payments')->where('order_id', 'YPPORTAL')->value('status'));
        $this->assertSame(499.0, (float) DB::table('users')->where('id', 7)->value('wallet_balance'));
        $this->assertSame(1, DB::table('reports')->where('order_id', 'YPPORTAL')->where('transaction_type', 'Upi Add Money')->count());
    }

    private function useMemorySqlite(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => false,
            ],
        ]);
        DB::purge('mysql');
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        $driver = DB::connection()->getDriverName();
        $configured = config('database.connections.sqlite.database');
        if ($driver !== 'sqlite' || $configured !== ':memory:') {
            $this->fail('Refusing YouPI tests on '.$driver.'/'.$configured);
        }
    }

    private function migrate(): void
    {
        Schema::connection('sqlite')->create('users', function (Blueprint $table) {
            $table->id();
            $table->string('login_key')->nullable();
            $table->unsignedInteger('role_id')->default(3);
            $table->string('first_name')->nullable();
            $table->string('email')->nullable();
            $table->string('mobile_number')->nullable();
            $table->decimal('wallet_balance', 12, 2)->default(0);
            $table->timestamps();
        });
        Schema::connection('sqlite')->create('reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('credit_user_id')->default(0);
            $table->unsignedBigInteger('debit_user_id')->default(0);
            $table->decimal('amount', 12, 2);
            $table->decimal('total_amount', 12, 2);
            $table->string('fund_type')->nullable();
            $table->string('transaction_type')->nullable();
            $table->string('remark')->nullable();
            $table->string('order_id')->nullable();
            $table->string('status')->nullable();
            $table->decimal('opening_balance', 12, 2)->default(0);
            $table->decimal('closing_balance', 12, 2)->default(0);
            $table->string('transaction_date')->nullable();
            $table->timestamps();
        });
        Schema::connection('sqlite')->create('youpi_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('order_id', 64)->unique();
            $table->string('payment_id', 80)->nullable()->index();
            $table->decimal('amount', 12, 2);
            $table->string('currency', 3)->default('INR');
            $table->string('status', 32)->default('INITIATED');
            $table->string('method', 16)->nullable();
            $table->string('utr', 64)->nullable();
            $table->decimal('paid_amount', 12, 2)->nullable();
            $table->decimal('payable_amount', 12, 2)->nullable();
            $table->string('customer_name', 120)->nullable();
            $table->string('customer_phone', 15)->nullable();
            $table->text('checkout_url')->nullable();
            $table->string('gateway_event', 32)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });
        Schema::connection('sqlite')->create('youpi_webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->string('delivery_id', 128)->unique();
            $table->string('order_id', 64)->index();
            $table->string('event', 32)->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    private function seedOrder(string $orderId, string $paymentId): void
    {
        DB::table('youpi_payments')->insert([
            'user_id' => 7,
            'order_id' => $orderId,
            'payment_id' => $paymentId,
            'amount' => 499,
            'currency' => 'INR',
            'status' => 'INITIATED',
            'customer_name' => 'Ravi',
            'customer_phone' => '9876543210',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function payload(string $orderId, string $event, string $method, string $amount, string $utr, string $paymentId = 'pay_bad12345'): string
    {
        return json_encode([
            'event' => $event,
            'paymentId' => $paymentId,
            'orderId' => $orderId,
            'amount' => $amount,
            'currency' => 'INR',
            'method' => $method,
            'utr' => $utr,
        ], JSON_UNESCAPED_SLASHES);
    }

    private function sign(string $raw): string
    {
        return 'sha256='.hash_hmac('sha256', $raw, self::SECRET);
    }

    private function postWebhook(string $raw, ?string $signature, ?string $deliveryId, string $path = '/api/netcell-pg-webhook')
    {
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ];
        if ($signature !== null) {
            $server['HTTP_X_GATEWAY_SIGNATURE'] = $signature;
        }
        if ($deliveryId !== null) {
            $server['HTTP_X_GATEWAY_DELIVERY_ID'] = $deliveryId;
        }

        return $this->call('POST', $path, [], [], [], $server, $raw);
    }
}
