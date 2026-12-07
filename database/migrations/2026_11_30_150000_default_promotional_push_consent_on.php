<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'promotional_push_consent')) {
            return;
        }

        DB::statement('ALTER TABLE `users` ALTER `promotional_push_consent` SET DEFAULT 1');

        // Opt in users who never made an explicit choice (still at default off).
        $query = DB::table('users')->where(function ($q) {
            $q->whereNull('promotional_push_consent')
                ->orWhere('promotional_push_consent', 0);
        });
        if (Schema::hasColumn('users', 'promotional_push_consent_at')) {
            $query->whereNull('promotional_push_consent_at');
        }
        $query->update(['promotional_push_consent' => 1]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'promotional_push_consent')) {
            return;
        }

        DB::statement('ALTER TABLE `users` ALTER `promotional_push_consent` SET DEFAULT 0');
    }
};
