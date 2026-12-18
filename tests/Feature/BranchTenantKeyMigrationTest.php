<?php

use App\Models\Branch;
use App\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('a device database created before the branch key existed can save branches again', function (): void {
    $tenant = Tenant::query()->create(['name' => 'Old device']);
    $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'Main']);
    Schema::table('branches', fn (Blueprint $table) => $table->dropUnique(['tenant_id', 'id']));
    $save = fn (string $name) => DB::table('branches')->updateOrInsert(['id' => $branch->id], ['tenant_id' => $tenant->id, 'name' => $name]);

    expect(fn () => $save('Refused'))->toThrow(QueryException::class, 'foreign key mismatch');

    $migration = require database_path('migrations/2026_12_16_133500_add_missing_tenant_key_to_branches.php');
    $migration->up();
    $migration->up();

    $save('Renamed');
    expect($branch->fresh()->name)->toBe('Renamed')
        ->and(Schema::hasIndex('branches', ['tenant_id', 'id'], 'unique'))->toBeTrue();
})->skip(fn (): bool => DB::getDriverName() !== 'sqlite', 'Only SQLite accepts a link to columns without a unique key.');
