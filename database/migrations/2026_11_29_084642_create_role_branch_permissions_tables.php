<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Permissions per branch for a job (role): in each branch added to the job, its employees have that
     * branch's own permissions instead of the job's default ones, and may switch to work there.
     */
    public function up(): void
    {
        Schema::create('role_branches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['role_id', 'branch_id']);
        });

        Schema::create('role_branch_permission', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained()->cascadeOnDelete();
            $table->unique(['role_branch_id', 'permission_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('role_branch_permission');
        Schema::dropIfExists('role_branches');
    }
};
