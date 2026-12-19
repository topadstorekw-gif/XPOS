<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Receipt vouchers (customer settles their debt)
        Schema::create('customer_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('cash_session_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('amount', 14, 3);
            $table->string('method', 20); // cash, knet
            $table->string('reference', 100)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        // How a receipt was applied to open invoices (oldest first)
        Schema::create('receipt_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_receipt_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_invoice_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 14, 3);
            $table->timestamps();
        });

        // Every money movement (sale payments + receipts)
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('cash_session_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sale_invoice_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('customer_receipt_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('method', 20); // cash, knet
            $table->decimal('amount', 14, 3); // negative for refunds on void
            $table->string('reference', 100)->nullable(); // KNET auth / receipt number
            $table->timestamps();
            $table->index(['branch_id', 'method', 'created_at']);
        });

        // Customer statement of account
        Schema::create('customer_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 30); // sale, sale_payment, receipt, sale_void, adjustment
            $table->decimal('debit', 14, 3)->default(0);  // increases what the customer owes
            $table->decimal('credit', 14, 3)->default(0); // decreases what the customer owes
            $table->decimal('balance_after', 14, 3);
            $table->nullableMorphs('reference');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('notes')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['customer_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_ledger_entries');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('receipt_allocations');
        Schema::dropIfExists('customer_receipts');
    }
};
