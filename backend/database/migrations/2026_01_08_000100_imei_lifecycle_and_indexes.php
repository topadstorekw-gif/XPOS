<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 1) IMEI statuses → the standard lifecycle names.
 * 2) Indexes for the hot filters (branch, product, status, numbers, dates, licence status).
 *    Only added when missing, so it is safe on any existing install.
 */
return new class extends Migration
{
    private const RENAME = [
        'in_transit' => 'reserved_transfer',
        'reserved' => 'reserved_app',
        'inspection' => 'returned_inspect',
        'returned' => 'returned_inspect',
    ];

    private const INDEXES = [
        'product_imeis' => [['status'], ['branch_id', 'product_id', 'status']],
        'products' => [['barcode'], ['is_active']],
        'branch_stocks' => [['branch_id', 'product_id']],
        'sale_invoices' => [['number'], ['branch_id', 'created_at'], ['customer_id'], ['status'], ['created_at']],
        'sale_items' => [['product_id']],
        'purchase_invoices' => [['number'], ['supplier_id'], ['branch_id', 'created_at'], ['status']],
        'stock_movements' => [['product_id', 'branch_id'], ['created_at']],
        'stock_transfers' => [['status'], ['to_branch_id', 'status']],
        'payments' => [['cash_session_id'], ['created_at']],
        'customers' => [['phone']],
        'suppliers' => [['phone']],
        'imei_histories' => [['product_imei_id', 'created_at']],
        'expenses' => [['branch_id', 'expense_date']],
        'licenses' => [['status']],
    ];

    public function up(): void
    {
        foreach (self::RENAME as $old => $new) {
            DB::table('product_imeis')->where('status', $old)->update(['status' => $new]);
        }

        foreach (self::INDEXES as $table => $sets) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($sets as $cols) {
                if (array_diff($cols, Schema::getColumnListing($table)) || $this->covered($table, $cols)) {
                    continue;
                }
                Schema::table($table, fn (Blueprint $t) => $t->index($cols, $this->name($table, $cols)));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $sets) {
            foreach ($sets as $cols) {
                if (Schema::hasTable($table) && Schema::hasIndex($table, $this->name($table, $cols))) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropIndex($this->name($table, $cols)));
                }
            }
        }
        foreach (['reserved_transfer' => 'in_transit', 'reserved_app' => 'reserved', 'returned_inspect' => 'inspection'] as $new => $old) {
            DB::table('product_imeis')->where('status', $new)->update(['status' => $old]);
        }
    }

    private function name(string $table, array $cols): string
    {
        return 'xp_'.$table.'_'.implode('_', $cols).'_idx';
    }

    /** An index (or unique) already starts with these columns. */
    private function covered(string $table, array $cols): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (array_slice($index['columns'], 0, count($cols)) === $cols) {
                return true;
            }
        }

        return false;
    }
};
