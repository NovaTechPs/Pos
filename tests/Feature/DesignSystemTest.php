<?php

use App\Models\User;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;

test('guests are sent to login instead of seeing the design system', function (): void {
    $this->get(route('tenant.design-system'))->assertRedirect(route('login'));
});

test('the design system page shows the identity and every shared component, in light and dark, right to left and left to right', function (): void {
    $this->actingAs(User::factory()->create());

    $response = $this->get(route('tenant.design-system'))->assertOk();

    $response->assertSee('<html lang="ar" dir="rtl">', false)
        ->assertSee('class="ui-root min-h-screen"', false)
        ->assertSee('x-bind:data-mode="mode"', false)
        ->assertSee('x-bind:dir="dir"', false);

    foreach (['identity', 'colors', 'type', 'layout', 'buttons', 'fields', 'feedback', 'cards', 'tables', 'overlays', 'shell', 'pos', 'login'] as $section) {
        $response->assertSee('data-ds-section="'.$section.'"', false);
    }

    foreach (['ui-btn ui-btn-primary', 'ui-btn ui-btn-save', 'ui-btn ui-btn-danger', 'ui-btn ui-btn-soft', 'ui-btn ui-btn-ghost', 'class="ui-input', 'class="ui-select', 'class="ui-textarea', 'class="ui-switch"', 'ui-badge ui-badge-success', 'ui-alert ui-alert-danger', 'class="ui-table"', 'class="ui-filter-bar"', 'class="ui-totals"', 'class="ui-shortcuts"', 'class="ui-sidebar"', 'class="ui-header"', 'class="ui-worktabs"', 'class="ui-pos-tile"', 'class="ui-keypad"'] as $component) {
        $response->assertSee($component, false);
    }

    $response->assertSee('role="dialog" aria-modal="true" aria-labelledby="ds-dialog-title" x-trap.inert.noscroll="dialog"', false)
        ->assertSee('role="alertdialog" aria-modal="true"', false)
        ->assertSee('data-ds-color="blue-600"', false)
        ->assertSee('data-ds-color="teal-600"', false)
        ->assertSee('data-ds-color="success"', false)
        ->assertSee('data-wasla-logo="full-reversed"', false)
        ->assertSee('data-wasla-logo="mark-color"', false);
});

test('the Wasla UI tokens define the palette, sizes, radius and dark mode as CSS variables, global on :root, with dark mode on html.dark', function (): void {
    $css = str_replace('
', '
', file_get_contents(resource_path('css/wasla-ui.css')));

    expect(file_get_contents(resource_path('css/app.css')))->toContain("@import './wasla-ui.css';")
        ->and($css)->toContain(
            '--ui-blue-600: #1f4fd6;',
            '--ui-teal-600: #0e8079;',
            '--ui-primary: var(--ui-blue-600);',
            '--ui-accent: var(--ui-teal-600);',
            '--ui-bg: var(--ui-gray-50);',
            '--ui-control-md: 2rem;',
            '--ui-radius-sm: 6px;',
            '--ui-font: \'IBM Plex Sans Arabic\'',
            ':root,
.ui-root {',
            "html.dark,
.ui-root[data-mode='dark'] {",
            '--ui-primary: #3566ee;',
            '@media (pointer: coarse)',
        )
        ->and(Str::between($css, '/* The design system root also sets the base type', '}'))->toContain('font-size: var(--ui-text-sm);');
});

test('the logo component draws each variant and tone', function (string $variant, string $tone): void {
    $html = Blade::render('<x-wasla-logo :variant="$variant" :tone="$tone" />', ['variant' => $variant, 'tone' => $tone]);

    expect($html)->toContain('data-wasla-logo="'.$variant.'-'.$tone.'"');

    if ($variant === 'wordmark') {
        expect($html)->not->toContain('<svg')->toContain('Wasla');
    } else {
        expect($html)->toContain('<svg')->toContain('aria-label="WaslaPOS"');
    }
})->with(['full', 'mark', 'wordmark'])->with(['color', 'reversed', 'mono']);
