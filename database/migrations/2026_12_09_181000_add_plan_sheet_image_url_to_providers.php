<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('providers') || Schema::hasColumn('providers', 'plan_sheet_image_url')) {
            return;
        }

        Schema::table('providers', function (Blueprint $table) {
            $table->text('plan_sheet_image_url')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('providers') || ! Schema::hasColumn('providers', 'plan_sheet_image_url')) {
            return;
        }

        Schema::table('providers', function (Blueprint $table) {
            $table->dropColumn('plan_sheet_image_url');
        });
    }
};
