<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('youpi_payments') && ! Schema::hasColumn('youpi_payments', 'paid_amount')) {
            Schema::table('youpi_payments', function (Blueprint $table) {
                $table->decimal('paid_amount', 12, 2)->nullable()->after('amount');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('youpi_payments') && Schema::hasColumn('youpi_payments', 'paid_amount')) {
            Schema::table('youpi_payments', function (Blueprint $table) {
                $table->dropColumn('paid_amount');
            });
        }
    }
};
