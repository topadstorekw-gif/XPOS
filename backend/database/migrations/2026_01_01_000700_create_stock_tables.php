<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('from_branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('to_branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('status', 20)->default('pending'); // pending (in transit), received, rejected
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('processed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('processed_at')->nullable();
            $table->string('reject_reason')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['to_branch_id', 'status']);
        });

        Schema::create('stock_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_transfer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 14, 3);
            $table->decimal('unit_cost', 14, 3); // avg cost at source
            $table->timestamps();
        });

        Schema::create('stock_transfer_imeis', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_transfer_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_imei_id')->constrained()->cascadeOnDelete();
        });

        // Manual stock corrections (restricted to managers)
        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->decimal('old_quantity', 14, 3);
            $table->decimal('new_quantity', 14, 3);
            $table->decimal('difference', 14, 3);
            $table->string('reason');
            $table->timestamps();
        });

        // Ledger of every quantity change per branch/product
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('type', 30); // purchase, purchase_cancel, sale, sale_void, transfer_out, transfer_in, transfer_return, adjustment
            $table->decimal('quantity', 14, 3); // signed
            $table->decimal('balance_after', 14, 3);
            $table->decimal('unit_cost', 14, 3)->default(0);
            $table->nullableMorphs('reference');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('notes')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['branch_id', 'product_id', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['stock_movements', 'stock_adjustments', 'stock_transfer_imeis', 'stock_transfer_items', 'stock_transfers'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
