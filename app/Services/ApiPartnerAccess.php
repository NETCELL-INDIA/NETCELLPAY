<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ApiPartnerAccess
{
    public static function ensureColumns(): void
    {
        static $ready = false;
        if ($ready) {
            return;
        }
        try {
            if (! Schema::hasColumn('users', 'api_secret_hash')) {
                DB::statement('ALTER TABLE `users` ADD COLUMN `api_secret_hash` VARCHAR(64) NULL');
            }
            if (! Schema::hasColumn('users', 'api_enabled')) {
                DB::statement('ALTER TABLE `users` ADD COLUMN `api_enabled` TINYINT NOT NULL DEFAULT 1');
            }
            if (! Schema::hasColumn('users', 'api_mode')) {
                DB::statement("ALTER TABLE `users` ADD COLUMN `api_mode` VARCHAR(20) NOT NULL DEFAULT 'production'");
            }
            if (! Schema::hasTable('api_request_logs')) {
                Schema::create('api_request_logs', function ($table) {
                    $table->id();
                    $table->unsignedBigInteger('user_id')->index();
                    $table->string('endpoint', 80);
                    $table->string('ip_address', 64);
                    $table->string('result', 20);
                    $table->string('message', 160);
                    $table->timestamp('created_at')->nullable()->index();
                });
            }
            $ready = true;
        } catch (\Throwable $e) {
        }
    }

    public static function enabled(object $user): bool
    {
        if (! isset($user->api_enabled)) {
            return true;
        }

        return (int) $user->api_enabled === 1;
    }

    public static function sandbox(object $user): bool
    {
        return isset($user->api_mode) && (string) $user->api_mode === 'sandbox';
    }

    public static function secretRequired(object $user): bool
    {
        return isset($user->api_secret_hash) && trim((string) $user->api_secret_hash) !== '';
    }

    public static function secretMatches(object $user, string $given): bool
    {
        $hash = trim((string) ($user->api_secret_hash ?? ''));
        if ($hash === '' || $given === '') {
            return false;
        }

        return hash_equals($hash, hash('sha256', $given));
    }

    public static function endpoint(Request $post): string
    {
        $path = trim((string) $post->path(), '/');
        $part = $path === '' ? 'api' : basename(str_replace('\\', '/', $path));

        return mb_substr($part, 0, 80);
    }

    public static function log(int $userId, string $endpoint, string $ip, string $result, string $message): void
    {
        if ($userId <= 0) {
            return;
        }
        try {
            self::ensureColumns();
            if (! Schema::hasTable('api_request_logs')) {
                return;
            }
            DB::table('api_request_logs')->insert([
                'user_id' => $userId,
                'endpoint' => mb_substr($endpoint, 0, 80),
                'ip_address' => mb_substr($ip, 0, 64),
                'result' => mb_substr($result, 0, 20),
                'message' => mb_substr($message, 0, 160),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
        }
    }

    public static function recentLogs(int $userId)
    {
        try {
            self::ensureColumns();
            if (! Schema::hasTable('api_request_logs')) {
                return collect();
            }

            return DB::table('api_request_logs')
                ->where('user_id', $userId)
                ->orderByDesc('id')
                ->limit(50)
                ->get(['endpoint', 'ip_address', 'result', 'message', 'created_at']);
        } catch (\Throwable $e) {
            return collect();
        }
    }

    public static function status(object $user): array
    {
        self::ensureColumns();
        $ip = trim((string) ($user->ip_address ?? ''));
        $ipOpen = ($ip === '' || in_array($ip, ['0.0.0.0', '1.1.1.1'], true));
        $last = null;
        try {
            if (Schema::hasTable('api_request_logs')) {
                $last = DB::table('api_request_logs')->where('user_id', (int) $user->id)->orderByDesc('id')->first(['result', 'endpoint', 'created_at']);
            }
        } catch (\Throwable $e) {
        }

        return [
            'key' => trim((string) ($user->api_key ?? '')) !== '',
            'secret' => self::secretRequired($user),
            'enabled' => self::enabled($user),
            'mode' => self::sandbox($user) ? 'sandbox' : 'production',
            'ip_ready' => ! $ipOpen,
            'callback' => trim((string) ($user->callback_url ?? '')) !== '',
            'last' => $last,
        ];
    }

    public static function sandboxResponse(Request $post, object $user)
    {
        $endpoint = strtolower(self::endpoint($post));
        $balance = round((float) ($user->wallet_balance ?? 0), 2);
        $missing = self::missingSandboxFields($endpoint, $post);
        if ($missing !== '') {
            self::log((int) $user->id, $endpoint, (string) \helpers::getIp(), 'sandbox', 'missing '.$missing);

            return response()->json([
                'type' => 'error',
                'mode' => 'sandbox',
                'message' => $missing.' is required',
            ]);
        }

        self::log((int) $user->id, $endpoint, (string) \helpers::getIp(), 'sandbox', 'test only, wallet not debited');
        $requestOrderId = (string) $post->input('request_order_id', '');
        $orderId = 'SBX'.now()->format('YmdHis').(int) $user->id;

        if (str_contains($endpoint, 'balance')) {
            return response()->json([
                'type' => 'success',
                'mode' => 'sandbox',
                'message' => 'Sandbox balance. Wallet was not changed.',
                'balance' => $balance,
            ]);
        }

        if (str_contains($endpoint, 'status')) {
            return response()->json([
                'type' => 'success',
                'mode' => 'sandbox',
                'message' => 'Sandbox status. No live recharge was read.',
                'balance' => $balance,
                'data' => [
                    'order_id' => $orderId,
                    'request_order_id' => $requestOrderId,
                    'status' => 'Success',
                    'number' => (string) $post->input('number', ''),
                    'amount' => (string) $post->input('amount', '0'),
                    'operator_id' => 'SANDBOX',
                ],
            ]);
        }

        if (str_contains($endpoint, 'complaint')) {
            return response()->json([
                'type' => 'success',
                'mode' => 'sandbox',
                'message' => 'Sandbox complaint. No complaint was opened.',
                'order_id' => (string) $post->input('order_id', ''),
            ]);
        }

        if (str_contains($endpoint, 'fetch')) {
            return response()->json([
                'type' => 'success',
                'mode' => 'sandbox',
                'message' => 'Sandbox bill fetch. No biller was contacted.',
                'number' => (string) $post->input('number', ''),
                'amount' => '100.00',
                'customer_name' => 'SANDBOX',
            ]);
        }

        return response()->json([
            'number' => (string) $post->input('number', ''),
            'status' => 'Success',
            'amount' => $post->input('amount'),
            'order_id' => $orderId,
            'request_order_id' => $requestOrderId,
            'operator_id' => 'SANDBOX',
            'type' => 'success',
            'mode' => 'sandbox',
            'remark' => 'Sandbox test only. Wallet was not debited and no recharge was sent.',
            'message' => 'Sandbox test only. Wallet was not debited and no recharge was sent.',
            'commission' => 0,
            'balance' => $balance,
        ]);
    }

    private static function missingSandboxFields(string $endpoint, Request $post): string
    {
        $need = ['api_key'];
        if (str_contains($endpoint, 'balance')) {
            $need = ['api_key'];
        } elseif (str_contains($endpoint, 'status')) {
            $need = ['request_order_id'];
        } elseif (str_contains($endpoint, 'complaint')) {
            $need = ['order_id', 'subject'];
        } elseif (str_contains($endpoint, 'fetch')) {
            $need = ['provider_id', 'service_id', 'number'];
        } elseif (str_contains($endpoint, 'recharge') || str_contains($endpoint, 'pay')) {
            $need = ['number', 'amount', 'provider_id', 'service_id', 'request_order_id'];
        }
        foreach ($need as $field) {
            if (trim((string) $post->input($field, '')) === '') {
                return $field;
            }
        }
        if (in_array('amount', $need, true) && (float) $post->input('amount') <= 0) {
            return 'amount';
        }

        return '';
    }
}
