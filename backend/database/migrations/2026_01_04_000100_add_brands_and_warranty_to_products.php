<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Brands + product warranty (period, unit, type). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brands', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('brand_id')->nullable()->after('category_id')->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('warranty_period')->nullable()->after('tracks_imei'); // null = no warranty
            $table->string('warranty_unit', 10)->nullable()->after('warranty_period');       // days | months
            $table->string('warranty_type', 10)->nullable()->after('warranty_unit');         // local | agent | store
            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['is_active']);
            $table->dropConstrainedForeignId('brand_id');
            $table->dropColumn(['warranty_period', 'warranty_unit', 'warranty_type']);
        });
        Schema::dropIfExists('brands');
    }
};
