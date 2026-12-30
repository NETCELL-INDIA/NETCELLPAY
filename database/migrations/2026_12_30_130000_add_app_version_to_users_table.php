<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }
        foreach ([
            'app_version' => 'VARCHAR(32) NULL',
            'app_version_code' => 'INT NULL',
            'app_version_updated_at' => 'DATETIME NULL',
            'last_device_name' => 'VARCHAR(120) NULL',
        ] as $column => $definition) {
            try {
                if (! Schema::hasColumn('users', $column)) {
                    DB::statement("ALTER TABLE `users` ADD COLUMN `{$column}` {$definition}");
                }
            } catch (\Throwable $e) {
            }
        }
    }

    public function down(): void
    {
        // Keep columns — safe for production rollback.
    }
};
