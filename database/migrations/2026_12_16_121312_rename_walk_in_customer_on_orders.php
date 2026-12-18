<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Invoices without a registered customer carry one name, «زبون نقدي», instead of the three the screens used to store. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('orders')
            ->whereNull('customer_id')
            ->whereIn('customer_name', ['زبون عام', 'زبون عابر', 'زبون جملة عابر'])
            ->update(['customer_name' => 'زبون نقدي']);
    }

    /** The previous name of each invoice is not kept, so the rename stays. */
    public function down(): void
    {
        //
    }
};
