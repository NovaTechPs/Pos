<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Whether the printed invoices of a customer or supplier show the account balance; shown until it is turned off. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('parties', 'show_balance_on_invoices')) {
            Schema::table('parties', function (Blueprint $table): void {
                $table->boolean('show_balance_on_invoices')->default(true);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('parties', 'show_balance_on_invoices')) {
            Schema::table('parties', function (Blueprint $table): void {
                $table->dropColumn('show_balance_on_invoices');
            });
        }
    }
};
