<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/** Idempotent: safe to re-run after adding permissions to config/permissions.php */
class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        $added = [];
        foreach (config('permissions.catalogue') as $key => [$group, $name, $sensitive]) {
            $p = Permission::updateOrCreate(['key' => $key], ['group' => $group, 'name' => $name, 'is_sensitive' => $sensitive]);
            if ($p->wasRecentlyCreated) {
                $added[] = $key;
            }
        }

        $all = Permission::all();

        foreach (config('permissions.roles') as $slug => $def) {
            $role = Role::updateOrCreate(['slug' => $slug], [
                'name' => $def['name'], 'level' => $def['level'], 'all_branches' => $def['all_branches'], 'is_system' => true,
            ]);

            $keys = collect();
            foreach ($def['permissions'] as $rule) {
                if ($rule === '*') {
                    $keys = $keys->merge($all->pluck('key'));
                } elseif (str_starts_with($rule, '!')) {
                    $keys = $keys->reject(fn ($k) => $k === substr($rule, 1));
                } else {
                    $keys->push($rule);
                }
            }

            $perms = $all->whereIn('key', $keys->unique());
            if ($slug === Role::CASHIER) {
                $perms = $perms->where('is_sensitive', false); // hard rule
            }

            // Only on first creation, so owner customisations are not overwritten
            if ($role->wasRecentlyCreated || $role->permissions()->doesntExist()) {
                $role->permissions()->sync($perms->pluck('id'));
            } elseif ($added) {
                // Permissions introduced by an update: grant them to the roles whose defaults include them
                $role->permissions()->syncWithoutDetaching($perms->whereIn('key', $added)->pluck('id'));
            }
        }
    }
}
