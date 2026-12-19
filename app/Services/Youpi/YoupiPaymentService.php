<?php

namespace App\Services\Youpi;

use App\Services\SystemSettingService;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class YoupiPaymentService
{
    private const PAID_EVENTS = ['SUCCESS', 'RECONCILED', 'OBSERVED_SUCCESS'];

    /** Concurrent UPI slots add ₹1–₹4. Accept that window, and nothing above ₹10. */
    private const MAX_UPI_AMOUNT_OFFSET = 10.0;

    /** Five collect amounts can be open for one pack: the pack, then +₹1 through +₹4. */
    private const UPI_SLOT_COUNT = 5;

    private const QUICK_PACKS = [1000, 2000, 5000, 10000];

    private const CLOSED_EVENTS = ['FAILED', 'EXPIRED', 'CANCELLED'];

    public function __construct(private YoupiClient $client)
    {
    }

    /**
     * @return array{http: int, body: array<string, mixed>}
     */
    public function createForUser(object $user, mixed $amountInput): array
    {
        if (! YoupiClient::configured()) {
            return $this->error(503, 'NETCELL-PG is not configured. Set the merchant id and merchant key on the server.');
        }
        if (! Schema::hasTable('youpi_payments')) {
            return $this->error(503, 'Add money is not ready yet. Payment setup is still pending.');
        }

        $stopped = SystemSettingService::blockedMessage();
        if ($stopped) {
            return $this->error(423, $stopped);
        }

        $amount = $this->parseAmount($amountInput);
        if ($amount === null) {
            return $this->error(422, 'Enter a valid amount.');
        }

        $min = max(1, (float) SystemSettingService::get('min_add_money', 1));
        $max = (float) SystemSettingService::get('max_fund_transfer', 50000);
        if ($max <= 0) {
            $max = 50000;
        }
        if ($amount < $min || $amount > $max) {
            return $this->error(422, 'Amount must be between '.$this->money($min).' and '.$this->money($max).'.');
        }

        $phone = $this->phone(data_get($user, 'mobile_number'));
        if ($phone === null) {
            return $this->error(422, 'A 10-digit mobile number is required on the profile.');
        }
        $name = $this->customerName($user);
        $email = $this->customerEmail($user);

        $reserved = $this->reserveOrder((int) $user->id, $amount, $name, $phone);
        if (isset($reserved['error'])) {
            return $reserved['error'];
        }
        $orderId = $reserved['orderId'];
        $payable = $reserved['payable'];
        $customer = [
            'name' => $name,
            'phone' => $phone,
            'phoneNumber' => $phone,
        ];
        if ($email !== '') {
            $customer['email'] = $email;
        }
        $payload = [
            'orderId' => $orderId,
            'amount' => $this->money($payable),
            'currency' => 'INR',
            'skipCustomerAuth' => true,
            'customerName' => $name,
            'customerPhone' => $phone,
            'customer' => $customer,
            'metadata' => ['source' => 'netcellpay', 'gateway' => 'NETCELL-PG'],
        ];

        $remote = $this->client->createPayment($payload, $orderId);
        if (! $remote['ok']) {
            $this->markLocal($orderId, 'FAILED');

            return $this->error(502, $remote['message']);
        }

        $paymentId = trim((string) ($remote['json']['paymentId'] ?? ''));
        if (! preg_match('/^[A-Za-z0-9_-]{8,80}$/', $paymentId)) {
            $this->markLocal($orderId, 'FAILED');

            return $this->error(502, 'Payment gateway returned an unexpected payment id.');
        }

        $gatewayAmount = $this->gatewayAmountValue($remote['json']);
        if ($gatewayAmount !== null) {
            $slot = $this->slotPayable($gatewayAmount, $amount);
            if ($slot === null) {
                $this->markLocal($orderId, 'FAILED');

                return $this->error(502, 'Payment gateway returned a different amount.');
            }
            if ($slot + 0.001 >= $payable) {
                $payable = $slot;
            }
        }

        $checkoutUrl = $this->safeCheckoutUrl($remote['json']['checkoutUrl'] ?? null);
        if ($checkoutUrl === null) {
            $checkoutUrl = rtrim((string) config('youpi.base_url'), '/').'/checkout/'.$paymentId;
        }
        $status = strtoupper(trim((string) ($remote['json']['status'] ?? 'INITIATED')));
        if (! in_array($status, ['INITIATED', 'ACTIVE', 'QUEUED', 'PROCESSING'], true)) {
            $status = 'INITIATED';
        }

        $this->ensurePaymentAmountColumns();
        $orderUpdate = [
            'payment_id' => $paymentId,
            'checkout_url' => $checkoutUrl,
            'status' => $status,
            'updated_at' => Carbon::now(),
        ];
        if (Schema::hasColumn('youpi_payments', 'payable_amount')) {
            $orderUpdate['payable_amount'] = $this->money($payable);
        }
        DB::table('youpi_payments')->where('order_id', $orderId)->update($orderUpdate);

        return [
            'http' => 201,
            'body' => [
                'type' => 'success',
                'paymentId' => $paymentId,
                'checkoutUrl' => $checkoutUrl,
                'orderId' => $orderId,
                'amount' => (float) $this->money($amount),
                'payableAmount' => (float) $this->money($payable),
                'status' => $status,
            ],
        ];
    }

    /**
     * Shape used by the retailer app add-money calls. pay_url is what those screens already open.
     *
     * @return array{http: int, body: array<string, mixed>}
     */
    public function appCheckout(object $user, mixed $amountInput): array
    {
        $result = $this->createForUser($user, $amountInput);
        if (($result['body']['type'] ?? '') !== 'success') {
            return [
                'http' => $result['http'],
                'body' => [
                    'type' => 'error',
                    'message' => $result['body']['message'] ?? 'Unable to start UPI payment.',
                ],
            ];
        }

        $body = $result['body'];

        return [
            'http' => 200,
            'body' => [
                'type' => 'success',
                'pay_url' => $body['checkoutUrl'],
                'checkoutUrl' => $body['checkoutUrl'],
                'paymentId' => $body['paymentId'],
                'upi_url' => $body['checkoutUrl'],
                'order_id' => $body['orderId'],
                'orderId' => $body['orderId'],
                'amount' => $body['amount'],
                'payableAmount' => $body['payableAmount'] ?? $body['amount'],
                'status' => $body['status'],
                'message' => ((float) ($body['payableAmount'] ?? $body['amount']) > (float) $body['amount'])
                    ? 'Pay ₹'.$this->money($body['payableAmount']).' in UPI. Wallet will be credited ₹'.$this->money($body['payableAmount']).'.'
                    : 'Complete the UPI payment. Wallet is credited after the bank confirms it.',
            ],
        ];
    }

    /**
     * Status shape the retailer app already reads from add-money-status.
     *
     * @return array<string, mixed>|null
     */
    public function appOrderStatus(string $orderId): ?array
    {
        $orderId = trim($orderId);
        if ($orderId === '' || ! Schema::hasTable('youpi_payments')) {
            return null;
        }

        $order = DB::table('youpi_payments')->where('order_id', $orderId)->first();
        if (! $order) {
            return null;
        }

        if ($order->status !== 'PAID' && trim((string) ($order->payment_id ?? '')) !== '') {
            try {
                $this->syncStatus((int) $order->user_id, (string) $order->payment_id);
            } catch (\Throwable $e) {
                Log::error('youpi app status sync failed', ['order' => $orderId]);
            }
            $order = DB::table('youpi_payments')->where('id', $order->id)->first() ?: $order;
        }

        if ($order->status === 'PAID') {
            return [
                'status' => 'Success',
                'type' => 'success',
                'message' => 'Payment successful. Wallet has been credited.',
                'amount' => $this->creditedAmount($order),
                'order_id' => (string) $order->order_id,
                'transaction_number' => (string) ($order->utr ?? ''),
            ];
        }

        if (in_array($order->status, self::CLOSED_EVENTS, true)) {
            return [
                'status' => 'Failed',
                'type' => 'success',
                'message' => 'transaction is failed.',
            ];
        }

        return [
            'status' => 'Pending',
            'type' => 'success',
            'message' => 'Waiting for the payment company to confirm this payment.',
        ];
    }

    /**
     * Raw body must already be the exact bytes used for the signature.
     *
     * @return array{http: int, body: array<string, mixed>}
     */
    public function handleWebhook(string $rawBody, ?string $signature, ?string $deliveryId): array
    {
        if (! YoupiWebhookVerifier::matches($rawBody, $signature, (string) config('youpi.webhook_secret'))) {
            return ['http' => 401, 'body' => ['message' => 'Invalid signature']];
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            return ['http' => 400, 'body' => ['message' => 'Invalid JSON']];
        }

        $orderId = trim((string) ($payload['orderId'] ?? ''));
        $event = strtoupper(trim((string) ($payload['event'] ?? '')));
        if ($orderId === '' || $event === '') {
            return ['http' => 400, 'body' => ['message' => 'Missing order or event']];
        }

        $deliveryId = $this->deliveryId($deliveryId);

        try {
            $result = DB::transaction(function () use ($payload, $orderId, $event, $deliveryId) {
                $order = DB::table('youpi_payments')->where('order_id', $orderId)->lockForUpdate()->first();
                if ($deliveryId !== '' && $this->deliveryExists($deliveryId)) {
                    return 'duplicate';
                }
                if (! $order) {
                    $this->insertDelivery($deliveryId, $orderId, $event);

                    return 'ignored';
                }

                return $this->applyOutcome($order, [
                    'event' => $event,
                    'method' => strtoupper(trim((string) ($payload['method'] ?? ''))),
                    'amount' => $payload['amount'] ?? null,
                    'currency' => strtoupper(trim((string) ($payload['currency'] ?? 'INR'))),
                    'utr' => trim((string) ($payload['utr'] ?? '')),
                    'paymentId' => trim((string) ($payload['paymentId'] ?? '')),
                    'deliveryId' => $deliveryId,
                ]);
            });
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? '') === '23000') {
                return ['http' => 200, 'body' => ['received' => true, 'duplicate' => true]];
            }
            Log::error('youpi webhook failed', ['order' => $orderId]);

            return ['http' => 500, 'body' => ['message' => 'Unable to record payment']];
        } catch (\Throwable $e) {
            Log::error('youpi webhook failed', ['order' => $orderId, 'error' => $e->getMessage()]);

            return ['http' => 500, 'body' => ['message' => 'Unable to record payment']];
        }

        if ($result === 'paid') {
            $this->notifyWalletCredit($orderId);
        }

        return [
            'http' => 200,
            'body' => [
                'received' => true,
                'duplicate' => $result === 'duplicate',
                'status' => $result === 'paid' ? 'PAID' : $result,
            ],
        ];
    }

    /**
     * Server-side status check. Credits only when the gateway itself says UPI is paid.
     *
     * @return array{http: int, body: array<string, mixed>}
     */
    public function syncRecentForUser(int $userId): void
    {
        if ($userId <= 0 || ! YoupiClient::configured() || ! Schema::hasTable('youpi_payments')) {
            return;
        }

        $paymentIds = DB::table('youpi_payments')
            ->where('user_id', $userId)
            ->whereNotNull('payment_id')
            ->where('payment_id', '!=', '')
            ->whereNotIn('status', array_merge(['PAID'], self::CLOSED_EVENTS))
            ->where('created_at', '>=', Carbon::now()->subHours(6))
            ->orderByDesc('id')
            ->limit(3)
            ->pluck('payment_id');

        foreach ($paymentIds as $paymentId) {
            try {
                $this->syncStatus($userId, (string) $paymentId);
            } catch (\Throwable $e) {
                Log::warning('youpi recent sync skipped', ['payment' => (string) $paymentId]);
            }
        }
    }

    public function syncStatus(int $userId, string $paymentId): array
    {
        if (! preg_match('/^[A-Za-z0-9_-]{8,80}$/', $paymentId)) {
            return $this->error(422, 'Payment id is invalid.');
        }

        $order = DB::table('youpi_payments')
            ->where('payment_id', $paymentId)
            ->where('user_id', $userId)
            ->first();
        if (! $order) {
            return $this->error(404, 'Payment not found.');
        }
        if ($order->status === 'PAID') {
            return $this->statusBody($order);
        }

        $remote = $this->client->fetchPayment($paymentId);
        if (! $remote['ok']) {
            return $this->error(502, $remote['message'] !== '' ? $remote['message'] : 'Payment status could not be checked.');
        }

        $json = $remote['json'];
        try {
            DB::transaction(function () use ($order, $json) {
                $locked = DB::table('youpi_payments')->where('id', $order->id)->lockForUpdate()->first();
                if (! $locked) {
                    return;
                }
                $this->applyOutcome($locked, [
                    'event' => strtoupper(trim((string) ($json['status'] ?? ''))),
                    'method' => strtoupper(trim((string) ($json['method'] ?? ''))),
                    'amount' => $json['amount'] ?? null,
                    'currency' => strtoupper(trim((string) ($json['currency'] ?? 'INR'))),
                    'utr' => trim((string) ($json['utr'] ?? '')),
                    'paymentId' => trim((string) ($json['paymentId'] ?? $locked->payment_id)),
                    'deliveryId' => '',
                ]);
            });
        } catch (\Throwable $e) {
            Log::error('youpi status sync failed', ['payment' => $paymentId]);

            return $this->error(500, 'Payment status could not be saved.');
        }

        $fresh = DB::table('youpi_payments')->where('id', $order->id)->first();

        return $this->statusBody($fresh ?: $order);
    }

    /**
     * @param  array{event: string, method: string, amount: mixed, currency: string, utr: string, paymentId: string, deliveryId: string}  $outcome
     */
    private function applyOutcome(object $order, array $outcome): string
    {
        $event = $outcome['event'];
        $paidEvent = in_array($event, self::PAID_EVENTS, true);
        $utr = substr($outcome['utr'], 0, 64);

        if ($order->status === 'PAID') {
            if ($utr !== '' && ($order->utr === null || $order->utr === '')) {
                DB::table('youpi_payments')->where('id', $order->id)->update([
                    'utr' => $utr,
                    'updated_at' => Carbon::now(),
                ]);
            }
            $this->insertDelivery($outcome['deliveryId'], (string) $order->order_id, $event);

            return 'duplicate';
        }

        if ($paidEvent) {
            if ($outcome['method'] !== 'UPI' || $outcome['currency'] !== 'INR') {
                $this->insertDelivery($outcome['deliveryId'], (string) $order->order_id, $event);

                return 'ignored';
            }
            $paidAmount = $this->slotPayable($outcome['amount'], (float) $order->amount);
            if ($paidAmount === null) {
                Log::warning('youpi amount mismatch', ['order' => $order->order_id]);
                $this->insertDelivery($outcome['deliveryId'], (string) $order->order_id, $event);

                return 'ignored';
            }
            if (! $this->samePaymentId((string) ($order->payment_id ?? ''), $outcome['paymentId'])) {
                Log::warning('youpi payment id mismatch', ['order' => $order->order_id]);
                $this->insertDelivery($outcome['deliveryId'], (string) $order->order_id, $event);

                return 'ignored';
            }

            $now = Carbon::now();
            $paidUpdate = [
                'status' => 'PAID',
                'method' => 'UPI',
                'utr' => $utr !== '' ? $utr : $order->utr,
                'payment_id' => $outcome['paymentId'] !== '' ? $outcome['paymentId'] : $order->payment_id,
                'gateway_event' => substr($event, 0, 32),
                'paid_at' => $now,
                'updated_at' => $now,
            ];
            $this->ensurePaymentAmountColumns();
            if (Schema::hasColumn('youpi_payments', 'paid_amount')) {
                $paidUpdate['paid_amount'] = $this->money($paidAmount);
            }
            DB::table('youpi_payments')->where('id', $order->id)->update($paidUpdate);
            $this->creditWallet($order, $paidAmount);
            $this->insertDelivery($outcome['deliveryId'], (string) $order->order_id, $event);

            return 'paid';
        }

        if (in_array($event, self::CLOSED_EVENTS, true)) {
            DB::table('youpi_payments')->where('id', $order->id)->update([
                'status' => $event,
                'method' => $outcome['method'] !== '' ? substr($outcome['method'], 0, 16) : $order->method,
                'gateway_event' => substr($event, 0, 32),
                'updated_at' => Carbon::now(),
            ]);
        }

        $this->insertDelivery($outcome['deliveryId'], (string) $order->order_id, $event);

        return 'received';
    }

    private function creditedAmount(object $order): float
    {
        if (isset($order->paid_amount) && $order->paid_amount !== null && $order->paid_amount !== '') {
            return (float) $order->paid_amount;
        }

        return (float) $order->amount;
    }

    private function creditWallet(object $order, float $amount): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasTable('reports')) {
            return;
        }

        $userId = (int) $order->user_id;
        if ($userId <= 0) {
            return;
        }

        $already = DB::table('reports')
            ->where('order_id', $order->order_id)
            ->where('user_id', $userId)
            ->where('transaction_type', 'Upi Add Money')
            ->where('status', 'Success')
            ->lockForUpdate()
            ->exists();
        if ($already) {
            return;
        }

        $user = DB::table('users')->where('id', $userId)->lockForUpdate()->first();
        if (! $user) {
            return;
        }

        $opening = (float) $user->wallet_balance;
        $amount = (float) $this->money($amount);
        $closing = $opening + $amount;
        $now = Carbon::now();
        DB::table('reports')->insert([
            'user_id' => $userId,
            'credit_user_id' => 1,
            'debit_user_id' => 0,
            'amount' => $amount,
            'total_amount' => $amount,
            'fund_type' => 'Credit',
            'transaction_type' => 'Upi Add Money',
            'remark' => 'YouPI UPI add money',
            'order_id' => $order->order_id,
            'status' => 'Success',
            'opening_balance' => $opening,
            'closing_balance' => $closing,
            'transaction_date' => $now.':'.random_int(111, 999),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('users')->where('id', $userId)->update([
            'wallet_balance' => $closing,
        ]);
    }

    private function notifyWalletCredit(string $orderId): void
    {
        try {
            if (! Schema::hasTable('sms_templates') || ! Schema::hasTable('users')) {
                return;
            }
            $order = DB::table('youpi_payments')->where('order_id', $orderId)->first();
            if (! $order) {
                return;
            }
            $user = DB::table('users')->where('id', $order->user_id)->first();
            $template = DB::table('sms_templates')->where('slug', 'fund_receive')->first(['template_id', 'content', 'status']);
            if (! $user || ! $template || empty($template->content)) {
                return;
            }
            $content = str_replace(
                ['{NAME}', '{TYPE}', '{AMOUNT}', '{BY}', '{CURRENT_BALANCE}'],
                [
                    (string) ($user->first_name ?? ''),
                    'Credit',
                    (string) $this->creditedAmount($order),
                    'YouPI',
                    (string) ($user->wallet_balance ?? ''),
                ],
                (string) $template->content
            );
            \helpers::sendQueuedWhatsapp('fund_receive', $user->id, (string) ($user->mobile_number ?? ''), $content, $template);
        } catch (\Throwable $e) {
            Log::warning('youpi credit notice skipped', ['order' => $orderId]);
        }
    }

    /**
     * Amounts already shown on Add Money. Each button is the next free UPI slot for that pack.
     *
     * @return list<array{credit: int, payable: float}>
     */
    public function amountChoices(): array
    {
        $choices = [];
        foreach (self::QUICK_PACKS as $pack) {
            $offset = $this->nextFreeOffset((float) $pack);
            $choices[] = [
                'credit' => $pack,
                'payable' => (float) $pack + (float) ($offset ?? 0),
            ];
        }

        return $choices;
    }

    /**
     * @return array{orderId: string, payable: float}|array{error: array{http: int, body: array<string, mixed>}}
     */
    private function reserveOrder(int $userId, float $amount, string $name, string $phone): array
    {
        $assign = function () use ($userId, $amount, $name, $phone): array {
            $payable = $amount;
            if ($this->isQuickPack($amount)) {
                $offset = $this->nextFreeOffset($amount);
                if ($offset === null) {
                    return ['error' => $this->error(409, 'All UPI slots for this amount are busy. Try again in a minute.')];
                }
                $payable = $amount + $offset;
            }
            $orderId = $this->insertOrder($userId, $amount, $name, $phone, $payable);

            return ['orderId' => $orderId, 'payable' => $payable];
        };

        if (! $this->isQuickPack($amount)) {
            return $assign();
        }

        try {
            return Cache::lock('youpi-upi-slot-'.$this->money($amount), 8)->block(5, $assign);
        } catch (LockTimeoutException $e) {
            return ['error' => $this->error(409, 'All UPI slots for this amount are busy. Try again in a minute.')];
        }
    }

    private function isQuickPack(float $amount): bool
    {
        return in_array((int) round($amount), self::QUICK_PACKS, true);
    }

    private function nextFreeOffset(float $amount): ?int
    {
        $used = [];
        if (Schema::hasTable('youpi_payments')) {
            $columns = ['amount'];
            if (Schema::hasColumn('youpi_payments', 'payable_amount')) {
                $columns[] = 'payable_amount';
            }
            $rows = DB::table('youpi_payments')
                ->whereIn('status', ['INITIATED', 'ACTIVE', 'QUEUED', 'PROCESSING'])
                ->where('created_at', '>=', Carbon::now()->subMinutes(15))
                ->get($columns);
            foreach ($rows as $row) {
                if (abs((float) $row->amount - $amount) > 0.001) {
                    continue;
                }
                $collect = isset($row->payable_amount) && $row->payable_amount !== null && $row->payable_amount !== ''
                    ? (float) $row->payable_amount
                    : (float) $row->amount;
                $offset = (int) round($collect - $amount);
                if ($offset >= 0 && $offset < self::UPI_SLOT_COUNT) {
                    $used[$offset] = true;
                }
            }
        }

        for ($offset = 0; $offset < self::UPI_SLOT_COUNT; $offset++) {
            if (! isset($used[$offset])) {
                return $offset;
            }
        }

        return null;
    }

    private function insertOrder(int $userId, float $amount, string $name, string $phone, ?float $payable = null): string
    {
        $this->ensurePaymentAmountColumns();
        $now = Carbon::now();
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $orderId = 'YP'.Carbon::now()->format('YmdHis').random_int(10000, 99999);
            try {
                $row = [
                    'user_id' => $userId,
                    'order_id' => $orderId,
                    'amount' => $this->money($amount),
                    'currency' => 'INR',
                    'status' => 'INITIATED',
                    'customer_name' => $name,
                    'customer_phone' => $phone,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if ($payable !== null && Schema::hasColumn('youpi_payments', 'payable_amount')) {
                    $row['payable_amount'] = $this->money($payable);
                }
                DB::table('youpi_payments')->insert($row);

                return $orderId;
            } catch (QueryException $e) {
                if (($e->errorInfo[0] ?? '') !== '23000') {
                    throw $e;
                }
            }
        }

        throw new \RuntimeException('Could not allocate a YouPI order id.');
    }

    private function markLocal(string $orderId, string $status): void
    {
        DB::table('youpi_payments')->where('order_id', $orderId)->where('status', '!=', 'PAID')->update([
            'status' => $status,
            'updated_at' => Carbon::now(),
        ]);
    }

    private function deliveryExists(string $deliveryId): bool
    {
        return DB::table('youpi_webhook_deliveries')->where('delivery_id', $deliveryId)->exists();
    }

    private function insertDelivery(string $deliveryId, string $orderId, string $event): void
    {
        if ($deliveryId === '') {
            return;
        }
        DB::table('youpi_webhook_deliveries')->insert([
            'delivery_id' => $deliveryId,
            'order_id' => substr($orderId, 0, 64),
            'event' => substr($event, 0, 32),
            'created_at' => Carbon::now(),
        ]);
    }

    private function deliveryId(?string $deliveryId): string
    {
        $deliveryId = trim((string) $deliveryId);
        if ($deliveryId === '') {
            return '';
        }
        if (strlen($deliveryId) > 128) {
            return hash('sha256', $deliveryId);
        }

        return $deliveryId;
    }

    private function samePaymentId(string $stored, string $incoming): bool
    {
        if ($stored === '' || $incoming === '') {
            return true;
        }
        if (strlen($stored) !== strlen($incoming)) {
            return false;
        }

        return hash_equals($stored, $incoming);
    }

    private function safeCheckoutUrl(mixed $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }
        $parts = parse_url($url);
        $baseHost = parse_url((string) config('youpi.base_url'), PHP_URL_HOST);
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || empty($baseHost)) {
            return null;
        }
        if (strcasecmp((string) $parts['host'], (string) $baseHost) !== 0) {
            return null;
        }

        return $url;
    }

    private function parseAmount(mixed $amount): ?float
    {
        $raw = trim((string) $amount);
        if (! preg_match('/^\d+(\.\d{1,2})?$/', $raw)) {
            return null;
        }
        $value = round((float) $raw, 2);
        if ($value <= 0) {
            return null;
        }

        return $value;
    }

    private function money(mixed $amount): string
    {
        return number_format(round((float) $amount, 2), 2, '.', '');
    }

    /**
     * A concurrent UPI slot may collect the order amount plus ₹1 to ₹4.
     * The wallet is still credited the original order amount.
     */
    private function upiAmountAccepted(mixed $paid, mixed $expected): bool
    {
        if ($paid === null || $paid === '') {
            return false;
        }
        $paidCents = (int) round(((float) $paid) * 100);
        $expectedCents = (int) round(((float) $expected) * 100);
        $maxCents = $expectedCents + (int) round(self::MAX_UPI_AMOUNT_OFFSET * 100);

        return $paidCents >= $expectedCents && $paidCents <= $maxCents;
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function gatewayAmountValue(array $json): mixed
    {
        foreach (['amount', 'payableAmount', 'payAmount', 'upiAmount', 'collectAmount'] as $key) {
            if (array_key_exists($key, $json) && $json[$key] !== null && $json[$key] !== '') {
                return $json[$key];
            }
        }

        return null;
    }

    private function slotPayable(mixed $raw, float $expected): ?float
    {
        $value = $this->numericAmount($raw);
        if ($value === null) {
            return null;
        }
        if ($this->upiAmountAccepted($value, $expected)) {
            return (float) $this->money($value);
        }
        $fromPaise = round($value / 100, 2);
        if ($value >= 100 && $this->upiAmountAccepted($fromPaise, $expected)) {
            return (float) $this->money($fromPaise);
        }

        return null;
    }

    private function numericAmount(mixed $raw): ?float
    {
        if (is_array($raw)) {
            foreach (['amount', 'value', 'payableAmount', 'payable'] as $key) {
                if (array_key_exists($key, $raw)) {
                    return $this->numericAmount($raw[$key]);
                }
            }

            return null;
        }
        $text = str_replace([',', '₹', ' '], '', trim((string) $raw));
        if (! preg_match('/^\d+(\.\d+)?$/', $text)) {
            return null;
        }
        $value = round((float) $text, 2);

        return $value > 0 ? $value : null;
    }

    private function ensurePaymentAmountColumns(): void
    {
        try {
            if (! Schema::hasTable('youpi_payments')) {
                return;
            }
            $missingPaid = ! Schema::hasColumn('youpi_payments', 'paid_amount');
            $missingPayable = ! Schema::hasColumn('youpi_payments', 'payable_amount');
            if (! $missingPaid && ! $missingPayable) {
                return;
            }
            Schema::table('youpi_payments', function ($table) use ($missingPaid, $missingPayable) {
                if ($missingPaid) {
                    $table->decimal('paid_amount', 12, 2)->nullable();
                }
                if ($missingPayable) {
                    $table->decimal('payable_amount', 12, 2)->nullable();
                }
            });
        } catch (\Throwable $e) {
        }
    }

    private function phone(mixed $mobile): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $mobile) ?? '';
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }
        if (! preg_match('/^[6-9]\d{9}$/', $digits)) {
            return null;
        }

        return $digits;
    }

    private function customerName(object $user): string
    {
        $name = trim((string) data_get($user, 'first_name', ''));
        $last = trim((string) data_get($user, 'last_name', ''));
        if ($last !== '') {
            $name = trim($name.' '.$last);
        }
        if ($name === '') {
            $name = trim((string) data_get($user, 'outlet_name', ''));
        }
        if ($name === '') {
            $name = 'Customer';
        }

        return substr($name, 0, 80);
    }

    private function customerEmail(object $user): string
    {
        $email = trim((string) data_get($user, 'email', ''));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return '';
        }

        return substr($email, 0, 120);
    }

    /**
     * @return array{http: int, body: array<string, mixed>}
     */
    private function statusBody(object $order): array
    {
        return [
            'http' => 200,
            'body' => [
                'type' => 'success',
                'paymentId' => $order->payment_id,
                'orderId' => $order->order_id,
                'amount' => $order->status === 'PAID' ? $this->creditedAmount($order) : (float) $order->amount,
                'status' => $order->status,
                'utr' => $order->utr,
            ],
        ];
    }

    /**
     * @return array{http: int, body: array<string, mixed>}
     */
    private function error(int $http, string $message): array
    {
        return [
            'http' => $http,
            'body' => [
                'type' => 'error',
                'message' => $message,
            ],
        ];
    }
}
