<?php

namespace App\Services;

use App\Common;
use App\Mail\SendEmail;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

class ContactConfirm
{
    private const TTL_SECONDS = 600;

    private const COOLDOWN_SECONDS = 30;

    private const MAX_ATTEMPTS = 5;

    public static function ensureColumns(): void
    {
        $columns = [
            'email_verified_at' => 'DATETIME NULL',
            'mobile_verified_at' => 'DATETIME NULL',
        ];

        foreach ($columns as $column => $definition) {
            try {
                if (! Schema::hasColumn('users', $column)) {
                    DB::statement("ALTER TABLE `users` ADD COLUMN `{$column}` {$definition}");
                }
            } catch (\Throwable $e) {
                Log::warning('Contact confirm column '.$column.' was not added: '.$e->getMessage());
            }
        }
    }

    public static function send(string $channel, string $target, int $userId): array
    {
        self::ensureColumns();
        $channel = $channel === 'email' ? 'email' : 'mobile';
        $target = self::normalize($channel, $target);
        $error = self::validateTarget($channel, $target);
        if ($error !== null) {
            return ['type' => 'error', 'message' => $error];
        }

        $pending = session('admin_contact_pending', []);
        $current = $pending[$channel] ?? null;
        if (is_array($current) && (int) ($current['sent_at'] ?? 0) > time() - self::COOLDOWN_SECONDS) {
            return ['type' => 'error', 'message' => 'Wait 30 seconds before sending another OTP.'];
        }

        $user = $userId > 0
            ? DB::table('users')->where('id', $userId)->where('deleted_at', 0)->first(['id', 'first_name', 'email_address', 'mobile_number'])
            : null;
        if ($userId > 0 && ! $user) {
            return ['type' => 'error', 'message' => 'User not found.'];
        }

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $deliveryError = self::deliver($channel, $target, $otp, $user);
        if ($deliveryError !== null) {
            return ['type' => 'error', 'message' => $deliveryError];
        }

        $pending[$channel] = [
            'hash' => Hash::make($otp),
            'target' => $target,
            'user_id' => $userId,
            'sent_at' => time(),
            'attempts' => 0,
        ];
        session(['admin_contact_pending' => $pending]);

        $message = $channel === 'email'
            ? 'OTP sent to this email address.'
            : 'OTP sent to this mobile number.';
        $payload = ['type' => 'success', 'message' => $message];
        if (app()->environment('local')) {
            $payload['local_otp'] = $otp;
            $payload['message'] = 'Local OTP: '.$otp;
        }

        return $payload;
    }

    public static function confirm(string $channel, string $target, string $otp, int $userId): array
    {
        self::ensureColumns();
        $channel = $channel === 'email' ? 'email' : 'mobile';
        $target = self::normalize($channel, $target);
        $otp = preg_replace('/\D+/', '', $otp);
        $error = self::validateTarget($channel, $target);
        if ($error !== null) {
            return ['type' => 'error', 'message' => $error];
        }
        if (strlen($otp) !== 6) {
            return ['type' => 'error', 'message' => 'Enter the 6-digit OTP.'];
        }

        $pending = session('admin_contact_pending', []);
        $current = $pending[$channel] ?? null;
        if (! is_array($current) || (int) ($current['user_id'] ?? -1) !== $userId || (string) ($current['target'] ?? '') !== $target) {
            return ['type' => 'error', 'message' => 'Send OTP to this '.($channel === 'email' ? 'email' : 'mobile').' first.'];
        }
        if ((int) ($current['sent_at'] ?? 0) < time() - self::TTL_SECONDS) {
            unset($pending[$channel]);
            session(['admin_contact_pending' => $pending]);

            return ['type' => 'error', 'message' => 'OTP expired. Send a new one.'];
        }
        if ((int) ($current['attempts'] ?? 0) >= self::MAX_ATTEMPTS) {
            unset($pending[$channel]);
            session(['admin_contact_pending' => $pending]);

            return ['type' => 'error', 'message' => 'Too many wrong attempts. Send a new OTP.'];
        }
        if (! Hash::check($otp, (string) ($current['hash'] ?? ''))) {
            $current['attempts'] = (int) ($current['attempts'] ?? 0) + 1;
            $pending[$channel] = $current;
            session(['admin_contact_pending' => $pending]);

            return ['type' => 'error', 'message' => 'OTP does not match.'];
        }

        unset($pending[$channel]);
        session(['admin_contact_pending' => $pending]);
        $confirmed = session('admin_contact_confirmed', []);
        $confirmed[$channel] = ['user_id' => $userId, 'target' => $target];
        session(['admin_contact_confirmed' => $confirmed]);

        if ($userId > 0) {
            $column = $channel === 'email' ? 'email_address' : 'mobile_number';
            $saved = self::normalize($channel, (string) DB::table('users')->where('id', $userId)->value($column));
            if ($saved === $target) {
                DB::table('users')->where('id', $userId)->update([
                    $channel === 'email' ? 'email_verified_at' : 'mobile_verified_at' => Carbon::now(),
                ]);
            }
        }

        return ['type' => 'success', 'message' => ($channel === 'email' ? 'Email' : 'Mobile number').' confirmed.'];
    }

