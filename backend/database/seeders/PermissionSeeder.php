<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Idempotent: safe to re-run after adding permissions to config/permissions.php (migrations and every in-app update do).
 * The catalogue is read from the file, not from config(): during an in-app update the process still runs with the
 * cached config of the OLD release (bootstrap/cache/config.php), where the new keys do not exist yet.
 */
class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        $config = require config_path('permissions.php');

        DB::transaction(function () use ($config) {
            $added = [];
            foreach ($config['catalogue'] as $key => [$group, $name, $sensitive]) {
                $p = Permission::updateOrCreate(['key' => $key], ['group' => $group, 'name' => $name, 'is_sensitive' => $sensitive]);
                if ($p->wasRecentlyCreated) {
                    $added[] = $key;
                }
            }

            $all = Permission::all();

            foreach ($config['roles'] as $slug => $def) {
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

                // Defaults only when the role is created, so owner customisations are not overwritten
                // (a role the owner emptied stays empty)
                if ($role->wasRecentlyCreated) {
                    $role->permissions()->sync($perms->pluck('id'));
                } elseif ($added) {
                    // Permissions introduced by an update: grant them to the roles whose defaults include them
                    $role->permissions()->syncWithoutDetaching($perms->whereIn('key', $added)->pluck('id'));
                }
            }
        });
    }
}
