<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->unsignedInteger('item_tax_rate_id')->nullable()->after('tax_amount');
            $table->decimal('item_tax_amount', 22, 4)->default(0)->after('item_tax_rate_id');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn(['item_tax_rate_id', 'item_tax_amount']);
        });
    }
};
