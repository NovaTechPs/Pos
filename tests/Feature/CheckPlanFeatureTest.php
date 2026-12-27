<?php

use App\Http\Middleware\CheckPlanFeature;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    Route::middleware(CheckPlanFeature::class.':online_store')->get('/plan-feature-check', fn (): string => 'open');
});

test('a page tied to a plan feature opens only for staff of a store whose active plan has it', function (?string $feature, bool $active, int $status): void {
    $plan = $feature === null ? null : Plan::query()->forceCreate(['name' => 'Plan', 'slug' => 'plan', 'is_active' => $active]);
    $plan?->features()->create(['feature_key' => $feature]);
    $store = Tenant::query()->create(['name' => 'Store', 'is_active' => true, 'plan_id' => $plan?->id]);

    $this->actingAs(User::factory()->create(['tenant_id' => $store->id]))->get('/plan-feature-check')->assertStatus($status);
})->with([
    'the plan has it' => ['online_store', true, 200],
    'the plan lacks it' => ['pos_system', true, 403],
    'the plan has ended' => ['online_store', false, 403],
    'the store has no plan' => [null, true, 403],
]);

test('a page tied to a plan feature stays closed to visitors', function (): void {
    $this->get('/plan-feature-check')->assertForbidden();
});
