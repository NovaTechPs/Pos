<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Old receipts saved without a customer get the customer of their invoice. Statements and balances already
 * count them on that customer, so no balance moves.
 */
return new class extends Migration
{
    public function up(): void
    {
        $invoice = fn (Builder $query): Builder => $query->from('orders')
            ->whereColumn('orders.id', 'payments.order_id')
            ->whereColumn('orders.tenant_id', 'payments.tenant_id')
            ->whereNotNull('orders.customer_id');

        DB::table('payments')
            ->where('type', 'receipt')
            ->whereNull('party_id')
            ->whereExists(fn (Builder $query) => $invoice($query)->selectRaw('1'))
            ->update(['party_id' => $invoice(DB::query())->select('orders.customer_id')]);
    }

    /** Which receipts had no customer is not kept, so the customers stay. */
    public function down(): void
    {
        //
    }
};
