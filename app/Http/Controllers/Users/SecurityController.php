<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use App\Services\AccountSecurity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;

class SecurityController extends Controller
{
    public function index()
    {
        $user = $this->user();
        abort_unless($user, 403);
        AccountSecurity::ensure();
        $user = $this->user() ?: $user;

        $history = collect();
        $alerts = collect();
        try {
            if (Schema::hasTable('login_histories')) {
                $history = DB::table('login_histories')
                    ->where('user_id', $user->id)
                    ->orderByDesc('id')
                    ->limit(20)
                    ->get(['ip_address', 'login_path', 'created_at']);
            }
            if (Schema::hasTable('security_alerts')) {
                $alerts = DB::table('security_alerts')
                    ->where('user_id', $user->id)
                    ->orderByDesc('id')
                    ->limit(15)
                    ->get(['ip_address', 'previous_ip', 'message', 'created_at']);
            }
        } catch (\Throwable $e) {
        }

        return view('users.profile.security', [
            'user' => $user,
            'history' => $history,
            'alerts' => $alerts,
            'twoFactor' => (int) ($user->two_factor_enabled ?? 0) === 1,
            'pending' => trim((string) ($user->two_factor_pending ?? '')) !== '',
            'rate' => (int) ($user->api_rate_per_minute ?? 0),
            'apiEnabled' => (int) ($user->api_enabled ?? 1) === 1,
            'hasKey' => trim((string) ($user->api_key ?? '')) !== '',
            'codes' => session('two_factor_codes', []),
        ]);
    }

    public function beginTwoFactor(Request $request)
    {
        $user = $this->user();
        if (! $user || ! \helpers::verifyUserPassword((string) $request->input('password'), $user)) {
            return back()->with('error', 'Current password did not match. Two-factor was not started.');
        }
        $setup = AccountSecurity::begin($user);
        if (empty($setup['ok'])) {
            return back()->with('error', $setup['message'] ?? 'Two-factor was not started.');
        }

        return back()->with('success', 'Two-factor is not on yet. Add this secret in your authenticator app, then confirm the 6-digit code. Secret: '.$setup['secret']);
    }

    public function confirmTwoFactor(Request $request)
    {
        $user = $this->user();
        if (! $user) {
            abort(403);
        }
        $result = AccountSecurity::confirm($user, (string) $request->input('code'));
        if (! $result['ok']) {
            return back()->with('error', $result['message']);
        }

        return back()->with('success', $result['message'])->with('two_factor_codes', $result['codes']);
    }

    public function disableTwoFactor(Request $request)
    {
        $user = $this->user();
        if (! $user || ! \helpers::verifyUserPassword((string) $request->input('password'), $user)) {
            return back()->with('error', 'Current password did not match. Two-factor is still on.');
        }
        if (! AccountSecurity::disable($user, (string) $request->input('code'))) {
            return back()->with('error', 'Code did not match. Two-factor is still on.');
        }

        return back()->with('success', 'Two-factor is off. Password login works as before.');
    }

    public function signOutOthers(Request $request)
    {
        $user = $this->user();
        if (! $user || ! \helpers::verifyUserPassword((string) $request->input('password'), $user)) {
            return back()->with('error', 'Current password did not match. Other sessions were not signed out.');
        }
        $key = Str::random(40);
        DB::table('users')->where('id', $user->id)->where('login_key', Session::get('login_key'))->update([
            'login_key' => $key,
            'updated_at' => now(),
        ]);
        Session::put('login_key', $key);

        return back()->with('success', 'Other devices were signed out. This browser stays logged in. The API key was not changed.');
    }

    public function saveRate(Request $request)
    {
        $user = $this->user();
        abort_unless($user, 403);
        AccountSecurity::ensure();
        $raw = trim((string) $request->input('api_rate_per_minute', ''));
        if ($raw === '' || $raw === '0') {
            $value = null;
        } elseif (! preg_match('/^\d{2}$/', $raw) || (int) $raw < 10 || (int) $raw > 60) {
            return back()->with('error', 'Rate limit must be empty, or a number from 10 to 60 per minute.');
        } else {
            $value = (int) $raw;
        }
        if (! Schema::hasColumn('users', 'api_rate_per_minute')) {
            return back()->with('error', 'Rate limit was not saved.');
        }
        DB::table('users')->where('id', $user->id)->where('login_key', Session::get('login_key'))->update([
            'api_rate_per_minute' => $value,
            'updated_at' => now(),
        ]);

        return back()->with('success', $value === null
            ? 'Extra API limit cleared. The server limit of 60 per minute still applies.'
            : 'API limit saved at '.$value.' per minute. Wallet and API key were not changed.');
    }

    private function user(): ?object
    {
        return DB::table('users')
            ->where('id', Session::get('user_id'))
            ->where('login_key', Session::get('login_key'))
            ->whereNotIn('role_id', [1, 2])
            ->first();
    }
}
