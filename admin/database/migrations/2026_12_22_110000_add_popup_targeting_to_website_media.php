<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('website_media')) {
            return;
        }

        $columns = [
            'audience' => fn (Blueprint $table) => $table->string('audience', 20)->default('both'),
            'starts_at' => fn (Blueprint $table) => $table->dateTime('starts_at')->nullable(),
            'ends_at' => fn (Blueprint $table) => $table->dateTime('ends_at')->nullable(),
            'show_mode' => fn (Blueprint $table) => $table->string('show_mode', 20)->default('session'),
            'button_text' => fn (Blueprint $table) => $table->string('button_text', 80)->nullable(),
        ];

        foreach ($columns as $name => $add) {
            if (Schema::hasColumn('website_media', $name)) {
                continue;
            }
            Schema::table('website_media', $add);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('website_media')) {
            return;
        }

        foreach (['audience', 'starts_at', 'ends_at', 'show_mode', 'button_text'] as $column) {
            if (! Schema::hasColumn('website_media', $column)) {
                continue;
            }
            Schema::table('website_media', function (Blueprint $table) use ($column) {
                $table->dropColumn($column);
            });
        }
    }
};
