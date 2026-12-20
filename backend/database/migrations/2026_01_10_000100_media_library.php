<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Media library: folders + files per branch, or a shared library (branch_id null) for all branches. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_folders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete(); // null = shared library
            $t->foreignId('parent_id')->nullable()->constrained('media_folders')->cascadeOnDelete();
            $t->string('name', 60);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['branch_id', 'parent_id']);
        });

        Schema::create('media_files', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('folder_id')->nullable()->constrained('media_folders')->cascadeOnDelete(); // null = root
            $t->string('name', 120);
            $t->string('disk', 10)->default('public'); // images: public (random names) · PDF: local (private)
            $t->string('path');
            $t->string('mime', 60);
            $t->unsignedInteger('size')->default(0);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['branch_id', 'folder_id']);
        });

        // the receipt / invoice of an expense (direct upload or from the library), private disk
        Schema::table('expenses', function (Blueprint $t) {
            $t->string('attachment_path')->nullable();
            $t->string('attachment_name')->nullable();
        });

        // media.* permissions from config/permissions.php to the roles whose defaults include them
        if (Schema::hasTable('roles') && DB::table('roles')->exists()) {
            (new \Database\Seeders\PermissionSeeder())->run();
        }
    }

    public function down(): void
    {
        Schema::table('expenses', fn (Blueprint $t) => $t->dropColumn(['attachment_path', 'attachment_name']));
        Schema::dropIfExists('media_files');
        Schema::dropIfExists('media_folders');
        DB::table('permissions')->where('key', 'like', 'media.%')->delete();
    }
};
