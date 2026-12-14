<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('youpi_payments')) {
            Schema::create('youpi_payments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->index();
                $table->string('order_id', 64)->unique();
                $table->string('payment_id', 80)->nullable()->index();
                $table->decimal('amount', 12, 2);
                $table->string('currency', 3)->default('INR');
                $table->string('status', 32)->default('INITIATED');
                $table->string('method', 16)->nullable();
                $table->string('utr', 64)->nullable();
                $table->string('customer_name', 120)->nullable();
                $table->string('customer_phone', 15)->nullable();
                $table->text('checkout_url')->nullable();
                $table->string('gateway_event', 32)->nullable();
                $table->timestamp('paid_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('youpi_webhook_deliveries')) {
            Schema::create('youpi_webhook_deliveries', function (Blueprint $table) {
                $table->id();
                $table->string('delivery_id', 128)->unique();
                $table->string('order_id', 64)->index();
                $table->string('event', 32)->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('youpi_webhook_deliveries');
        Schema::dropIfExists('youpi_payments');
    }
};
