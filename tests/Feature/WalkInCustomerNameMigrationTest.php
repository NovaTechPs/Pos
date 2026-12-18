<?php

use App\Models\Branch;
use App\Models\Party;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

test('old walk-in names become one name while registered customers and typed names stay', function (): void {
    $tenant = Tenant::query()->create(['name' => 'Walk-in tenant']);
    $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'Main']);
    $customer = Party::query()->create(['tenant_id' => $tenant->id, 'name' => 'زبون عام', 'type' => 'customer']);
    $insert = fn (string $number, ?string $name, ?int $customerId = null): int => DB::table('orders')->insertGetId([
        'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'invoice_number' => $number, 'type' => 'pos', 'status' => 'completed',
        'customer_id' => $customerId, 'customer_name' => $name, 'subtotal' => 25, 'total' => 25, 'paid_amount' => 25,
        'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-01 10:00:00',
    ]);
    $renamed = [$insert('W-1', 'زبون عام'), $insert('W-2', 'زبون عابر'), $insert('W-3', 'زبون جملة عابر')];
    $kept = [$insert('W-4', 'زبون نقدي'), $insert('W-5', 'محمد'), $insert('W-6', null), $insert('W-7', 'زبون عام', $customer->id)];
    $before = DB::table('orders')->orderBy('id')->get()->keyBy('id');

    $migration = require database_path('migrations/2026_12_16_121312_rename_walk_in_customer_on_orders.php');
    $migration->up();
    $migration->up();

    $after = DB::table('orders')->orderBy('id')->get()->keyBy('id');
    foreach ($renamed as $id) {
        expect((array) $after[$id])->toBe([...(array) $before[$id], 'customer_name' => 'زبون نقدي']);
    }
    foreach ($kept as $id) {
        expect((array) $after[$id])->toBe((array) $before[$id]);
    }
});
