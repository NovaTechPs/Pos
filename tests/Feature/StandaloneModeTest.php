<?php

use App\Models\Branch;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\StandaloneLicense;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function (): void {
    Storage::fake('local');
    $keys = sodium_crypto_sign_keypair();
    config([
        'app.desktop' => true,
        'branch-sync.mode' => 'standalone',
        'standalone.public_key' => base64_encode(sodium_crypto_sign_publickey($keys)),
        'standalone.private_key' => base64_encode(sodium_crypto_sign_secretkey($keys)),
        'standalone.trial_days' => 7,
        'standalone.machine_id' => 'this-computer',
    ]);
});

function createStandaloneStore(): User
{
    Livewire::test('pages::standalone.setup')
        ->set('store_name', 'محل النور')
        ->set('branch_name', 'الفرع الرئيسي')
        ->set('owner_name', 'أحمد')
        ->set('email', 'Owner@Example.com')
        ->set('password', 'Secret-Password-1')
        ->set('password_confirmation', 'Secret-Password-1')
        ->call('create')
        ->assertHasNoErrors()
        ->assertRedirect(route('tenant.dashboard'));

    return User::query()->where('email', 'owner@example.com')->firstOrFail();
}

test('a new standalone device opens the store setup first', function (): void {
    $this->get('/dashboard/pos')->assertRedirect();
    $this->get('/login')->assertRedirect(route('standalone.setup'));
    $this->get(route('standalone.setup'))->assertOk()->assertSee('data-standalone-setup', false);
});

test('the setup creates the store, its branch, roles and owner with every feature and signs the owner in', function (): void {
    $owner = createStandaloneStore();

    $tenant = Tenant::query()->sole();
    expect($tenant->name)->toBe('محل النور')
        ->and($tenant->owner_id)->toBe($owner->id)
        ->and($tenant->hasFeature('pos_system'))->toBeTrue()
        ->and($tenant->getLimit('products_limit'))->toBe('-1')
        ->and($owner->isTenantOwner())->toBeTrue()
        ->and($owner->email_verified_at)->not->toBeNull()
        ->and($owner->branch_id)->toBe(Branch::query()->sole()->id)
        ->and(Role::query()->where('tenant_id', $tenant->id)->pluck('name')->all())
        ->toEqualCanonicalizing(['admin', 'cashier', 'wholesale_employee']);
    $this->assertAuthenticatedAs($owner);

    $this->get(route('standalone.setup'))->assertRedirect();
    $this->actingAs($owner)->get('/dashboard/purchase-invoices')->assertOk()
        ->assertDontSee('data-desktop-central-page', false)
        ->assertSee('data-standalone-license-notice', false);
});

test('the setup validates its fields and is unavailable outside standalone mode', function (): void {
    Livewire::test('pages::standalone.setup')
        ->set('password', 'short')->set('password_confirmation', 'other')
        ->call('create')
        ->assertHasErrors(['store_name', 'owner_name', 'email', 'password']);
    expect(Tenant::query()->exists())->toBeFalse();

    config(['branch-sync.mode' => 'edge']);
    $this->get(route('standalone.setup'))->assertNotFound();
});

test('after the trial the store pages open the activation page, and a code for this computer reopens them', function (): void {
    $owner = createStandaloneStore();
    $this->actingAs($owner);

    $this->travel(6)->days();
    $this->get('/dashboard/pos')->assertOk();
    $this->travel(2)->days();
    $this->get('/dashboard/pos')->assertRedirect(route('standalone.license'));
    $this->get(route('standalone.license'))->assertOk()->assertSee('data-license-expired', false);

    $license = app(StandaloneLicense::class);
    $code = StandaloneLicense::issue($license->machineCode(), CarbonImmutable::today()->addMonths(12));
    Livewire::test('pages::standalone.license')->set('code', " {$code}\n")->call('activate')->assertHasNoErrors()
        ->assertSet('successMessage', 'تم التفعيل. الاشتراك يعمل حتى '.CarbonImmutable::today()->addMonths(12)->format('Y-m-d').'.');

    $this->get('/dashboard/pos')->assertOk();
    expect($license->status())->toMatchArray(['state' => 'active', 'warning' => false]);
});

test('the trial lasts the configured days counted in the store time zone', function (string $time): void {
    $this->travelTo(CarbonImmutable::parse($time, config('app.timezone')));
    createStandaloneStore();

    $status = app(StandaloneLicense::class)->status();
    expect($status['state'])->toBe('trial')
        ->and($status['days_left'])->toBe(7)
        ->and($status['expires_on']->format('Y-m-d'))->toBe(CarbonImmutable::parse($time)->addDays(6)->format('Y-m-d'));
})->with(['2026-12-19 00:30', '2026-12-19 12:00', '2026-12-19 23:30']);

