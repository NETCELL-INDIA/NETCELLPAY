<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class OperatorAvailabilityNotifier
{
    public const SETTING_KEY = 'operator_status_push';

    public static function enabled(): bool
    {
        return (string) SystemSettingService::get(self::SETTING_KEY, '1') === '1';
    }

    public static function queueProviderChange(int $providerId, array $before, array $after): void
    {
        try {
            dispatch(function () use ($providerId, $before, $after) {
                try {
                    (new self())->handleProviderChange($providerId, $before, $after);
                } catch (\Throwable $e) {
                    Log::warning('Operator availability notify failed', [
                        'provider_id' => $providerId,
                        'error' => $e->getMessage(),
                    ]);
                }
            })->afterResponse();
        } catch (\Throwable $e) {
            Log::warning('Operator availability notify could not be queued', [
                'provider_id' => $providerId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public static function queueUserDownChange(int $providerId, int $userId, bool $isDown): void
    {
        try {
            dispatch(function () use ($providerId, $userId, $isDown) {
                try {
                    (new self())->handleUserDownChange($providerId, $userId, $isDown);
                } catch (\Throwable $e) {
                    Log::warning('Operator user-down notify failed', [
                        'provider_id' => $providerId,
                        'user_id' => $userId,
                        'error' => $e->getMessage(),
                    ]);
                }
            })->afterResponse();
        } catch (\Throwable $e) {
            Log::warning('Operator user-down notify could not be queued', [
                'provider_id' => $providerId,
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function handleProviderChange(int $providerId, array $before, array $after): void
    {
        if (! self::enabled() || $providerId <= 0) {
            return;
        }

        $provider = $this->activeProvider($providerId);
        if (! $provider) {
            return;
        }

        $oldStatus = (int) ($before['status'] ?? 0);
        $newStatus = (int) ($after['status'] ?? $oldStatus);
        $oldDown = (int) ($before['provider_down'] ?? 0);
        $newDown = (int) ($after['provider_down'] ?? $oldDown);

        if ($oldDown === 0 && $newDown === 1) {
            $this->broadcast($provider, 'down');
        } elseif ($oldDown === 1 && $newDown === 0) {
            $this->broadcast($provider, 'up');
        }

        if ($oldStatus === 1 && $newStatus === 0) {
            $this->broadcast($provider, 'off');
        } elseif ($oldStatus === 0 && $newStatus === 1) {
            $this->broadcast($provider, 'on');
        }
    }

    public function handleUserDownChange(int $providerId, int $userId, bool $isDown): void
    {
        if (! self::enabled() || $providerId <= 0 || $userId <= 0) {
            return;
        }

        $provider = $this->activeProvider($providerId);
        if (! $provider) {
            return;
        }

        $this->broadcast($provider, $isDown ? 'down' : 'up', $userId);
    }

    private function broadcast(object $provider, string $state, ?int $onlyUserId = null): void
    {
        $providerId = (int) $provider->id;
        $scope = $onlyUserId ? ('user'.$onlyUserId) : 'all';
        $lockKey = 'operator_alert:'.$providerId.':'.$state.':'.$scope;
        if (! Cache::add($lockKey, 1, 30)) {
            Log::info('Operator availability notify skipped duplicate', [
                'provider_id' => $providerId,
                'state' => $state,
                'scope' => $scope,
            ]);

            return;
        }

        @set_time_limit(0);
        $this->ensureMessageColumns();

        $name = trim((string) ($provider->provider_name ?? 'Operator'));
        [$title, $body] = $this->copy($name, $state);
        $imageUrl = $this->logoUrl((string) ($provider->provider_logo ?? ''));
        $eventId = 'op_status_'.$providerId.'_'.$state.'_'.time();
        $counts = ['sent' => 0, 'failed' => 0, 'no_token' => 0, 'inbox' => 0];

        $query = $this->activeUsersQuery();
        if ($onlyUserId) {
            $query->where('id', $onlyUserId);
        }

        $query->orderBy('id')->chunkById(100, function ($users) use ($title, $body, $imageUrl, $eventId, &$counts) {
            foreach ($users as $user) {
                $userId = (int) $user->id;
                try {
                    $this->insertInbox($userId, $title, $body, $imageUrl);
                    $counts['inbox']++;
                } catch (\Throwable $e) {
                    Log::warning('Operator availability inbox insert failed', [
                        'user_id' => $userId,
                        'error' => $e->getMessage(),
                    ]);
                }

                $token = $this->tokenFromUser($user);
                if ($token === null) {
                    $counts['no_token']++;
                    continue;
                }

                try {
                    $data = [
                        'category' => 'general',
                        'priority' => 'high',
                        'event_id' => $eventId,
                        'campaign_id' => '0',
                        'deep_link' => '',
                        'image_url' => $imageUrl,
                        'android_priority' => 'high',
                    ];
                    if ($imageUrl !== '') {
                        $data['image'] = $imageUrl;
                    }
                    $ok = FcmHttpV1Service::send($token, $title, $body, $data, $userId);
                    if ($ok) {
                        $counts['sent']++;
                    } else {
                        $counts['failed']++;
                    }
                } catch (\Throwable $e) {
                    $counts['failed']++;
                    Log::warning('Operator availability FCM failed', [
                        'user_id' => $userId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        });

        Log::info('Operator availability notify finished', [
            'provider_id' => $providerId,
            'provider_name' => $name,
            'state' => $state,
            'event_id' => $eventId,
            'scope' => $scope,
            'sent' => $counts['sent'],
            'failed' => $counts['failed'],
            'no_token' => $counts['no_token'],
            'inbox' => $counts['inbox'],
        ]);
    }

    /** @return array{0:string,1:string} */
    private function copy(string $name, string $state): array
    {
        return match ($state) {
            'down' => [$name.' Down Alert', 'This time '.$name.' provider is down. Please try again later.'],
            'up' => [$name.' Back Online', $name.' service is now UP and working normally.'],
            'off' => [$name.' Deactivated (OFF)', 'This time '.$name.' provider is deactivated. Please try again later.'],
            default => [$name.' Activated (ON)', $name.' service is now ON and available.'],
        };
    }

    private function activeProvider(int $providerId): ?object
    {
        $query = DB::table('providers')->where('id', $providerId);
        if (Schema::hasColumn('providers', 'deleted_at')) {
            $query->where(function ($inner) {
                $inner->where('deleted_at', 0)->orWhereNull('deleted_at');
            });
        }

        return $query->first(['id', 'provider_name', 'provider_logo', 'status', 'provider_down', 'deleted_at']);
    }

    private function activeUsersQuery()
    {
        $columns = ['id'];
        foreach (['android_fcm_token', 'fcm_token', 'device_token'] as $column) {
            if (Schema::hasColumn('users', $column)) {
                $columns[] = $column;
            }
        }

        $query = DB::table('users')
            ->select($columns)
            ->where('status', 1)
            ->whereNotIn('role_id', [1, 2]);

        if (Schema::hasColumn('users', 'deleted_at')) {
            $query->where(function ($inner) {
                $inner->where('deleted_at', 0)->orWhereNull('deleted_at');
            });
        }

        return $query;
    }

    private function tokenFromUser(object $user): ?string
    {
        foreach (['android_fcm_token', 'fcm_token', 'device_token'] as $column) {
            $token = trim((string) ($user->{$column} ?? ''));
            if ($token !== '') {
                return $token;
            }
        }

        return null;
    }

    private function insertInbox(int $userId, string $title, string $body, string $imageUrl): void
    {
        if (! Schema::hasTable('messages')) {
            return;
        }

        $now = now();
        $row = [
            'user_id' => 1,
            'to_user_id' => $userId,
            'subject' => mb_substr($title, 0, 191),
            'msg_source' => 'PUSH',
            'template_id' => 0,
            'content' => $body,
            'status' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        if (Schema::hasColumn('messages', 'campaign_id')) {
            $row['campaign_id'] = 0;
        }
        if (Schema::hasColumn('messages', 'read_at')) {
            $row['read_at'] = null;
        }
        if (Schema::hasColumn('messages', 'category')) {
            $row['category'] = 'general';
        }
        if (Schema::hasColumn('messages', 'priority')) {
            $row['priority'] = 'high';
        }
        if (Schema::hasColumn('messages', 'image_url')) {
            $row['image_url'] = $imageUrl;
        }

        DB::table('messages')->insert($row);
    }

    private function ensureMessageColumns(): void
    {
        if (! Schema::hasTable('messages')) {
            return;
        }

        $columns = [
            'category' => "VARCHAR(40) NULL",
            'priority' => "VARCHAR(20) NULL",
            'image_url' => "VARCHAR(500) NULL",
        ];
        foreach ($columns as $name => $definition) {
            try {
                if (! Schema::hasColumn('messages', $name)) {
                    DB::statement('ALTER TABLE `messages` ADD COLUMN `'.$name.'` '.$definition);
                }
            } catch (\Throwable $e) {
            }
        }
    }

    private function logoUrl(string $logo): string
    {
        $file = function_exists('admin_provider_logo_filename')
            ? admin_provider_logo_filename($logo)
            : basename(str_replace('\\', '/', $logo));
        if ($file === '' || $file === '.' || $file === '..') {
            return '';
        }

        $userHost = $this->httpsHost((string) (config('app.user_host') ?: env('USER_HOST', 'https://netcellpay.in')), 'https://netcellpay.in');
        $userRoot = dirname(base_path());
        $userFiles = [
            $userRoot.DIRECTORY_SEPARATOR.'provider_logo'.DIRECTORY_SEPARATOR.$file,
            $userRoot.DIRECTORY_SEPARATOR.'public'.DIRECTORY_SEPARATOR.'provider_logo'.DIRECTORY_SEPARATOR.$file,
        ];
        foreach ($userFiles as $path) {
            if ($userHost !== '' && is_file($path)) {
                return $userHost.'/provider_logo/'.$file;
            }
        }

        if (is_file(public_path('provider_logo/'.$file))) {
            $adminHost = $this->httpsHost((string) env('ADMIN_HOST', ''), '');
            if ($adminHost === '' && function_exists('admin_asset')) {
                $adminHost = $this->httpsHost(preg_replace('#/provider_logo/?$#', '', admin_asset('provider_logo')) ?: '', '');
            }
            if ($adminHost === '') {
                $adminHost = 'https://netcellpay.in/admin';
            }

            return $adminHost.'/provider_logo/'.$file;
        }

        return '';
    }

    private function httpsHost(string $host, string $fallback): string
    {
        $host = rtrim(trim($host), '/');
        if ($host === '') {
            $host = rtrim($fallback, '/');
        }
        if ($host !== '' && ! preg_match('#^https://#i', $host)) {
            return '';
        }

        return $host;
    }
}
