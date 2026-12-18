<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Databases created before 2026-10-28 lack this key, which the original table only gained later. SQLite then
     * refuses every change to a branch, because user_price_branches and role_price_branches refer to it.
     */
    public function up(): void
    {
        if (Schema::hasIndex('branches', ['tenant_id', 'id'], 'unique')) {
            return;
        }

        Schema::table('branches', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id']);
        });
    }

    /** The key belongs to the original table, so it stays. */
    public function down(): void {}
};
