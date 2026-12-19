<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ------------------------------------------------------------ sales returns (RMA)
        Schema::create('sale_returns', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('sale_invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('cash_session_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('total', 14, 3)->default(0);
            $table->decimal('cost_total', 14, 3)->default(0);
            $table->decimal('debt_reduced', 14, 3)->default(0);   // part that only reduced the invoice's unpaid amount
            $table->string('refund_method', 20);                   // cash | knet | credit
            $table->decimal('refund_amount', 14, 3)->default(0);
            $table->string('reason');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'created_at']);
        });

        Schema::create('sale_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_return_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_imei_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('quantity', 14, 3);
            $table->decimal('unit_price', 14, 3);
            $table->decimal('unit_cost', 14, 3);
            $table->decimal('line_total', 14, 3);
            $table->string('condition', 20); // resellable | inspection | defective
            $table->timestamps();
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->decimal('returned_quantity', 14, 3)->default(0);
        });
        Schema::table('sale_invoices', function (Blueprint $table) {
            $table->decimal('returned_total', 14, 3)->default(0);
        });

        // ------------------------------------------------------------ purchase returns
        Schema::create('purchase_returns', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->decimal('total', 14, 3)->default(0);
            $table->string('reason');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['supplier_id', 'created_at']);
        });

        Schema::create('purchase_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_return_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_imei_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('quantity', 14, 3);
            $table->decimal('unit_cost', 14, 3);
            $table->decimal('line_total', 14, 3);
            $table->timestamps();
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('sale_return_id')->nullable()->after('expense_id')->constrained()->nullOnDelete();
        });

        // ------------------------------------------------------------ shift review
        Schema::table('cash_sessions', function (Blueprint $table) {
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_notes')->nullable();
        });

        // ------------------------------------------------------------ app orders + reservations
        Schema::create('app_orders', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->uuid('uuid')->unique(); // client id: re-sending the same order never duplicates it
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('customer_name')->nullable();
            $table->string('customer_phone', 30)->nullable();
            $table->string('order_type', 20)->default('delivery'); // pickup | delivery
            $table->string('delivery_address')->nullable();
            $table->json('items');           // [{product_id, quantity, unit_price, imeis[]}]
            $table->decimal('total', 14, 3)->default(0);
            $table->string('status', 20)->default('pending')->index(); // pending | accepted | rejected
            $table->foreignId('sale_invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('reject_reason')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'status']);
        });

        Schema::table('branch_stocks', function (Blueprint $table) {
            $table->decimal('reserved_quantity', 14, 3)->default(0);
        });
        Schema::table('product_imeis', function (Blueprint $table) {
            $table->foreignId('app_order_id')->nullable()->constrained()->nullOnDelete();
        });

        // ------------------------------------------------------------ idempotency
        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100);
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('route', 120);
            $table->string('request_hash', 64);
            $table->unsignedSmallInteger('status_code')->nullable(); // null = still running
            $table->longText('response')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'key']);
        });

        // ------------------------------------------------------------ backups
        Schema::create('backups', function (Blueprint $table) {
            $table->id();
            $table->string('file')->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->string('type', 20);    // manual | scheduled | pre_restore | restore
            $table->string('status', 20);  // success | failed
            $table->unsignedInteger('tables')->default(0);
            $table->unsignedInteger('rows')->default(0);
            $table->unsignedInteger('files')->default(0);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('message')->nullable();
            $table->timestamps();
        });

        Schema::table('activity_logs', function (Blueprint $table) {
            $table->index(['action', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->dropIndex(['action', 'created_at']);
        });
        Schema::dropIfExists('backups');
        Schema::dropIfExists('idempotency_keys');
        Schema::table('product_imeis', fn (Blueprint $t) => $t->dropConstrainedForeignId('app_order_id'));
        Schema::table('branch_stocks', fn (Blueprint $t) => $t->dropColumn('reserved_quantity'));
        Schema::dropIfExists('app_orders');
        Schema::table('cash_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['reviewed_at', 'review_notes']);
        });
        Schema::table('payments', fn (Blueprint $t) => $t->dropConstrainedForeignId('sale_return_id'));
        Schema::dropIfExists('purchase_return_items');
        Schema::dropIfExists('purchase_returns');
        Schema::table('sale_invoices', fn (Blueprint $t) => $t->dropColumn('returned_total'));
        Schema::table('sale_items', fn (Blueprint $t) => $t->dropColumn('returned_quantity'));
        Schema::dropIfExists('sale_return_items');
        Schema::dropIfExists('sale_returns');
    }
};
