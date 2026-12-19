<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('phone', 30)->nullable();
            $table->string('email')->nullable();
            $table->string('address')->nullable();
            $table->decimal('balance', 14, 3)->default(0); // amount we owe the supplier
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('phone', 30)->nullable()->unique();
            $table->string('email')->nullable();
            $table->string('civil_id', 30)->nullable();
            $table->string('address')->nullable();
            $table->decimal('balance', 14, 3)->default(0);       // > 0 : customer owes us (receivable)
            $table->decimal('credit_limit', 14, 3)->nullable();  // null = unlimited
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete(); // registered at
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index('name');
            $table->index('balance');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customers');
        Schema::dropIfExists('suppliers');
    }
};
