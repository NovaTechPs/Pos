<?php

use App\Models\Tenant;
use App\Services\CustomerOrderBook;
use App\Services\PartyBalanceCheck;
use App\Services\RecurringTaskGenerator;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('branch-sync:push')
    ->everyTenSeconds()
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn (): bool => config('branch-sync.mode') === 'edge');

Schedule::command('branch-sync:pull')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn (): bool => config('branch-sync.mode') === 'edge');

// Where a scheduler runs, check every store's party balances against their statements each week
// (the central server also starts this check from the owner's dashboard when it is due).
Schedule::call(fn () => Tenant::query()->pluck('id')
    ->each(fn (int $tenantId) => app(PartyBalanceCheck::class)->run($tenantId)))
    ->weekly()
    ->name('party-balance-check')
    ->withoutOverlapping()
    ->when(fn (): bool => config('branch-sync.mode') !== 'edge');

// Staff orders waiting for their goods turn ready as the stock comes in (purchases, transfers, counts…),
// which also sends the «طلبية جاهزة» notice; the orders page checks them too when it is opened.
Schedule::call(fn () => app(CustomerOrderBook::class)->refreshAll())
    ->everyFiveMinutes()
    ->name('customer-orders-ready')
    ->withoutOverlapping()
    ->when(fn (): bool => config('branch-sync.mode') !== 'edge');

// Create today's recurring employee tasks shortly after midnight (the tasks page also does this
// when it is opened, so stores without a running scheduler still get them).
Schedule::call(fn () => Tenant::query()->pluck('id')
    ->each(fn (int $tenantId) => app(RecurringTaskGenerator::class)->generate($tenantId)))
    ->dailyAt('00:05')
    ->name('recurring-employee-tasks')
    ->withoutOverlapping()
    ->when(fn (): bool => config('branch-sync.mode') !== 'edge');

// On the first of each month, send linked customers last month's account statement on Telegram.
Schedule::command('telegram:monthly-statements')
    ->monthlyOn(1, '09:00')
    ->withoutOverlapping()
    ->when(fn (): bool => config('branch-sync.mode') !== 'edge' && ! config('app.desktop'));

// The owner's weekly report every Saturday morning, and the monthly report on the first.
Schedule::command('telegram:period-report week')
    ->weeklyOn(6, '08:00')
    ->withoutOverlapping()
    ->when(fn (): bool => config('branch-sync.mode') !== 'edge' && ! config('app.desktop'));
Schedule::command('telegram:period-report month')
    ->monthlyOn(1, '08:30')
    ->withoutOverlapping()
    ->when(fn (): bool => config('branch-sync.mode') !== 'edge' && ! config('app.desktop'));

// Remind linked customers of unpaid balances, in stores that turned the reminder on.
Schedule::command('telegram:debt-reminders')
    ->dailyAt('10:00')
    ->withoutOverlapping()
    ->when(fn (): bool => config('branch-sync.mode') !== 'edge' && ! config('app.desktop'));

// Where a scheduler runs, upload and verify the daily backup at night. On Render, a Cron Job
// service runs `php artisan backup:daily` once a day instead.
Schedule::command('backup:daily')
    ->dailyAt('02:30')
    ->withoutOverlapping()
    ->when(fn (): bool => config('branch-sync.mode') !== 'edge' && (bool) config('backup.daily_schedule'));
