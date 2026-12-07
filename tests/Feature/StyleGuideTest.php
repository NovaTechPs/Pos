<?php

use App\Models\User;

test('guests are sent to login instead of seeing the style guide', function (): void {
    $this->get(route('tenant.style-guide'))->assertRedirect(route('login'));
});

test('the style guide shows every shared component of the WaslaPOS theme in Arabic right to left', function (): void {
    $this->actingAs(User::factory()->create());

    $response = $this->get(route('tenant.style-guide'))->assertOk();

    $response->assertSee('WaslaPOS Professional ERP Theme')
        ->assertSee('<html lang="ar" dir="rtl"', false)
        ->assertSee('class="wp-topnav"', false)
        ->assertSee('class="wp-menu-item"', false)
        ->assertSee('role="tablist"', false)
        ->assertSee('class="wp-tab-close"', false)
        ->assertSee('wp-btn wp-btn-save', false)
        ->assertSee('wp-btn wp-btn-primary', false)
        ->assertSee('class="wp-input', false)
        ->assertSee('data-style-guide-table', false)
        ->assertSee('role="dialog" aria-modal="true" aria-labelledby="sg-dialog-title"', false)
        ->assertSee('x-trap.inert.noscroll="dialog"', false);

    foreach (['wp-primary', 'wp-navy', 'wp-success', 'wp-success-strong', 'wp-bg', 'wp-surface', 'wp-border', 'wp-text-secondary', 'wp-primary-soft'] as $token) {
        $response->assertSee('data-style-guide-color="'.$token.'"', false);
    }
});

test('the theme defines the approved palette as tokens and is loaded with the app styles', function (): void {
    $theme = file_get_contents(resource_path('css/wasla-theme.css'));

    expect(file_get_contents(resource_path('css/app.css')))->toContain("@import './wasla-theme.css';")
        ->and($theme)->toContain(
            '--color-wp-primary: #2463d9;',
            '--color-wp-navy: #17243a;',
            '--color-wp-success: #07966b;',
            '--color-wp-bg: #f1f4f8;',
            '--color-wp-surface: #ffffff;',
            '--color-wp-border: #dce3ec;',
            '--color-wp-text-secondary: #64748b;',
            '--color-wp-primary-soft: #eaf1ff;',
        );
});

test('the top bar and the open page tabs use the WaslaPOS theme colours', function (): void {
    $css = file_get_contents(resource_path('css/workspace-tabs.css'));

    expect(file_get_contents(resource_path('css/wasla-theme.css')))->toContain('@theme static {')
        ->and($css)->toContain('.tenant-topnav { position: relative; z-index: 60; flex: none; display: flex; align-items: center; gap: .5rem; margin: 0; padding: .25rem .75rem; border: 0; border-radius: 0; background: var(--color-wp-navy);')
        ->toContain('.tenant-topnav-card { position: relative; display: grid; grid-template-columns: auto minmax(0, 1fr);')
        ->toContain('.workspace-tab[data-active="true"] { position: relative; margin-bottom: -1px; background: var(--color-wp-surface);')
        ->toContain('box-shadow: inset 0 2px 0 var(--color-wp-primary); }')
        ->toContain('.workspace-tab-close:hover { background: var(--color-wp-danger-soft); color: var(--color-wp-danger); }')
        ->not->toContain('.workspace-tab[data-active="true"] { background: #2563eb;');
});
