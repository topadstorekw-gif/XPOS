<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_imeis', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('imei', 64)->unique();
            $table->string('imei2', 64)->nullable()->unique();
            $table->string('serial', 64)->nullable();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete(); // current location
            $table->string('status', 20)->default('in_stock'); // in_stock, in_transit, sold, returned, defective
            $table->decimal('cost', 14, 3)->default(0);
            $table->foreignId('purchase_invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('purchase_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sale_invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sale_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('sold_at')->nullable();
            $table->timestamps();
            $table->index(['product_id', 'branch_id', 'status']);
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->foreign('product_imei_id')->references('id')->on('product_imeis')->nullOnDelete();
        });

        // Full life-cycle of every IMEI
        Schema::create('imei_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_imei_id')->constrained()->cascadeOnDelete();
            $table->string('event', 30); // purchased, transfer_out, transfer_in, transfer_rejected, sold, sale_voided, returned, adjusted
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('from_branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('to_branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->nullableMorphs('reference'); // PurchaseInvoice / StockTransfer / SaleInvoice
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('notes')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('imei_histories');
        Schema::table('sale_items', fn (Blueprint $t) => $t->dropForeign(['product_imei_id']));
        Schema::dropIfExists('product_imeis');
    }
};
