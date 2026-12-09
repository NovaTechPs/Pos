<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The code a manager gives an employee for opening previous invoices in the cashier app. Only a salted
     * hash is kept; the app checks it on the device, so it works without internet.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('invoice_pin_salt', 32)->nullable();
            $table->string('invoice_pin_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['invoice_pin_salt', 'invoice_pin_hash']);
        });
    }
};
