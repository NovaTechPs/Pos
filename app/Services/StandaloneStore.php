<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\TenantRoleSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The standalone desktop mode: the device is the store's only server, works without internet and is never
 * synchronized. The store, its first branch and its owner are created on the device the first time it opens.
 */
class StandaloneStore
{
    public function __construct(private StandaloneLicense $license) {}

    public function enabled(): bool
    {
        return config('branch-sync.mode') === 'standalone';
    }

    public function needsSetup(): bool
    {
        return $this->enabled() && ! Tenant::query()->exists();
    }

    /**
     * Whether the request comes from the main device itself, not from another device on the shop's network.
     * Reads the connection's own address, which request headers cannot change.
     */
    public function onMainDevice(Request $request): bool
    {
        return in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true);
    }

    /**
     * Creates the store with every feature, its first branch and its owner, and starts the trial.
     *
     * @param  array{store_name: string, branch_name: string, owner_name: string, email: string, password: string}  $data
     */
    public function create(array $data): User
    {
        $owner = DB::transaction(function () use ($data): User {
            app(PermissionSeeder::class)->run();
            $plan = Plan::query()->firstOrCreate(['slug' => 'standalone'], ['name' => 'النسخة المستقلة', 'price' => 0]);
            foreach (['pos_system' => '1', 'products_limit' => '-1'] as $key => $value) {
                PlanFeature::query()->firstOrCreate(['plan_id' => $plan->id, 'feature_key' => $key], ['value' => $value]);
            }
            $tenant = Tenant::query()->create(['name' => $data['store_name'], 'plan_id' => $plan->id, 'is_active' => true]);
            $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => $data['branch_name'], 'type' => 'branch']);
            app(TenantRoleSeeder::class)->run($tenant->id);

            $owner = User::query()->create([
                'name' => $data['owner_name'], 'email' => strtolower($data['email']), 'password' => $data['password'],
                'type' => 'tenant_user', 'is_owner' => true, 'is_active' => true,
                'tenant_id' => $tenant->id, 'branch_id' => $branch->id,
            ]);
            $owner->forceFill(['email_verified_at' => now()])->save();
            $tenant->owner()->associate($owner)->save();

            return $owner;
        });
        $this->license->startTrial();

        return $owner;
    }
}
