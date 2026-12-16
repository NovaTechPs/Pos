<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What the central server made of an operation (the number a new customer got), kept so a resend answers the same. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('branch_sync_operations', 'result')) {
            Schema::table('branch_sync_operations', function (Blueprint $table): void {
                $table->json('result')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('branch_sync_operations', 'result')) {
            Schema::table('branch_sync_operations', function (Blueprint $table): void {
                $table->dropColumn('result');
            });
        }
    }
};
