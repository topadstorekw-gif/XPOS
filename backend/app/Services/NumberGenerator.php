<?php

namespace App\Services;

use App\Models\Branch;
use Illuminate\Support\Facades\DB;

/** Gap-free sequential document numbers per branch & year, e.g. PUR-B01-2026-000123; sale invoices: short numeric (invoice()) */
class NumberGenerator
{
    public function next(string $prefix, ?Branch $branch = null): string
    {
        $key = implode('-', array_filter([$prefix, $branch?->code, now()->format('Y')]));

        return $key.'-'.str_pad((string) $this->bump($key, 0), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Sale invoice number: short and numeric (6 digits, growing to 7–8), e.g. 100245.
     * One counter for the whole company because invoice numbers are unique across branches;
     * the branch is shown next to it. Invoices issued before keep their old SAL-… number.
     */
    public function invoice(): string
    {
        return (string) $this->bump('INV', 100000);
    }

    /** Locked increment of one counter; a new counter starts right after $start. */
    protected function bump(string $key, int $start): int
    {
        return DB::transaction(function () use ($key, $start) {
            $row = DB::table('sequences')->where('key', $key)->lockForUpdate()->first();

            if (! $row) {
                $value = $start + 1;
                DB::table('sequences')->insert(['key' => $key, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
            } else {
                $value = $row->value + 1;
                DB::table('sequences')->where('key', $key)->update(['value' => $value, 'updated_at' => now()]);
            }

            return (int) $value;
        });
    }
}
