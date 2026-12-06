<?php

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Tenant::create(['id' => 1, 'name' => 'Update tenant', 'is_active' => true]);
    $this->user = User::factory()->create(['tenant_id' => 1, 'type' => 'tenant_user', 'is_owner' => false, 'is_active' => true]);
    $this->release = 'https://api.github.com/repos/NovaTechPs/Pos-app/releases/latest';
    $asset = fn (string $name, int $size, ?string $digest = null): array => ['name' => $name, 'size' => $size,
        'digest' => $digest, 'browser_download_url' => 'https://github.com/NovaTechPs/Pos-app/releases/download/v1.0.68-build71/'.$name];
    $this->assets = [
        $asset('WaslaPOS-windows-1.0.68-build71.zip', 11),
        $asset('WaslaPOS-1.0.68-build71.apk', 7, 'sha256:'.hash('sha256', 'android')),
        $asset('SHA256SUMS.txt', 100),
    ];
});

test('the app is told the newest released version for its platform', function (): void {
    Http::fake([
        $this->release => Http::response(['tag_name' => 'v1.0.68-build71', 'assets' => $this->assets]),
        '*/SHA256SUMS.txt' => Http::response(hash('sha256', 'new windows')."  WaslaPOS-windows-1.0.68-build71.zip\n"),
    ]);

    $this->actingAs($this->user)->getJson('/api/app-update?platform=windows')->assertOk()
        ->assertJsonPath('latest.version', '1.0.68')
        ->assertJsonPath('latest.build', 71)
        ->assertJsonPath('latest.size', 11)
        ->assertJsonPath('latest.sha256', hash('sha256', 'new windows'));
    // The checksum GitHub keeps for an asset is used when the list does not name it.
    $this->actingAs($this->user)->getJson('/api/app-update?platform=android')->assertOk()
        ->assertJsonPath('latest.build', 71)
        ->assertJsonPath('latest.sha256', hash('sha256', 'android'));
    // GitHub is asked once; the answer is kept for a few minutes.
    Http::assertSentCount(2);
});

test('without a release there is no update', function (): void {
    Http::fake([$this->release => Http::response(['message' => 'Not Found'], 404)]);

    $this->actingAs($this->user)->getJson('/api/app-update?platform=android')->assertOk()
        ->assertJsonPath('latest', null);
    $this->actingAs($this->user)->get('/api/app-update/download?platform=android')->assertNotFound();
});

test('GitHub out of reach is reported, not taken as no update', function (): void {
    Http::fake([$this->release => Http::response('', 502)]);

    $this->actingAs($this->user)->getJson('/api/app-update?platform=android')->assertStatus(503);
});

test('the newest file is downloaded through the server by a signed-in user only', function (): void {
    Http::fake([
        $this->release => Http::response(['assets' => $this->assets]),
        '*/SHA256SUMS.txt' => Http::response(''),
        '*/WaslaPOS-1.0.68-build71.apk' => Http::response('android'),
    ]);

    $this->getJson('/api/app-update/download?platform=android')->assertUnauthorized();
    $response = $this->actingAs($this->user)->get('/api/app-update/download?platform=android')->assertOk();
    expect($response->streamedContent())->toBe('android');
    $this->actingAs($this->user)->getJson('/api/app-update?platform=ios')->assertUnprocessable();
});
