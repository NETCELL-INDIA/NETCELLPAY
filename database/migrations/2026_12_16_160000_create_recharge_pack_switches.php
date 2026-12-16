<?php

use App\Services\RechargeAmountRoute;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        RechargeAmountRoute::ensureTables();
    }

    public function down(): void
    {
        Schema::dropIfExists('amount_range_switch');
        Schema::dropIfExists('denomination_wize_switch');
    }
};
