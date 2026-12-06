<?php

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Tenant::create(['id' => 1, 'name' => 'Update tenant', 'is_active' => true]);
    $this->user = User::factory()->create(['tenant_id' => 1, 'type' => 'tenant_user', 'is_owner' => false, 'is_active' => true]);
    Storage::fake('local');
});

test('the app is told the newest uploaded version for its platform', function (): void {
    Storage::disk('local')->put('app-updates/WaslaPOS-windows-1.0.66-build69.zip', 'old');
    Storage::disk('local')->put('app-updates/WaslaPOS-windows-1.0.67-build70.zip', 'new windows');
    Storage::disk('local')->put('app-updates/WaslaPOS-1.0.68-build71.apk', 'android');
    Storage::disk('local')->put('app-updates/notes.txt', 'ignored');

    $this->actingAs($this->user)->getJson('/api/app-update?platform=windows')->assertOk()
        ->assertJsonPath('latest.version', '1.0.67')
        ->assertJsonPath('latest.build', 70)
        ->assertJsonPath('latest.size', 11)
        ->assertJsonPath('latest.sha256', hash('sha256', 'new windows'));
    $this->actingAs($this->user)->getJson('/api/app-update?platform=android')->assertOk()
        ->assertJsonPath('latest.build', 71);
});

test('without an uploaded file there is no update', function (): void {
    $this->actingAs($this->user)->getJson('/api/app-update?platform=android')->assertOk()
        ->assertJsonPath('latest', null);
    $this->actingAs($this->user)->get('/api/app-update/download?platform=android')->assertNotFound();
});

test('the newest file is downloaded by a signed-in user only', function (): void {
    Storage::disk('local')->put('app-updates/WaslaPOS-1.0.68-build71.apk', 'android');

    $this->getJson('/api/app-update/download?platform=android')->assertUnauthorized();
    $response = $this->actingAs($this->user)->get('/api/app-update/download?platform=android')->assertOk();
    expect($response->streamedContent())->toBe('android');
    $this->actingAs($this->user)->getJson('/api/app-update?platform=ios')->assertUnprocessable();
});
