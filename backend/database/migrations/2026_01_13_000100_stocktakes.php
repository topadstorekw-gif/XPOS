<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الجرد (stocktake)
 * - stocktakes: counting → submitted → approved | cancelled; open_branch_id is unique and filled only while the
 *   stocktake is open, so a branch can never have two open ones; the totals are stored on approval
 * - stocktake_items: one row per product. system_qty = the branch quantity at the moment of the count (the baseline),
 *   baseline_movement_id = the last stock movement at that moment (a later one while counting → moved)
 * - stocktake_devices: one row per device: expected (not scanned) | found | unexpected; result is fixed on closing
 * - product_imeis.serial index: devices are scanned by serial too
 */
return new class extends Migration
{
    private const SERIAL_INDEX = 'xp_product_imeis_serial_idx';

    public function up(): void
    {
        Schema::create('stocktakes', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('open_branch_id')->nullable()->unique(); // = branch_id while counting / submitted
            $table->foreignId('user_id')->constrained()->restrictOnDelete();    // started by
            $table->string('status', 20)->default('counting'); // counting | submitted | approved | cancelled
            $table->string('scope', 20)->default('all');       // all | category | used | parts
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('approval_notes')->nullable();
            $table->boolean('uncounted_as_zero')->default(false);
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason')->nullable();
            // Final totals (null while open: computed live)
            $table->decimal('missing_qty', 14, 3)->nullable();
            $table->decimal('extra_qty', 14, 3)->nullable();
            $table->decimal('missing_cost', 14, 3)->nullable();
            $table->decimal('extra_cost', 14, 3)->nullable();
            $table->decimal('net_cost', 14, 3)->nullable();
            $table->unsignedInteger('uncounted')->nullable();
            $table->unsignedInteger('reserved_missing')->nullable();
            $table->unsignedInteger('moved')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'status']);
        });

        Schema::create('stocktake_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stocktake_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->boolean('tracks_imei')->default(false);
            $table->decimal('expected_qty', 14, 3)->default(0);  // snapshot at the start
            $table->decimal('counted_qty', 14, 3)->nullable();   // null = not counted; IMEI products: 0 = "none found"
            $table->decimal('system_qty', 14, 3)->nullable();    // branch quantity at the moment of the count
            $table->unsignedInteger('scanned_devices')->default(0);
            $table->unsignedBigInteger('baseline_movement_id')->nullable();
            $table->boolean('moved')->default(false);
            $table->decimal('unit_cost', 14, 3)->default(0);
            $table->foreignId('counted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('counted_at')->nullable();
            $table->timestamps();
            $table->unique(['stocktake_id', 'product_id']);
        });

        Schema::create('stocktake_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stocktake_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stocktake_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('product_imei_id')->nullable()->constrained()->nullOnDelete();
            $table->string('code', 64);                          // IMEI1 of a registered device, else the scanned code
            $table->boolean('in_snapshot')->default(false);      // was in the branch when the stocktake started
            $table->string('state', 12)->default('expected');    // expected (not scanned) | found | unexpected
            $table->string('reason', 20)->nullable();            // unexpected: unknown | sold | other_branch | status
            $table->string('reason_status', 20)->nullable();     // the device status when it was scanned
            $table->foreignId('reason_branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('result', 12)->nullable();            // fixed on closing: missing | reserved
            $table->decimal('cost', 14, 3)->default(0);
            $table->foreignId('scanned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('scanned_at')->nullable();
            $table->timestamps();
            $table->unique(['stocktake_id', 'code']);
            $table->index(['stocktake_id', 'state']);
        });

        if (! Schema::hasIndex('product_imeis', self::SERIAL_INDEX)) {
            Schema::table('product_imeis', fn (Blueprint $t) => $t->index('serial', self::SERIAL_INDEX));
        }

        (new \Database\Seeders\PermissionSeeder())->run();
    }

    public function down(): void
    {
        if (Schema::hasIndex('product_imeis', self::SERIAL_INDEX)) {
            Schema::table('product_imeis', fn (Blueprint $t) => $t->dropIndex(self::SERIAL_INDEX));
        }
        Schema::dropIfExists('stocktake_devices');
        Schema::dropIfExists('stocktake_items');
        Schema::dropIfExists('stocktakes');
    }
};
