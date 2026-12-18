<?php

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    // GitHub's pages stand in when its API refuses; tests never reach the real site.
    Http::preventStrayRequests();
    $this->pages = 'https://github.com/NovaTechPs/Pos-app/releases/latest';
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
    Http::fake([$this->release => Http::response('', 502), $this->pages => Http::response('', 404)]);

    $this->actingAs($this->user)->getJson('/api/app-update?platform=android')->assertStatus(503);
});

test('a GitHub refusal serves the last release it gave and logs why', function (): void {
    Http::fake([
        $this->release => Http::sequence()
            ->push(['assets' => $this->assets])
            ->push(['message' => 'API rate limit exceeded'], 403, ['X-RateLimit-Remaining' => '0']),
        $this->pages => Http::response('', 404),
        '*/SHA256SUMS.txt' => Http::response(hash('sha256', 'windows').'  WaslaPOS-windows-1.0.68-build71.zip
'),
    ]);
    $this->actingAs($this->user)->getJson('/api/app-update?platform=android')->assertOk()
        ->assertJsonPath('latest.build', 71);
    Cache::forget('app-update:release:NovaTechPs/Pos-app');
    Log::spy();

    $this->actingAs($this->user)->getJson('/api/app-update?platform=android')->assertOk()
        ->assertJsonPath('latest.build', 71);
    $this->actingAs($this->user)->getJson('/api/app-update?platform=windows')->assertOk()
        ->assertJsonPath('latest.build', 71);
    // The refusal is remembered for a few minutes, so devices do not keep asking GitHub.
    Http::assertSentCount(4);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, '403')
        && $context['status'] === 403 && $context['rate_limit_remaining'] === '0'
        && $context['message'] === 'API rate limit exceeded');
});

test('GitHub not answering also serves the last release it gave', function (): void {
    Http::fake([$this->release => Http::sequence()
        ->push(['assets' => $this->assets])
        ->pushFailedConnection(),
        '*/SHA256SUMS.txt' => Http::failedConnection(),
        $this->pages => Http::failedConnection(),
    ]);
    $this->actingAs($this->user)->getJson('/api/app-update?platform=android')->assertOk();
    Cache::forget('app-update:release:NovaTechPs/Pos-app');

    $this->actingAs($this->user)->getJson('/api/app-update?platform=android')->assertOk()
        ->assertJsonPath('latest.build', 71);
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

test('other limited requests do not use up the update check or its download', function (): void {
    Http::fake([
        $this->release => Http::response(['tag_name' => 'v1.0.68-build71', 'assets' => $this->assets]),
        '*/SHA256SUMS.txt' => Http::response(hash('sha256', 'new windows')."  WaslaPOS-windows-1.0.68-build71.zip\n"),
        'https://github.com/*' => Http::response('new windows'),
    ]);

    // The invoice PIN allows 60 a minute; before, those lookups counted against the update's 30 and 6.
    for ($i = 0; $i < 40; $i++) {
        $this->actingAs($this->user)->getJson('/api/invoice-pin')->assertOk();
    }
    for ($i = 0; $i < 10; $i++) {
        $this->actingAs($this->user)->getJson('/api/app-update?platform=windows')->assertOk();
    }
    $this->actingAs($this->user)->get('/api/app-update/download?platform=windows')->assertOk();
});

test('every rate limit in our routes keeps its own counter', function (): void {
    // Packages (Fortify, Livewire) declare their own routes; only ours are checked.
    $unnamed = collect(app('router')->getRoutes()->getRoutes())
        ->reject(fn ($route) => preg_match('/^(Laravel|Livewire)\\\\/', $route->getActionName()))
        ->flatMap(fn ($route) => collect($route->gatherMiddleware())
            ->filter(fn ($middleware) => is_string($middleware) && preg_match('/^throttle:\d+,\d+$/', $middleware))
            ->map(fn ($middleware) => $route->uri().' '.$middleware))
        ->values()->all();

    expect($unnamed)->toBe([]);
});

test('right after a deploy, an API refusal is answered from GitHub\'s pages', function (): void {
    $download = 'https://github.com/NovaTechPs/Pos-app/releases/download/v1.0.69-build72/';
    Http::fake([
        $this->release => Http::response(['message' => 'API rate limit exceeded'], 403),
        $this->pages => Http::response('', 302, ['Location' => 'https://github.com/NovaTechPs/Pos-app/releases/tag/v1.0.69-build72']),
        $download.'SHA256SUMS.txt' => Http::response(hash('sha256', 'windows 69')."  WaslaPOS-windows-1.0.69-build72.zip\n"
            .hash('sha256', 'android 69')."  WaslaPOS-1.0.69-build72.apk\n"),
        $download.'WaslaPOS-windows-1.0.69-build72.zip' => Http::response('windows 69', 200, ['Content-Length' => '10']),
        $download.'WaslaPOS-1.0.69-build72.apk' => Http::response('android 69', 200, ['Content-Length' => '10']),
    ]);

    // No release kept from before: a deploy clears the cache.
    $this->actingAs($this->user)->getJson('/api/app-update?platform=windows')->assertOk()
        ->assertJsonPath('latest.version', '1.0.69')
        ->assertJsonPath('latest.build', 72)
        ->assertJsonPath('latest.size', 10)
        ->assertJsonPath('latest.sha256', hash('sha256', 'windows 69'));
    $response = $this->actingAs($this->user)->get('/api/app-update/download?platform=android')->assertOk();
    expect($response->streamedContent())->toBe('android 69');
});
