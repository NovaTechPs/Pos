<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A purchase invoice saved on a desktop device keeps the same identifier on the central server, so it is never saved twice. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('purchases', 'sync_uuid')) {
            Schema::table('purchases', function (Blueprint $table): void {
                $table->uuid('sync_uuid')->nullable()->unique();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('purchases', 'sync_uuid')) {
            Schema::table('purchases', function (Blueprint $table): void {
                $table->dropUnique(['sync_uuid']);
                $table->dropColumn('sync_uuid');
            });
        }
    }
};
