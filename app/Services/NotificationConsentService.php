<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class NotificationConsentService
{
    public const TYPE = 'promotional_push';

    public function ready(): bool
    {
        return Schema::hasTable('users')
            && Schema::hasColumn('users', 'promotional_push_consent');
    }

    public function current(int $userId): array
    {
        $columns = ['promotional_push_consent'];
        if ($this->hasConsentAtColumn()) {
            $columns[] = 'promotional_push_consent_at';
        }

        $row = DB::table('users')->where('id', $userId)->first($columns);
        $value = $row ? ($row->promotional_push_consent ?? 1) : 1;

        return [
            'promotional_push_consent' => (int) $value === 1,
            'promotional_push_consent_at' => ($row && $this->hasConsentAtColumn())
                ? ($row->promotional_push_consent_at ?? null)
                : null,
        ];
    }

    public function update(int $userId, bool $consent, string $source): array
    {
        $current = (int) DB::table('users')->where('id', $userId)->value('promotional_push_consent');
        $next = $consent ? 1 : 0;
        if ($current === $next) {
            return $this->current($userId);
        }

        $now = Carbon::now();
        $payload = [
            'promotional_push_consent' => $next,
            'updated_at' => $now,
        ];
        if ($this->hasConsentAtColumn()) {
            $payload['promotional_push_consent_at'] = $now;
        }
        if ($this->hasConsentSourceColumn()) {
            $payload['promotional_push_consent_source'] = mb_substr($source, 0, 40);
        }

        DB::table('users')->where('id', $userId)->update($payload);

        if (Schema::hasTable('notification_consent_logs')) {
            DB::table('notification_consent_logs')->insert([
                'user_id' => $userId,
                'channel' => 'push',
                'consent_type' => self::TYPE,
                'previous_value' => $current,
                'new_value' => $next,
                'action' => $next === 1 ? 'granted' : 'revoked',
                'source' => mb_substr($source, 0, 40),
                'created_at' => $now,
            ]);
        }

        return $this->current($userId);
    }

    private function hasConsentAtColumn(): bool
    {
        return Schema::hasColumn('users', 'promotional_push_consent_at');
    }

    private function hasConsentSourceColumn(): bool
    {
        return Schema::hasColumn('users', 'promotional_push_consent_source');
    }
}
