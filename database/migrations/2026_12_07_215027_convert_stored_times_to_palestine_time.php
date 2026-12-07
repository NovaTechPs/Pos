<?php

use App\Services\StoredTimeShift;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Until now the application ran on UTC, so every saved time is two or three hours behind the
     * shop clock. The application now runs on Palestine time (config app.timezone); the saved
     * times are moved to it once, so old invoices, vouchers and shifts keep their real time.
     */
    public function up(): void
    {
        app(StoredTimeShift::class)->shift('UTC', config('app.timezone'));
    }

    /**
     * Moves the saved times back to UTC. Run it only together with setting app.timezone back to UTC.
     */
    public function down(): void
    {
        app(StoredTimeShift::class)->shift(config('app.timezone'), 'UTC');
    }
};
