<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * قسم الصيانة وقطع الغيار
 * - products: spare-part flags (compatible models, grade, technician price, sellable in POS / usable in repair)
 * - repair_tickets: the device lifecycle (intake → quote → repair → ready → delivered | cancelled)
 * - repair_ticket_parts: parts reserved on a ticket (branch_stocks.reserved_quantity) then consumed or released
 * - repair_scraps: parts damaged during the repair (pending → approved | rejected), linked to technician & ticket
 * - sale_invoices.repair_ticket_id / service_total: the final repair invoice (labor + consumed parts)
 * - payments.repair_ticket_id: deposits taken on a ticket (and the payments of its final invoice)
 * - sale_items.warranty_terms: warranty terms printed on the receipt
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_spare_part')->default(false)->after('tracks_imei')->index();
            $table->string('compatible_models', 500)->nullable()->after('is_spare_part');
            $table->string('part_grade', 20)->nullable()->after('compatible_models'); // original | refurbished | aftermarket
            $table->decimal('technician_price', 14, 3)->nullable()->after('min_sale_price');
            $table->boolean('sellable_in_pos')->default(true)->after('part_grade');
            $table->boolean('usable_in_repair')->default(true)->after('sellable_in_pos');
        });

        Schema::create('repair_tickets', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('customer_name', 120);
            $table->string('customer_phone', 30)->nullable()->index();
            $table->string('device_type', 20)->default('phone'); // phone | tablet | laptop | watch | other
            $table->string('device_model', 120);
            $table->string('imei', 40)->nullable()->index();
            $table->string('imei2', 40)->nullable()->index();
            $table->string('serial', 60)->nullable()->index();
            $table->string('passcode', 60)->nullable();
            $table->text('issue');
            $table->json('checklist')->nullable();   // {screen: ok|fault|na, touch, network, battery, fingerprint, ...}
            $table->string('accessories')->nullable();
            $table->json('photos')->nullable();      // [{path}|{media_id}]
            $table->text('diagnosis')->nullable();   // inspection summary sent with the quote
            $table->foreignId('technician_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete(); // opened by
            $table->string('status', 20)->default('received')->index();
            $table->decimal('labor', 14, 3)->default(0);
            $table->decimal('discount', 14, 3)->default(0);
            $table->decimal('deposit', 14, 3)->default(0);       // net deposit held on the ticket
            $table->date('promised_at')->nullable();
            $table->uuid('public_token')->unique();
            $table->timestamp('quote_sent_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('approved_via', 10)->nullable();      // link | staff
            $table->string('customer_decision', 10)->nullable(); // approved | rejected (from the quote link)
            $table->timestamp('customer_decided_at')->nullable();
            $table->unsignedSmallInteger('warranty_days')->nullable();
            $table->string('warranty_terms', 500)->nullable();
            $table->date('warranty_start')->nullable();
            $table->date('warranty_end')->nullable();
            $table->foreignId('sale_invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('delivered_at')->nullable();
            $table->foreignId('delivered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'status']);
            $table->index(['branch_id', 'created_at']);
        });

        Schema::create('repair_ticket_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repair_ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 14, 3);
            $table->decimal('unit_price', 14, 3);
            $table->decimal('unit_cost', 14, 3)->default(0); // estimate while reserved, fixed on consumption
            $table->string('status', 20)->default('reserved'); // reserved | consumed | released
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();       // added by
            $table->foreignId('technician_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();
            $table->index(['repair_ticket_id', 'status']);
        });

        Schema::create('repair_scraps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repair_ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('repair_ticket_part_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 14, 3);
            $table->decimal('unit_cost', 14, 3)->default(0);
            $table->string('status', 20)->default('pending'); // pending | approved | rejected
            $table->string('reason');
            $table->foreignId('technician_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();        // reported by
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_notes')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'status']);
        });

        Schema::table('sale_invoices', function (Blueprint $table) {
            $table->foreignId('repair_ticket_id')->nullable()->after('source')->constrained()->nullOnDelete();
            $table->decimal('service_total', 14, 3)->default(0)->after('subtotal'); // repair labor (in subtotal)
        });
        Schema::table('sale_items', function (Blueprint $table) {
            $table->string('warranty_terms', 500)->nullable();
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('repair_ticket_id')->nullable()->constrained()->nullOnDelete();
        });

        (new \Database\Seeders\PermissionSeeder())->run();
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $t) => $t->dropConstrainedForeignId('repair_ticket_id'));
        Schema::table('sale_items', fn (Blueprint $t) => $t->dropColumn('warranty_terms'));
        Schema::table('sale_invoices', function (Blueprint $t) {
            $t->dropConstrainedForeignId('repair_ticket_id');
            $t->dropColumn('service_total');
        });
        Schema::dropIfExists('repair_scraps');
        Schema::dropIfExists('repair_ticket_parts');
        Schema::dropIfExists('repair_tickets');
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['is_spare_part']);
            $table->dropColumn(['is_spare_part', 'compatible_models', 'part_grade', 'technician_price', 'sellable_in_pos', 'usable_in_repair']);
        });
    }
};
