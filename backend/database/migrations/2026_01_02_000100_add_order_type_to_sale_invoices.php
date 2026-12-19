<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_invoices', function (Blueprint $table) {
            // in_store | pickup | delivery
            $table->string('order_type', 20)->default('in_store')->after('status')->index();
            $table->string('delivery_address')->nullable()->after('order_type');
        });
    }

    public function down(): void
    {
        Schema::table('sale_invoices', function (Blueprint $table) {
            $table->dropIndex(['order_type']);
            $table->dropColumn(['order_type', 'delivery_address']);
        });
    }
};