    public static function fieldsForSave(string $email, string $mobile, int $userId): array
    {
        self::ensureColumns();
        $email = self::normalize('email', $email);
        $mobile = self::normalize('mobile', $mobile);
        $existing = null;
        if ($userId > 0) {
            $existing = DB::table('users')->where('id', $userId)->first(['email_address', 'mobile_number', 'email_verified_at', 'mobile_verified_at']);
        }

        return [
            'email_verified_at' => self::stamp('email', $email, $userId, $existing),
            'mobile_verified_at' => self::stamp('mobile', $mobile, $userId, $existing),
        ];
    }

    public static function clearSession(): void
    {
        session()->forget(['admin_contact_pending', 'admin_contact_confirmed']);
    }

    private static function stamp(string $channel, string $target, int $userId, ?object $existing): ?string
    {
        $confirmed = session('admin_contact_confirmed.'.$channel);
        if (is_array($confirmed) && (int) ($confirmed['user_id'] ?? -1) === $userId && (string) ($confirmed['target'] ?? '') === $target) {
            return Carbon::now()->toDateTimeString();
        }

        if ($existing) {
            $saved = self::normalize($channel, (string) ($channel === 'email' ? $existing->email_address : $existing->mobile_number));
            $stamp = $channel === 'email' ? ($existing->email_verified_at ?? null) : ($existing->mobile_verified_at ?? null);
            if ($saved === $target && ! empty($stamp) && $stamp !== '0000-00-00 00:00:00') {
                return (string) $stamp;
            }
        }

        return null;
    }

    private static function normalize(string $channel, string $target): string
    {
        $target = trim($target);
        if ($channel === 'email') {
            return strtolower($target);
        }

        return preg_replace('/\D+/', '', $target) ?? '';
    }

    private static function validateTarget(string $channel, string $target): ?string
    {
        if ($channel === 'email') {
            return filter_var($target, FILTER_VALIDATE_EMAIL) ? null : 'Enter a valid email address.';
        }

        return preg_match('/^\d{10}$/', $target) ? null : 'Enter a 10-digit mobile number.';
    }

    private static function deliver(string $channel, string $target, string $otp, ?object $user): ?string
    {
        if (app()->environment('local')) {
            return null;
        }

        try {
            if ($channel === 'mobile') {
                return self::deliverMobile($target, $otp, $user);
            }

            return self::deliverEmail($target, $otp, $user);
        } catch (\Throwable $e) {
            Log::warning('Contact OTP send failed: '.$e->getMessage());

            return 'OTP could not be sent. Try again.';
        }
    }

    private static function deliverMobile(string $target, string $otp, ?object $user): ?string
    {
        $name = trim((string) ($user->first_name ?? 'User'));
        $content = 'NETCELL PAY confirmation OTP is '.$otp.'. It expires in 10 minutes.';
        $sms = null;
        try {
            $sms = DB::table('sms_templates')->where('slug', 'otp')->first(['template_id', 'content', 'status']);
        } catch (\Throwable $e) {
            $sms = null;
        }
        if ($sms && trim((string) ($sms->content ?? '')) !== '') {
            $content = str_replace(
                ['{NAME}', '{OTP}', '{MOBILE}', '{MIDDLE_NAME}', '{LAST_NAME}', '{OUTLET_NAME}'],
                [$name, $otp, $target, '', '', ''],
                (string) $sms->content
            );
        }

        $sent = false;
        if ($sms && Common::whatsappEnabled('otp', $sms)) {
            try {
                Common::sendWhatasappMsg([
                    'mobile_number' => $target,
                    'content' => $content,
                    'template_id' => $sms->template_id ?? '',
                    'slug' => 'otp',
                ]);
                $sent = true;
            } catch (\Throwable $e) {
                Log::warning('Contact mobile OTP WhatsApp failed: '.$e->getMessage());
            }
        }

        try {
            $smsResult = \helper::send_sms('', (string) ($sms->template_id ?? ''), 'Contact OTP', $content, '', '', '', '', $otp, $target, '', (int) ($user->id ?? 1));
            if ($smsResult === 'success') {
                $sent = true;
            }
        } catch (\Throwable $e) {
            Log::warning('Contact mobile OTP SMS failed: '.$e->getMessage());
        }

        return $sent ? null : 'Mobile OTP could not be sent. Check the SMS or WhatsApp setting.';
    }

    private static function deliverEmail(string $target, string $otp, ?object $user): ?string
    {
        $company = Common::getCompanyByHost();
        if (! $company || (int) ($company->email_message ?? 0) !== 1) {
            return 'Email sending is turned off in company settings.';
        }

        $name = trim((string) ($user->first_name ?? 'User'));
        Mail::to($target)->queue(new SendEmail(
            'Confirm your email',
            'Hello '.$name.', your NETCELL PAY email confirmation code is '.$otp.'. It expires in 10 minutes.'
        ));

        return null;
    }
}
