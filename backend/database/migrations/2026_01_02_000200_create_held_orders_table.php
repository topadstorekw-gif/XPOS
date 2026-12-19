<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Parked POS carts. Never hard-deleted: cancel / resume only change the status (audit trail).
        Schema::create('held_orders', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();                 // client id: makes offline re-sync idempotent
            $table->foreignId('branch_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('cash_session_id')->nullable()->constrained();
            $table->foreignId('customer_id')->nullable()->constrained();
            $table->string('order_type', 20)->default('in_store');
            $table->string('delivery_address')->nullable();
            $table->decimal('discount', 14, 3)->default(0);
            $table->json('items');                          // [{product_id, quantity, imeis[]}]
            $table->decimal('total', 14, 3)->default(0);    // indicative, at hold time
            $table->string('note')->nullable();
            $table->string('status', 20)->default('held')->index(); // held | resumed | cancelled
            $table->timestamp('held_at');                   // when the cashier parked it (device time, for offline holds)
            $table->foreignId('resumed_by')->nullable()->constrained('users');
            $table->timestamp('resumed_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users');
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('held_orders');
    }
};
