<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Customer landline / second number (phone = mobile, used for WhatsApp). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('phone_alt', 30)->nullable()->after('phone');
            $table->index('phone_alt');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex(['phone_alt']);
            $table->dropColumn('phone_alt');
        });
    }
};
