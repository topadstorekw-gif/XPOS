<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Main branch flag, extra branches per user, expenses, and the central license registry
 * (license admin + audit log). Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('is_main')->default(false)->after('is_active');
        });
        if ($first = DB::table('branches')->orderBy('id')->value('id')) {
            DB::table('branches')->where('id', $first)->update(['is_main' => true]);
        }

        Schema::create('branch_user', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'branch_id']);
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('category', 60)->default('other');
            $table->decimal('amount', 14, 3);
            $table->date('expense_date');
            $table->string('method', 20); // cash | knet | transfer
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('cash_session_id')->nullable()->constrained()->nullOnDelete();
            $table->string('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['branch_id', 'expense_date']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('expense_id')->nullable()->after('supplier_payment_id')->constrained()->cascadeOnDelete();
        });

        // Central license registry (used when this installation acts as the license server)
        Schema::create('licenses', function (Blueprint $table) {
            $table->id();
            $table->string('key', 64)->unique();
            $table->string('customer_name');
            $table->string('contact')->nullable();
            $table->string('plan', 20); // subscription | lifetime
            $table->unsignedInteger('max_branches')->nullable();
            $table->unsignedInteger('max_users')->nullable();
            $table->date('starts_at');
            $table->date('expires_at')->nullable();
            $table->string('status', 20)->default('active'); // active | suspended  (expired is computed)
            $table->string('domain')->nullable();
            $table->string('suspend_reason')->nullable();
            $table->string('notes')->nullable();
            $table->timestamp('last_check_at')->nullable();
            $table->string('last_domain')->nullable();
            $table->string('last_version', 30)->nullable();
            $table->timestamps();
        });

        Schema::create('license_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('license_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 40);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('notes')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('license_audit_logs');
        Schema::dropIfExists('licenses');
        Schema::table('payments', fn (Blueprint $t) => $t->dropConstrainedForeignId('expense_id'));
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('branch_user');
        Schema::table('branches', fn (Blueprint $t) => $t->dropColumn('is_main'));
    }
};
