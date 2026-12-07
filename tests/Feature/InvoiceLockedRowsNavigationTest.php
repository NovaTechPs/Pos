<?php

use Symfony\Component\Process\Process;

test('both invoice pages load the locked row navigation and keep the chosen row clear of the sticky rows', function (): void {
    expect(file_get_contents(resource_path('js/app.js')))->toContain("import './invoice-locked-rows.js';");

    foreach (['sales', 'purchases'] as $page) {
        $source = file_get_contents(resource_path("views/pages/tenant/{$page}/⚡invoices.blade.php"));

        expect($source)->toContain('fieldset data-invoice-lock')
            ->and($source)->toContain('window.revealInvoiceRow');
    }
});

test('arrow keys move through the items of a saved invoice before editing and keep the row visible', function (): void {
    $script = <<<'JAVASCRIPT'
    const fs = require('fs');
    const vm = require('vm');
    const assert = require('assert/strict');
    const listeners = {};
    let focused = null;

    const scroller = { scrollTop: 0, getBoundingClientRect: () => ({ top: 0, bottom: 300 }) };
    const table = { tHead: { getBoundingClientRect: () => ({ height: 40 }) }, tFoot: { getBoundingClientRect: () => ({ height: 60 }) } };
    class Row {
        constructor(index) { this.index = index; this.attributes = {}; }
        getClientRects() { return [{}]; }
        getBoundingClientRect() { const top = this.index * 60 - scroller.scrollTop + 40; return { top, bottom: top + 60 }; }
        hasAttribute(name) { return name in this.attributes; }
        setAttribute(name, value) { this.attributes[name] = value; }
        focus() { focused = this; }
        closest(selector) {
            if (selector.includes('tr[data-invoice-row]')) return this;
            if (selector === 'table') return table;
            if (selector.includes('app-table-scroll')) return scroller;
            return null;
        }
        matches() { return false; }
    }
    const rows = Array.from({ length: 7 }, (_, index) => new Row(index));
    const fieldset = { disabled: true, querySelectorAll: () => rows, contains: (element) => rows.includes(element) };
    const body = { closest: () => null, matches: () => false };
    const document = {
        body, documentElement: {},
        querySelectorAll: () => [fieldset],
        addEventListener: (type, listener) => { listeners[type] = listener; },
    };
    const window = {};
    vm.runInNewContext(fs.readFileSync(process.argv[1], 'utf8'), { document, window, Element: Row });

    const press = (target, key) => {
        const event = { key, target, prevented: false, stopped: false, preventDefault() { this.prevented = true; }, stopPropagation() { this.stopped = true; } };
        listeners.keydown(event);
        return event;
    };

    assert.equal(typeof window.revealInvoiceRow, 'function');
    assert.ok(press(body, 'ArrowDown').prevented, 'arrows work before «تعديل» with nothing focused');
    assert.equal(focused, rows[0]);
    for (let step = 0; step < 6; step++) press(focused, 'ArrowDown');
    assert.equal(focused, rows[6]);
    const box = rows[6].getBoundingClientRect();
    assert.ok(box.bottom <= 300 - 60, 'the last row is above the sticky entry row');
    press(focused, 'Home');
    assert.equal(focused, rows[0]);
    assert.ok(rows[0].getBoundingClientRect().top >= 40, 'the first row is below the sticky header');
    press(focused, 'End');
    assert.equal(focused, rows[6]);
    press(focused, 'ArrowUp');
    assert.equal(focused, rows[5]);

    fieldset.disabled = false;
    assert.equal(press(rows[5], 'ArrowDown').prevented, false, 'once editing, the grid inputs handle the arrows');

    console.log('LOCKED_ROWS_OK');
    JAVASCRIPT;

    $process = new Process(['node', '-e', $script, resource_path('js/invoice-locked-rows.js')]);
    $process->mustRun();

    expect($process->getOutput())->toContain('LOCKED_ROWS_OK');
});
