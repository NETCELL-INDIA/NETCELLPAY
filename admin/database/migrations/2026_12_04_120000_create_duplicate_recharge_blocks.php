<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('duplicate_recharge_blocks')) {
            return;
        }
        Schema::create('duplicate_recharge_blocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->default(0)->index();
            $table->string('user_name', 120)->nullable();
            $table->string('mobile_number', 32)->index();
            $table->decimal('amount', 12, 2)->default(0);
            $table->unsignedBigInteger('provider_id')->nullable()->index();
            $table->unsignedBigInteger('previous_report_id')->nullable()->index();
            $table->string('previous_order_id', 64)->nullable()->index();
            $table->string('previous_status', 40)->nullable();
            $table->string('block_reason', 80)->index();
            $table->unsignedInteger('interval_minutes')->default(0);
            $table->unsignedInteger('remaining_seconds')->default(0);
            $table->string('channel', 20)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('duplicate_recharge_blocks');
    }
};
