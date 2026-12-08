<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Product;
use App\Models\Tenant;
use App\Services\StoredTimeShift;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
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

test('stock movements are shifted although their guard forbids changes, and the guard stays in place', function (): void {
    $tenant = Tenant::create(['name' => 'متجر الوقت']);
    $branch = Branch::create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $product = Product::create(['tenant_id' => $tenant->id, 'name' => 'صنف', 'cost_price' => 1]);
    BranchProduct::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'retail_price' => 2, 'stock_quantity' => 5]);
    $savedAt = (string) DB::table('stock_movements')->value('created_at');
    expect(fn () => DB::table('stock_movements')->update(['created_at' => $savedAt]))->toThrow(QueryException::class);

    app(StoredTimeShift::class)->shift('UTC', 'Asia/Hebron');

    expect((string) DB::table('stock_movements')->value('created_at'))
        ->toBe(Carbon::parse($savedAt, 'UTC')->setTimezone('Asia/Hebron')->format('Y-m-d H:i:s'))
        ->and(DB::table('stock_movements')->count())->toBe(1)
        ->and(fn () => DB::table('stock_movements')->update(['created_at' => $savedAt]))->toThrow(QueryException::class);
});

test('times saved after the application already ran on Palestine time stay as they are', function (): void {
    Schema::create('time_shift_probes', function (Blueprint $table): void {
        $table->id();
        $table->timestamp('created_at')->nullable();
    });
    // Deployed at 20:00 UTC (22:00 in Palestine): older rows are UTC, newer ones already local.
    DB::table('time_shift_probes')->insert([
        ['created_at' => '2026-12-07 19:55:00'],
        ['created_at' => '2026-12-07 22:05:00'],
    ]);

    app(StoredTimeShift::class)->shift('UTC', 'Asia/Hebron', '2026-12-07 21:00:00');

    expect(DB::table('time_shift_probes')->orderBy('id')->pluck('created_at')->all())
        ->toBe(['2026-12-07 21:55:00', '2026-12-07 22:05:00']);
    expect(fn () => app(StoredTimeShift::class)->shift('UTC', 'Asia/Hebron', '7/12/2026'))
        ->toThrow(InvalidArgumentException::class);
});

test('shifting to the same timezone changes nothing', function (): void {
    expect(app(StoredTimeShift::class)->shift('UTC', 'UTC'))->toBe([]);
});
