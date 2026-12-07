<?php

use App\Services\StoredTimeShift;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('the application runs on Palestine time', function (): void {
    expect(config('app.timezone'))->toBe('Asia/Hebron')
        ->and(now()->getTimezone()->getName())->toBe('Asia/Hebron');
});

test('saved UTC times move to Palestine time by the offset of their own season', function (): void {
    Schema::create('time_shift_probes', function (Blueprint $table): void {
        $table->id();
        $table->dateTime('paid_at')->nullable();
        $table->timestamp('printed_at')->nullable();
        $table->date('invoice_date')->nullable();
    });
    DB::table('time_shift_probes')->insert([
        ['paid_at' => '2026-12-07 20:10:00', 'printed_at' => '2026-07-01 12:00:00', 'invoice_date' => '2026-12-07'],
        ['paid_at' => null, 'printed_at' => '2026-12-06 23:30:00', 'invoice_date' => null],
    ]);

    $shifted = app(StoredTimeShift::class)->shift('UTC', 'Asia/Hebron');

    expect($shifted['time_shift_probes'])->toBe(['paid_at', 'printed_at'])
        ->and($shifted)->not->toHaveKey('migrations');

    $rows = DB::table('time_shift_probes')->orderBy('id')->get();
    expect($rows[0]->paid_at)->toBe('2026-12-07 22:10:00')
        ->and($rows[0]->printed_at)->toBe('2026-07-01 15:00:00')
        ->and($rows[0]->invoice_date)->toBe('2026-12-07')
        ->and($rows[1]->paid_at)->toBeNull()
        // Late at night in UTC is already the next day in the shop.
        ->and($rows[1]->printed_at)->toBe('2026-12-07 01:30:00');

    app(StoredTimeShift::class)->shift('Asia/Hebron', 'UTC');

    $rows = DB::table('time_shift_probes')->orderBy('id')->get();
    expect($rows[0]->paid_at)->toBe('2026-12-07 20:10:00')
        ->and($rows[0]->printed_at)->toBe('2026-07-01 12:00:00')
        ->and($rows[1]->printed_at)->toBe('2026-12-06 23:30:00');
});

test('shifting to the same timezone changes nothing', function (): void {
    expect(app(StoredTimeShift::class)->shift('UTC', 'UTC'))->toBe([]);
});
