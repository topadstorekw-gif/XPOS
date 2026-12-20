<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * - product_price_histories: every change of cost / purchase cost / sale price / branch price (who, when, reference)
 * - alerts: stored manager alerts (cost changes, anti-fraud) shown in the notification feed
 * - manager_overrides: one-time manager approvals (price edit / below cost) — also the audit trail
 * - drawer_opens: cash drawer opened without a sale (reason required)
 * - used devices (قسم المستعمل): products.condition, used_purchases, payments.used_purchase_id
 * - per-line warranty chosen at sale (sale_items.warranty_days / warranty_until)
 * - new permissions synced into the existing roles
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_price_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('field', 30); // cost | purchase_cost | sale_price | branch_price | min_sale_price
            $table->decimal('old_value', 14, 3)->nullable();
            $table->decimal('new_value', 14, 3)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->nullableMorphs('reference');
            $table->string('notes')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['product_id', 'created_at']);
        });

        Schema::create('alerts', function (Blueprint $table) {
            $table->id();
            $table->string('type', 40);      // cost_change | fraud_cart_removals | fraud_voids | manager_override | no_sale_drawer
            $table->string('severity', 10)->default('warning');
            $table->string('title');
            $table->string('body', 500)->nullable();
            $table->string('link')->nullable();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // who caused it
            $table->json('data')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['type', 'created_at']);
        });

        Schema::create('manager_overrides', function (Blueprint $table) {
            $table->id();
            $table->string('token_hash', 64)->unique();
            $table->foreignId('manager_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('cashier_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 40);   // sale_price
            $table->string('reason');
            $table->nullableMorphs('reference'); // the invoice it was used on
            $table->json('details')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('drawer_opens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cash_session_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('reason');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['branch_id', 'created_at']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->string('condition', 10)->default('new')->index(); // new | used
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->unsignedSmallInteger('warranty_days')->nullable(); // chosen at sale (0 = no warranty); null = product default
            $table->date('warranty_until')->nullable();
        });

        Schema::create('used_purchases', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_imei_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('cash_session_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete(); // who sold it to us
            $table->string('seller_name');
            $table->string('seller_phone', 30)->nullable();
            $table->string('source', 120)->nullable();   // من وين شريناه
            $table->string('ram', 30)->nullable();
            $table->decimal('cost', 14, 3);
            $table->decimal('sale_price', 14, 3);
            $table->string('payment_method', 20);       // cash | knet
            $table->string('inspection_notes', 500)->nullable();
            $table->json('photos')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'created_at']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('used_purchase_id')->nullable()->constrained()->nullOnDelete();
        });

        // New permission(s) from config/permissions.php: add them to the roles whose defaults include them
        if (Schema::hasTable('roles') && DB::table('roles')->exists()) {
            (new \Database\Seeders\PermissionSeeder())->run();
        }
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $t) => $t->dropConstrainedForeignId('used_purchase_id'));
        Schema::dropIfExists('used_purchases');
        Schema::table('sale_items', fn (Blueprint $t) => $t->dropColumn(['warranty_days', 'warranty_until']));
        Schema::table('products', function (Blueprint $t) {
            $t->dropIndex(['condition']);
            $t->dropColumn('condition');
        });
        Schema::dropIfExists('drawer_opens');
        Schema::dropIfExists('manager_overrides');
        Schema::dropIfExists('alerts');
        Schema::dropIfExists('product_price_histories');
    }
};
