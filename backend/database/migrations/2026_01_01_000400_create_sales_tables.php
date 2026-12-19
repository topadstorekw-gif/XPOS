<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cash drawer / shift per branch
        Schema::create('cash_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->decimal('opening_cash', 14, 3)->default(0);
            $table->decimal('expected_cash', 14, 3)->nullable();
            $table->decimal('counted_cash', 14, 3)->nullable();
            $table->decimal('difference', 14, 3)->nullable();
            $table->string('status', 20)->default('open'); // open, closed
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'status']);
        });

        Schema::create('sale_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('cash_session_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('subtotal', 14, 3)->default(0);
            $table->decimal('discount', 14, 3)->default(0);
            $table->decimal('total', 14, 3)->default(0);
            $table->decimal('cost_total', 14, 3)->default(0); // COGS snapshot
            $table->decimal('paid_amount', 14, 3)->default(0);
            $table->decimal('due_amount', 14, 3)->default(0); // deferred part (on customer account)
            $table->string('payment_status', 20)->default('paid'); // paid, partial, unpaid
            $table->string('status', 20)->default('completed');    // completed, voided
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->foreignId('edited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->uuid('public_token')->unique(); // public link for WhatsApp
            $table->timestamps();
            $table->softDeletes();
            $table->index(['branch_id', 'created_at']);
            $table->index(['customer_id', 'payment_status']);
        });

        Schema::create('sale_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('product_imei_id')->nullable(); // FK added after product_imeis
            $table->decimal('quantity', 14, 3);
            $table->decimal('unit_price', 14, 3);
            $table->decimal('unit_cost', 14, 3); // COGS per unit at time of sale
            $table->decimal('discount', 14, 3)->default(0);
            $table->decimal('line_total', 14, 3);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_items');
        Schema::dropIfExists('sale_invoices');
        Schema::dropIfExists('cash_sessions');
    }
};
