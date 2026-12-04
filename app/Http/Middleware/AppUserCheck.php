<?php

namespace App\Http\Middleware;

use App\Services\SystemSettingService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AppUserCheck
{
    private const GUEST_PATHS = [
        'api/v1/services-list',
        'api/v1/service-providers',
        'api/v1/check-number',
        'api/v1/check-roffer',
        'api/v1/check-view-plan',
        'api/v1/dth-info',
        'api/v1/dth-plans',
        'api/v1/dth-heavy-refresh',
        'api/v1/heavy-refresh',
        'api/v1/dthheavyrefresh',
        'api/v1/bill-params',
        'api/v1/bill-fetch',
    ];

    public function handle(Request $post, Closure $next)
    {
        if (empty($post->all()) || (! $post->filled('login_key') && $post->getContent())) {
            $json = json_decode($post->getContent(), true);
            if (is_array($json)) {
                $post->merge($json);
            }
        }

        $isGuestPath = in_array(trim($post->path(), '/'), self::GUEST_PATHS, true);
        $hasLogin = $post->filled('login_key') || $post->filled('user_id');

        if (SystemSettingService::isOn('app_without_login') && $isGuestPath && ! $hasLogin) {
            return $next($post);
        }

        $validator = \Validator::make($post->all(), [
            'login_key' => 'required',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'type' => 'error',
                'message' => $validator->errors()->first() ?: 'Validation failed',
            ]);
        }

        // login_key is source of truth. Do NOT require matching client user_id
        // (stale user_id was blocking /home and showing old/zero wallet).
        $user = DB::table('users')
            ->where('login_key', $post->login_key)
            ->whereNotIn('role_id', [1, 2])
            ->first();
        if (! $user) {
            return response()->json([
                'type' => 'error',
                'message' => 'invaild login details',
            ]);
        }

        // Fix user_id only. Never overwrite `id` — fund-transfer uses `id` as recipient.
        $post->merge([
            'user_id' => (int) $user->id,
        ]);

        return $next($post);
    }
}
