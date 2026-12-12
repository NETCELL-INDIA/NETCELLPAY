<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;

class AccountSecurity
{
    public static function ensure(): void
    {
        static $ready = false;
        if ($ready) {
            return;
        }
        try {
            if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'two_factor_enabled')) {
                DB::statement('ALTER TABLE `users` ADD COLUMN `two_factor_enabled` TINYINT NOT NULL DEFAULT 0');
            }
            if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'two_factor_secret')) {
                DB::statement('ALTER TABLE `users` ADD COLUMN `two_factor_secret` TEXT NULL');
            }
            if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'two_factor_pending')) {
                DB::statement('ALTER TABLE `users` ADD COLUMN `two_factor_pending` TEXT NULL');
            }
            if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'two_factor_recovery')) {
                DB::statement('ALTER TABLE `users` ADD COLUMN `two_factor_recovery` TEXT NULL');
            }
            if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'api_rate_per_minute')) {
                DB::statement('ALTER TABLE `users` ADD COLUMN `api_rate_per_minute` SMALLINT NULL');
            }
            if (! Schema::hasTable('security_alerts')) {
                Schema::create('security_alerts', function ($table) {
                    $table->id();
                    $table->unsignedBigInteger('user_id')->index();
                    $table->string('ip_address', 64);
                    $table->string('previous_ip', 64)->nullable();
                    $table->string('message', 180);
                    $table->timestamp('created_at')->nullable()->index();
                });
            }
            $ready = true;
        } catch (\Throwable $e) {
        }
    }

    public static function loginBlock(object $user, $request): ?array
    {
        $enabled = false;
        try {
            self::ensure();
            if (! Schema::hasColumn('users', 'two_factor_enabled')) {
                return null;
            }
            $enabled = (int) DB::table('users')->where('id', $user->id)->value('two_factor_enabled') === 1;
        } catch (\Throwable $e) {
            return null;
        }
        if (! $enabled) {
            return null;
        }
        $code = trim((string) $request->input('totp', $request->input('two_factor_code', '')));
        try {
            if (self::acceptCode((int) $user->id, $code)) {
                return null;
            }
        } catch (\Throwable $e) {
        }

        return [
            'type' => 'two_factor',
            'message' => 'Two-factor code is required.',
        ];
    }

    public static function begin(object $user): array
    {
        self::ensure();
        if ((int) DB::table('users')->where('id', $user->id)->value('two_factor_enabled') === 1) {
            return ['ok' => false, 'message' => 'Two-factor is already on. Turn it off with a code before starting again.'];
        }
        $secret = self::randomSecret();
        DB::table('users')->where('id', $user->id)->update([
            'two_factor_pending' => Crypt::encryptString($secret),
            'updated_at' => now(),
        ]);
        $label = rawurlencode((string) ($user->mobile_number ?: 'user'));

        return [
            'ok' => true,
            'secret' => $secret,
            'otpauth' => 'otpauth://totp/NETCELL%20PAY:'.$label.'?secret='.$secret.'&issuer=NETCELL%20PAY&digits=6&period=30',
        ];
    }

    public static function confirm(object $user, string $code): array
    {
        self::ensure();
        $row = DB::table('users')->where('id', $user->id)->first(['two_factor_enabled', 'two_factor_pending']);
        if (! $row) {
            return ['ok' => false, 'message' => 'The authenticator code did not match. Two-factor is still off.'];
        }
        if ((int) $row->two_factor_enabled === 1) {
            return ['ok' => false, 'message' => 'Two-factor is already on.'];
        }
        $pending = self::decrypt((string) ($row->two_factor_pending ?? ''));
        if ($pending === '' || ! self::verifyTotp($pending, $code)) {
            return ['ok' => false, 'message' => 'The authenticator code did not match. Two-factor is still off.'];
        }
        $codes = [];
        $hashes = [];
        for ($i = 0; $i < 8; $i++) {
            $plain = strtoupper(bin2hex(random_bytes(4)));
            $codes[] = $plain;
            $hashes[] = hash('sha256', $plain);
        }
        DB::table('users')->where('id', $user->id)->update([
            'two_factor_secret' => Crypt::encryptString($pending),
            'two_factor_pending' => null,
            'two_factor_recovery' => json_encode($hashes),
            'two_factor_enabled' => 1,
            'updated_at' => now(),
        ]);

        return ['ok' => true, 'message' => 'Two-factor is on. Save these backup codes. Each code works once.', 'codes' => $codes];
    }

    public static function disable(object $user, string $code): bool
    {
        self::ensure();
        if (! self::acceptCode((int) $user->id, $code)) {
            return false;
        }
        DB::table('users')->where('id', $user->id)->update([
            'two_factor_enabled' => 0,
            'two_factor_secret' => null,
            'two_factor_pending' => null,
            'two_factor_recovery' => null,
            'updated_at' => now(),
        ]);

        return true;
    }

    public static function noteIpChange(int $userId, string $ip): void
    {
        try {
            self::ensure();
            if ($userId <= 0 || $ip === '' || ! Schema::hasTable('login_histories') || ! Schema::hasTable('security_alerts')) {
                return;
            }
            $ips = DB::table('login_histories')->where('user_id', $userId)->orderByDesc('id')->limit(2)->pluck('ip_address');
            if ($ips->count() < 2) {
                return;
            }
            $current = (string) $ips[0];
            $previous = (string) $ips[1];
            if ($current === '' || $previous === '' || $current === $previous) {
                return;
            }
            DB::table('security_alerts')->insert([
                'user_id' => $userId,
                'ip_address' => mb_substr($current, 0, 64),
                'previous_ip' => mb_substr($previous, 0, 64),
                'message' => 'Login from a new IP address.',
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
        }
    }

    public static function apiRateBlock(object $user): ?array
    {
        $limit = (int) ($user->api_rate_per_minute ?? 0);
        if ($limit < 10 || $limit > 60) {
            return null;
        }
        $key = 'api-partner-user-'.(int) $user->id;
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            return [
                'type' => 'error',
                'message' => 'Too many API requests. Try again in a minute.',
            ];
        }
        RateLimiter::hit($key, 60);

        return null;
    }

    public static function verifyTotp(string $secret, string $code): bool
    {
        $code = preg_replace('/\D/', '', $code) ?? '';
        if (strlen($code) !== 6) {
            return false;
        }
        $now = time();
        foreach ([-30, 0, 30] as $skew) {
            $expect = self::totp($secret, $now + $skew);
            if ($expect !== '' && hash_equals($expect, $code)) {
                return true;
            }
        }

        return false;
    }

    public static function totp(string $secret, ?int $time = null): string
    {
        $key = self::base32Decode($secret);
        if ($key === '') {
            return '';
        }
        $counter = intdiv($time ?? time(), 30);
        $bin = pack('N', 0).pack('N', $counter);
        $hash = hash_hmac('sha1', $bin, $key, true);
        $offset = ord(substr($hash, -1)) & 0x0F;
        $piece = unpack('N', substr($hash, $offset, 4));
        $truncated = ($piece[1] ?? 0) & 0x7FFFFFFF;

        return str_pad((string) ($truncated % 1000000), 6, '0', STR_PAD_LEFT);
    }

    private static function acceptCode(int $userId, string $code): bool
    {
        $row = DB::table('users')->where('id', $userId)->first(['two_factor_secret', 'two_factor_recovery']);
        if (! $row) {
            return false;
        }
        $secret = self::decrypt((string) ($row->two_factor_secret ?? ''));
        if ($secret !== '' && self::verifyTotp($secret, $code)) {
            return true;
        }
        $plain = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
        if (strlen($plain) < 8) {
            return false;
        }
        $hashes = json_decode((string) ($row->two_factor_recovery ?? ''), true);
        if (! is_array($hashes)) {
            return false;
        }
        $want = hash('sha256', $plain);
        $left = [];
        $used = false;
        foreach ($hashes as $hash) {
            if (! $used && is_string($hash) && hash_equals($hash, $want)) {
                $used = true;
                continue;
            }
            $left[] = $hash;
        }
        if (! $used) {
            return false;
        }
        DB::table('users')->where('id', $userId)->update([
            'two_factor_recovery' => json_encode(array_values($left)),
            'updated_at' => now(),
        ]);

        return true;
    }

    private static function decrypt(string $stored): string
    {
        $stored = trim($stored);
        if ($stored === '') {
            return '';
        }
        try {
            $plain = trim((string) Crypt::decryptString($stored));
        } catch (\Throwable $e) {
            return '';
        }

        return preg_match('/^[A-Z2-7]{16,64}$/', $plain) ? $plain : '';
    }

    private static function randomSecret(): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $secret = '';
        for ($i = 0; $i < 32; $i++) {
            $secret .= $alphabet[random_int(0, 31)];
        }

        return $secret;
    }

    private static function base32Decode(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $secret = strtoupper((string) preg_replace('/[^A-Z2-7]/', '', $secret));
        $bits = '';
        $length = strlen($secret);
        for ($i = 0; $i < $length; $i++) {
            $pos = strpos($alphabet, $secret[$i]);
            if ($pos === false) {
                continue;
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $out .= chr(bindec($chunk));
            }
        }

        return $out;
    }
}
