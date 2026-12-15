<?php

namespace App\Services\Youpi;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class YoupiClient
{
    public static function configured(): bool
    {
        return trim((string) config('youpi.merchant_id')) !== ''
            && trim((string) config('youpi.merchant_key')) !== '';
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{ok: bool, status: int, json: array<string, mixed>, message: string}
     */
    public function createPayment(array $payload, string $idempotencyKey): array
    {
        return $this->send('POST', '/api/v1/payments', $payload, $idempotencyKey);
    }

    /**
     * @return array{ok: bool, status: int, json: array<string, mixed>, message: string}
     */
    public function fetchPayment(string $paymentId): array
    {
        return $this->send('GET', '/api/v1/payments/'.rawurlencode($paymentId));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{ok: bool, status: int, json: array<string, mixed>, message: string}
     */
    private function send(string $method, string $path, array $payload = [], ?string $idempotencyKey = null): array
    {
        $headers = [
            'Accept' => 'application/json',
            'X-Merchant-Id' => (string) config('youpi.merchant_id'),
            'X-Merchant-Key' => (string) config('youpi.merchant_key'),
        ];
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        try {
            $pending = Http::withHeaders($headers)
                ->acceptJson()
                ->asJson()
                ->connectTimeout(10)
                ->timeout(20);
            $url = rtrim((string) config('youpi.base_url'), '/').$path;
            $response = $method === 'GET'
                ? $pending->get($url)
                : $pending->post($url, $payload);
        } catch (\Throwable $e) {
            Log::warning('youpi gateway unreachable', ['path' => $path]);

            return [
                'ok' => false,
                'status' => 0,
                'json' => [],
                'message' => 'Payment gateway is unreachable. Try again.',
            ];
        }

        $json = $response->json();
        if (! is_array($json)) {
            $json = [];
        }

        if (! in_array($response->status(), [200, 201], true)) {
            Log::warning('youpi gateway rejected request', [
                'path' => $path,
                'status' => $response->status(),
            ]);

            return [
                'ok' => false,
                'status' => $response->status(),
                'json' => $json,
                'message' => $this->gatewayMessage($response->status(), $json),
            ];
        }

        return [
            'ok' => true,
            'status' => $response->status(),
            'json' => $json,
            'message' => '',
        ];
    }

    private function gatewayMessage(int $status, array $json): string
    {
        $gateway = trim((string) ($json['error'] ?? ''));
        if ($gateway !== '' && strlen($gateway) <= 180 && ! preg_match('/mk_(live|test)_|whsec_/i', $gateway)) {
            return $gateway;
        }

        return $this->publicError($status);
    }

    private function publicError(int $status): string
    {
        if ($status === 409) {
            return 'A payment is already open. Close it and try again.';
        }
        if ($status === 403) {
            return 'The payment gateway blocked this payment.';
        }
        if ($status === 400) {
            return 'The payment gateway rejected the amount or customer details.';
        }

        return 'Payment could not be started. Try again.';
    }
}
