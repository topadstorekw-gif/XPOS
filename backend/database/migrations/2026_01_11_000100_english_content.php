<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** English names / descriptions for dynamic content (shown when the request is in English, Arabic otherwise). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('name_en')->nullable()->after('name');
            $table->text('description_en')->nullable()->after('description');
        });
        Schema::table('categories', function (Blueprint $table) {
            $table->string('name_en')->nullable()->after('name');
        });

        DB::table('categories')->where('name', 'قسم المستعمل')->whereNull('name_en')->update(['name_en' => 'Used devices']);
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['name_en', 'description_en']));
        Schema::table('categories', fn (Blueprint $table) => $table->dropColumn('name_en'));
    }
};
