<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('licenses', function (Blueprint $table) {
            $table->id();
            $table->string('key', 64)->unique();
            $table->string('customer_name');
            $table->string('customer_email')->nullable();
            $table->string('customer_phone', 30)->nullable();
            $table->string('domain');                       // e.g. shop.com (covers sub-domains) or * (any)
            $table->string('plan', 20);                     // monthly, yearly, lifetime
            $table->string('status', 20)->default('active'); // active, suspended, expired
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();    // null = lifetime
            $table->unsignedInteger('max_branches')->default(1);
            $table->unsignedInteger('max_users')->nullable();
            $table->unsignedInteger('max_instances')->default(1); // installations allowed
            $table->json('features')->nullable();
            $table->decimal('price', 12, 3)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('last_check_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['status', 'expires_at']);
        });

        Schema::create('license_activations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('license_id')->constrained()->cascadeOnDelete();
            $table->string('instance_id', 64);
            $table->string('domain');
            $table->string('ip_address', 45)->nullable();
            $table->string('app_version', 20)->nullable();
            $table->string('php_version', 20)->nullable();
            $table->unsignedInteger('branches_count')->default(0);
            $table->boolean('is_blocked')->default(false);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamps();
            $table->unique(['license_id', 'instance_id']);
        });

        Schema::create('license_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('license_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 40); // created, renewed, suspended, activated, verify_denied, ...
            $table->json('data')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('license_events');
        Schema::dropIfExists('license_activations');
        Schema::dropIfExists('licenses');
    }
};
