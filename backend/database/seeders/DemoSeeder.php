<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Seeder;

/** Demo data for development: php artisan db:seed --class=DemoSeeder */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $b1 = Branch::firstOrCreate(['code' => 'B01'], ['name' => 'الفرع الرئيسي']);
        $b2 = Branch::firstOrCreate(['code' => 'B02'], ['name' => 'فرع حولي']);

        $roles = Role::pluck('id', 'slug');
        User::firstOrCreate(['username' => 'manager'], ['name' => 'مدير الشركة', 'password' => 'password123', 'role_id' => $roles['company_manager']]);
        User::firstOrCreate(['username' => 'b2manager'], ['name' => 'رئيس فرع حولي', 'password' => 'password123', 'role_id' => $roles['branch_manager'], 'branch_id' => $b2->id]);
        User::firstOrCreate(['username' => 'cashier1'], ['name' => 'كاشير 1', 'password' => 'password123', 'role_id' => $roles['cashier'], 'branch_id' => $b1->id]);

        $phones = Category::firstOrCreate(['name' => 'هواتف']);
        $acc = Category::firstOrCreate(['name' => 'إكسسوارات']);

        Product::firstOrCreate(['barcode' => '1000000000001'], ['name' => 'iPhone 16 Pro 256GB', 'category_id' => $phones->id, 'sale_price' => 380, 'min_sale_price' => 350, 'tracks_imei' => true]);
        Product::firstOrCreate(['barcode' => '1000000000002'], ['name' => 'Samsung S25 Ultra', 'category_id' => $phones->id, 'sale_price' => 360, 'tracks_imei' => true]);
        Product::firstOrCreate(['barcode' => '2000000000001'], ['name' => 'شاحن 20W', 'category_id' => $acc->id, 'sale_price' => 5, 'alert_quantity' => 10]);
        Product::firstOrCreate(['barcode' => '2000000000002'], ['name' => 'كفر سيليكون', 'category_id' => $acc->id, 'sale_price' => 2.5, 'alert_quantity' => 20]);

        Supplier::firstOrCreate(['name' => 'مورد الأجهزة'], ['phone' => '96550000000']);
        Customer::firstOrCreate(['phone' => '96599999999'], ['name' => 'عميل تجريبي', 'credit_limit' => 500]);
    }
}
