<?php

namespace App\Services;

use App\Models\Branch;
use Illuminate\Support\Facades\DB;

/** Generates gap-free sequential document numbers per branch & year, e.g. SAL-B01-2026-000123 */
class NumberGenerator
{
    public function next(string $prefix, ?Branch $branch = null): string
    {
        $key = implode('-', array_filter([$prefix, $branch?->code, now()->format('Y')]));

        return DB::transaction(function () use ($key) {
            $row = DB::table('sequences')->where('key', $key)->lockForUpdate()->first();

            if (! $row) {
                DB::table('sequences')->insert(['key' => $key, 'value' => 1, 'created_at' => now(), 'updated_at' => now()]);
                $value = 1;
            } else {
                $value = $row->value + 1;
                DB::table('sequences')->where('key', $key)->update(['value' => $value, 'updated_at' => now()]);
            }

            return $key.'-'.str_pad((string) $value, 6, '0', STR_PAD_LEFT);
        });
    }
}
