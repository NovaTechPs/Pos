<?php

namespace Tests;

use Illuminate\Database\Events\DatabaseRefreshed;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    /**
     * PostgreSQL does not take row ids back when a test is rolled back, so in a full run they would sooner or later
     * meet the small numbers that tests choose themselves, as an id or as text typed in a search. It counts from a
     * million instead, and a test gives the same result alone and after all the others.
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();
        $app->make('events')->listen(DatabaseRefreshed::class, function (): void {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("SELECT setval(format('%I.%I', schemaname, sequencename)::regclass, 1000000) FROM pg_sequences WHERE schemaname = current_schema()");
            }
        });

        return $app;
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
