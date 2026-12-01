<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

return new class extends Migration
{
    /**
     * Delivery fees are now only a note on the invoice and never enter an account, so the stored
     * balance of every party with delivery invoices is set once to its statement. Each change is
     * logged in party_balance_corrections; nothing else is touched.
     */
    public function up(): void
    {
        Artisan::call('parties:reconcile-balances', ['--delivery' => true, '--fix' => true, '--reason' => 'delivery-fee-as-note-2026-12-01']);
    }

    /**
     * The previous balances stay in party_balance_corrections; they are not restored automatically.
     */
    public function down(): void {}
};
