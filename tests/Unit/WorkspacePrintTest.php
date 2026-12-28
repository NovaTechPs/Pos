<?php

use Symfony\Component\Process\Process;

test('the print shortcut prints the open page tab and leaves other keys to the browser', function (): void {
    $script = <<<'JAVASCRIPT'
    import fs from 'node:fs';
    import assert from 'node:assert/strict';
    const source = fs.readFileSync('resources/js/workspace-tabs.js', 'utf8');
    const { printWorkspacePage, fitWorkspaceFrameToPaper } = await import('data:text/javascript;base64,' + Buffer.from(source).toString('base64'));
    let printed = 0;
    let stopped = 0;
    const frame = {tagName: 'IFRAME', contentDocument: {readyState: 'complete'}, contentWindow: {print: () => printed++}};
    const press = keys => ({key: 'p', code: 'KeyP', ctrlKey: true, preventDefault: () => stopped++, stopImmediatePropagation() {}, ...keys});
    assert.equal(printWorkspacePage(press(), frame), true);
    assert.equal(printWorkspacePage(press({key: 'ح'}), frame), true, 'An Arabic keyboard layout prints too');
    assert.equal(printWorkspacePage(press({ctrlKey: false, metaKey: true}), frame), true);
    assert.deepEqual([printed, stopped], [3, 3]);
    assert.equal(printWorkspacePage(press({repeat: true}), frame), true);
    assert.deepEqual([printed, stopped], [3, 4], 'Holding the keys prints once');
    for (const keys of [{ctrlKey: false}, {shiftKey: true}, {altKey: true}, {key: 'o', code: 'KeyO'}]) {
        assert.equal(printWorkspacePage(press(keys), frame), false);
    }
    assert.equal(printWorkspacePage(press(), {tagName: 'DIV'}), false, 'The browser prints the first tab itself');
    assert.equal(printWorkspacePage(press(), {...frame, contentDocument: {readyState: 'loading'}}), false);
    assert.deepEqual([printed, stopped], [3, 4]);

    let shellPrints = [];
    const desktop = {waslaDesktop: {}, print: options => shellPrints.push(options)};
    assert.equal(printWorkspacePage(press(), {tagName: 'DIV'}, desktop), true, 'The desktop app has no print shortcut of its own');
    assert.deepEqual(shellPrints, [{wholePage: true}]);
    assert.equal(printWorkspacePage(press(), undefined, desktop), false);

    const values = {};
    const style = {width: '', height: '', setProperty: (name, value) => values[name] = value};
    fitWorkspaceFrameToPaper({tagName: 'IFRAME', style, contentDocument: {documentElement: {scrollHeight: 1800}}});
    assert.equal(values['--workspace-print-height'], '1800px');
    assert.deepEqual([style.width, style.height], ['', ''], 'The frame keeps its size on the screen');
    fitWorkspaceFrameToPaper({tagName: 'IFRAME', style, contentDocument: null});
    assert.deepEqual([style.width, style.height], ['', '']);
    JAVASCRIPT;

    $process = new Process(['node', '--input-type=module'], dirname(__DIR__, 2));
    $process->setInput($script)->mustRun();

    expect($process->isSuccessful())->toBeTrue();
});

test('an open page tab takes the whole sheet and its lists keep every column', function (): void {
    $css = (string) file_get_contents(dirname(__DIR__, 2).'/resources/css/workspace-tabs.css');
    $print = substr($css, (int) strpos($css, '@media print {'));

    expect($print)
        ->toContain('.workspace-frame { display: block; width: 100%; height: var(--workspace-print-height, 100vh); border: 0; }')
        ->toContain(':is(.overflow-x-auto, .app-table-scroll) > table { width: 100% !important; min-width: 0 !important; }');
});
