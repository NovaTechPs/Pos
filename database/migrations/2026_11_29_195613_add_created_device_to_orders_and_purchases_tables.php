<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('created_device', 120)->nullable()->after('created_by');
        });

        Schema::table('purchases', function (Blueprint $table) {
            $table->string('created_device', 120)->nullable()->after('created_by');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('created_device');
        });

        Schema::table('purchases', function (Blueprint $table) {
            $table->dropColumn('created_device');
        });
    }
};