test('codes for another computer, ended codes and altered codes are refused', function (): void {
    createStandaloneStore();
    $other = StandaloneLicense::issue('AAAA-BBBB-CCCC-DDDD', CarbonImmutable::today()->addYear());
    $ended = StandaloneLicense::issue(app(StandaloneLicense::class)->machineCode(), CarbonImmutable::yesterday());
    $valid = StandaloneLicense::issue(app(StandaloneLicense::class)->machineCode(), CarbonImmutable::today()->addYear());
    $altered = substr($valid, 0, -2).(str_ends_with($valid, 'AA') ? 'BB' : 'AA');

    foreach ([$other, $altered, 'not-a-code'] as $code) {
        Livewire::test('pages::standalone.license')->set('code', $code)->call('activate')
            ->assertHasErrors(['code'])->assertSee('كود التفعيل غير صحيح أو أنه لجهاز آخر.');
    }
    Livewire::test('pages::standalone.license')->set('code', $ended)->call('activate')
        ->assertHasErrors(['code'])->assertSee('انتهت مدة كود التفعيل هذا');
    expect(app(StandaloneLicense::class)->status()['state'])->toBe('trial');
});

test('turning the clock back does not bring an ended subscription back', function (): void {
    $owner = createStandaloneStore();
    $this->travel(10)->days();
    expect(app(StandaloneLicense::class)->expired())->toBeTrue();

    $this->travelBack();
    $this->actingAs($owner)->get('/dashboard/pos')->assertRedirect(route('standalone.license'));
});

test('removing the license file does not start a new trial', function (): void {
    createStandaloneStore();
    $this->travel(10)->days();
    Storage::disk('local')->delete('standalone/license.json');

    expect(app(StandaloneLicense::class)->expired())->toBeTrue();
});

test('the issue command signs a code that activates the given computer', function (): void {
    createStandaloneStore();
    $machineCode = app(StandaloneLicense::class)->machineCode();

    expect(Artisan::call('standalone:issue-license', ['machine_code' => strtolower(str_replace('-', '', $machineCode)), '--until' => '2099-12-31']))
        ->toBe(0);
    $code = trim(collect(explode("\n", trim(Artisan::output())))->last());

    expect(app(StandaloneLicense::class)->activate($code)->format('Y-m-d'))->toBe('2099-12-31');
    expect(Artisan::call('standalone:issue-license', ['machine_code' => '1234']))->toBe(1);
    config(['standalone.private_key' => null]);
    expect(Artisan::call('standalone:issue-license', ['machine_code' => $machineCode]))->toBe(1);
});

test('edge and web modes are unaffected by the standalone checks', function (string $mode, bool $desktop): void {
    config(['branch-sync.mode' => $mode, 'app.desktop' => $desktop]);
    $tenant = Tenant::query()->create(['name' => 'Shop', 'is_active' => true]);
    $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'Main']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    $this->travel(400)->days();

    $this->actingAs($user)->get('/dashboard/pos')->assertOk()->assertDontSee('data-standalone-license-notice', false);
    $this->get(route('standalone.license'))->assertNotFound();
})->with([['central', false], ['edge', true]]);

test('another device on the shop network cannot open or submit the store setup', function (): void {
    $setup = Livewire::test('pages::standalone.setup')
        ->set('store_name', 'محل غريب')->set('owner_name', 'غريب')->set('email', 'other@example.com')
        ->set('password', 'Secret-Password-1')->set('password_confirmation', 'Secret-Password-1');

    $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.30']);
    foreach (['/login', route('standalone.setup')] as $page) {
        $this->withHeader('X-Forwarded-For', '127.0.0.1')->get($page)->assertForbidden()
            ->assertSee('data-standalone-main-device', false)->assertSee('المحل غير جاهز بعد')
            ->assertDontSee('data-standalone-setup', false);
    }

    $submit = fn () => $this->withHeader('X-Livewire', '1')->postJson(Livewire::getUpdateUri(), ['components' => [[
        'snapshot' => json_encode($setup->snapshot), 'updates' => [], 'calls' => [['method' => 'create', 'params' => [], 'metadata' => []]],
    ]]]);
    $submit()->assertForbidden();
    expect(Tenant::query()->exists())->toBeFalse();

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
    $submit()->assertOk();
    expect(Tenant::query()->exists())->toBeTrue();
});

test('another device on the shop network works in the store but activates only from the main device', function (): void {
    $owner = createStandaloneStore();
    $this->actingAs($owner)->withServerVariables(['REMOTE_ADDR' => '192.168.1.30']);

    $this->get('/dashboard/purchase-invoices')->assertOk()
        ->assertSee('التفعيل من الجهاز الرئيسي.')->assertDontSee(route('standalone.license'), false);
    $this->get(route('standalone.license'))->assertForbidden()
        ->assertSee('data-standalone-main-device', false)->assertDontSee('data-machine-code', false);

    $this->travel(10)->days();
    $this->get('/dashboard/pos')->assertForbidden()->assertSee('data-standalone-main-device', false);
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->get('/dashboard/pos')
        ->assertRedirect(route('standalone.license'));
});
