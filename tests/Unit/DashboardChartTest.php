<?php

use Symfony\Component\Process\Process;

test('dashboard charts load Chart.js lazily, right to left, in the Wasla UI colours, open the linked report on click and clean up', function (): void {
    $script = <<<'JS'
    import assert from 'node:assert/strict';
    import { dashboardChart } from './resources/js/dashboard-charts.js';
    const tokens = { '--ui-text-secondary': ' #a7b4c8', '--ui-border': '#24324a', '--ui-surface': '#111a2b' };
    globalThis.document = { body: {}, documentElement: {} };
    globalThis.getComputedStyle = () => ({ fontFamily: 'Tajawal', getPropertyValue: (name) => tokens[name] ?? '' });
    const navigated = [];
    globalThis.window = { Livewire: { navigate: (url) => navigated.push(url) } };
    let created, destroyed = 0, loads = 0;
    class Chart {
        static defaults = { font: {} };
        static register() {}
        constructor(canvas, config) { created = { canvas, config }; }
        destroy() { destroyed++; }
    }
    const component = dashboardChart(
        { type: 'bar', data: { labels: ['A', 'B'] }, options: { plugins: { legend: { display: false } } }, links: ['/reports?a', null] },
        async () => { loads++; return { Chart, registerables: [] }; },
    );
    component.$refs = { canvas: 'canvas-element' };
    assert.equal(loads, 0);
    await component.init();
    assert.equal(loads, 1);
    assert.equal(created.canvas, 'canvas-element');
    assert.equal(created.config.links, undefined);
    assert.equal(created.config.options.plugins.legend.rtl, true);
    assert.equal(created.config.options.plugins.legend.display, false);
    assert.equal(created.config.options.maintainAspectRatio, false);
    assert.equal(Chart.defaults.font.family, 'Tajawal');
    assert.equal(Chart.defaults.color, '#a7b4c8');
    assert.equal(Chart.defaults.borderColor, '#24324a');
    created.config.options.onClick({}, [{ index: 1 }]);
    created.config.options.onClick({}, [{ index: 0 }]);
    assert.deepEqual(navigated, ['/reports?a']);
    component.destroy();
    component.destroy();
    assert.equal(destroyed, 1);
    const doughnut = dashboardChart({ type: 'doughnut', data: { datasets: [{ data: [1] }] } }, async () => ({ Chart, registerables: [] }));
    doughnut.$refs = { canvas: 'doughnut' };
    await doughnut.init();
    assert.equal(created.config.data.datasets[0].borderColor, '#111a2b');
    console.log('CHART_OK');
    JS;
    $process = new Process(['node', '--input-type=module', '-e', $script], dirname(__DIR__, 2));
    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($process->getOutput())->toContain('CHART_OK');
});
