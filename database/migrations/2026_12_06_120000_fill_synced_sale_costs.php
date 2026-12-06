<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

return new class extends Migration
{
    /**
     * Sales synced from a branch device with cost 0 for a product that has a cost are given the
     * product's cost once, so the reports stop counting their whole price as profit. Each change
     * is written to the log.
     */
    public function up(): void
    {
        Artisan::call('orders:fill-synced-costs', ['--fix' => true]);
    }

    /**
     * The costs were 0 before; they are not cleared again.
     */
    public function down(): void {}
};
