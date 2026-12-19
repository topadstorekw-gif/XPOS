<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Supplier accounts: profile fields, statement ledger, payment / refund vouchers,
 * purchase due date, payment method and attached invoice file.
 * Existing purchases are back-filled into the ledger (nothing is changed or removed).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->string('phone_alt', 30)->nullable()->after('phone');
            $table->foreignId('branch_id')->nullable()->after('address')->constrained()->nullOnDelete();
            $table->decimal('opening_balance', 14, 3)->default(0)->after('balance'); // > 0 we owe them · < 0 they owe us
            $table->boolean('is_active')->default(true)->after('opening_balance');
            $table->index('balance');
        });

        Schema::table('purchase_invoices', function (Blueprint $table) {
            $table->date('due_date')->nullable()->after('invoice_date');
            $table->string('payment_method', 20)->nullable()->after('due_amount');
            $table->string('attachment_path')->nullable()->after('notes');
            $table->string('attachment_name')->nullable()->after('attachment_path');
        });

        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('cash_session_id')->nullable()->constrained()->nullOnDelete();
            $table->string('direction', 10); // pay (we pay the supplier) | receive (supplier pays us back)
            $table->string('method', 20);
            $table->decimal('amount', 14, 3);
            $table->string('reference', 100)->nullable();
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_payment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_invoice_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 14, 3);
            $table->timestamps();
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('supplier_payment_id')->nullable()->after('customer_receipt_id')->constrained()->cascadeOnDelete();
        });

        Schema::create('supplier_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 30); // opening, purchase, purchase_payment, purchase_cancel, payment, refund
            $table->decimal('debit', 14, 3)->default(0);   // reduces what we owe
            $table->decimal('credit', 14, 3)->default(0);  // increases what we owe
            $table->decimal('balance_after', 14, 3);
            $table->nullableMorphs('reference');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('notes')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['supplier_id', 'id']);
        });

        // Back-fill: purchases (+ paid at creation, + cancellation) in order, per supplier
        $invoices = DB::table('purchase_invoices')->orderBy('created_at')->orderBy('id')->get();
        $running = [];
        foreach ($invoices as $inv) {
            $b = $running[$inv->supplier_id] ?? 0.0;
            $rows = [['purchase', 0, (float) $inv->total]];
            if ((float) $inv->paid_amount > 0) {
                $rows[] = ['purchase_payment', (float) $inv->paid_amount, 0];
            }
            if ($inv->status === 'cancelled') {
                $rows[] = ['purchase_cancel', (float) $inv->total, 0];
            }
            foreach ($rows as [$type, $debit, $credit]) {
                $b = round($b + $credit - $debit, 3);
                DB::table('supplier_ledger_entries')->insert([
                    'supplier_id' => $inv->supplier_id, 'branch_id' => $inv->branch_id, 'type' => $type,
                    'debit' => $debit, 'credit' => $credit, 'balance_after' => $b,
                    'reference_type' => 'App\\Models\\PurchaseInvoice', 'reference_id' => $inv->id,
                    'user_id' => $inv->user_id, 'notes' => $inv->number, 'created_at' => $inv->created_at,
                ]);
            }
            $running[$inv->supplier_id] = $b;
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_ledger_entries');
        Schema::table('payments', fn (Blueprint $t) => $t->dropConstrainedForeignId('supplier_payment_id'));
        Schema::dropIfExists('supplier_payment_allocations');
        Schema::dropIfExists('supplier_payments');
        Schema::table('purchase_invoices', fn (Blueprint $t) => $t->dropColumn(['due_date', 'payment_method', 'attachment_path', 'attachment_name']));
        Schema::table('suppliers', function (Blueprint $t) {
            $t->dropIndex(['balance']);
            $t->dropConstrainedForeignId('branch_id');
            $t->dropColumn(['phone_alt', 'opening_balance', 'is_active']);
        });
    }
};
