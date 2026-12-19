<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(PermissionSeeder::class);

        $branch = Branch::firstOrCreate(['code' => 'B01'], ['name' => 'الفرع الرئيسي', 'is_active' => true]);

        User::firstOrCreate(['username' => env('XPOS_OWNER_USERNAME', 'owner')], [
            'name' => env('XPOS_OWNER_NAME', 'Owner'),
            'email' => env('XPOS_OWNER_EMAIL'),
            'password' => env('XPOS_OWNER_PASSWORD', 'ChangeMe@123'),
            'role_id' => Role::where('slug', Role::OWNER)->value('id'),
            'branch_id' => $branch->id,
            'is_active' => true,
        ]);

        if (env('XPOS_SEED_DEMO', false)) {
            $this->call(DemoSeeder::class);
        }
    }
}
