'use strict';

/*
 * Task lists ("- [ ] text" / "- [x] text"): the toolbar button, the rendered
 * checkboxes, and ticking one in the preview (which rewrites that source
 * line).
 */

const test = require('node:test');
const { open, tick, checker } = require('./harness');

const { ok, done } = checker();

test('task lists', async () => {
    const w = await open();
    const d = w.document;
    const area = d.querySelector('[data-fgan-note="private"]');
    const toolbar = d.querySelector('[data-fgan-fmt-toolbar="private"]');
    const toggle = d.querySelector('[data-fgan-preview-toggle="private"]');
    const preview = d.querySelector('[data-fgan-preview="private"]');
    const counter = d.querySelector('[data-fgan-size="private"]');

    const press = (kind, value, start, end = start) => {
        area.value = value;
        area.setSelectionRange(start, end);
        toolbar.querySelector(`[data-fgan-fmt="${kind}"]`).click();

        return area.value;
    };
    const eq = (name, got, want) => ok(name, got === want, `got ${JSON.stringify(got)} want ${JSON.stringify(want)}`);
    const boxes = () => [...preview.querySelectorAll('.fgan-task-box')];
    const showPreview = (source) => {
        area.value = source;
        toggle.click();
    };
    const hidePreview = () => {
        if (toggle.getAttribute('aria-pressed') === 'true') {
            toggle.click();
        }
    };
    const tick1 = (box) => {
        box.checked = !box.checked;
        box.dispatchEvent(new w.Event('change', { bubbles: true }));
    };

    // --- toolbar button ---
    ok('toolbar has a task button', !!toolbar.querySelector('[data-fgan-fmt="task"]'));
    eq('task: plain line -> unchecked task', press('task', 'buy milk', 3), '- [ ] buy milk');
    eq('task: toggles off', press('task', '- [ ] buy milk', 5), 'buy milk');
    eq('task: a ticked item toggles off too', press('task', '- [x] done', 5), 'done');
    eq('task: bullet item becomes a task', press('task', '- a', 2), '- [ ] a');
    eq('task: numbered item becomes a task', press('task', '1. a', 2), '- [ ] a');
    eq('task: multi-line, blank lines skipped', press('task', 'a\n\nb', 0, 4), '- [ ] a\n\n- [ ] b');
    eq('task: partly tasks -> all tasks', press('task', '- [ ] a\nb', 0, 9), '- [ ] a\n- [ ] b');
    eq('task: indent kept', press('task', '  nested', 3), '  - [ ] nested');
    eq('task: empty line gets a prefix', press('task', '', 0), '- [ ] ');
    eq('bullet button on a task converts it (does not just strip it)', press('ul', '- [ ] a', 3), '- a');
    eq('bullet button on a ticked task converts it', press('ul', '- [x] a', 3), '- a');
    eq('numbered button on a task', press('ol', '- [ ] a', 3), '1. a');
    eq('quote button on a task', press('quote', '- [ ] a', 3), '> a');
    eq('heading button on a task', press('heading', '- [ ] a', 3), '# a');
    eq('bullet button still toggles a plain bullet off', press('ul', '- a', 2), 'a');
    eq('a line starting with "[ ]" but no bullet is plain text', press('task', '[ ] a', 2), '- [ ] [ ] a');

    // --- rendering ---
    showPreview('- [ ] a\n- [x] b\n- plain');
    ok('renders three list items in one list', preview.querySelectorAll('ul').length === 1 && preview.querySelectorAll('li').length === 3);
    ok('two checkboxes', boxes().length === 2);
    ok('first unchecked, second checked', boxes()[0].checked === false && boxes()[1].checked === true);
    ok('checkbox carries its source line', boxes()[0].dataset.fganLine === '0' && boxes()[1].dataset.fganLine === '1');
    ok('plain bullet is untouched', preview.querySelectorAll('li')[2].innerHTML === 'plain');
    ok('boxes are enabled while the field is editable', boxes().every((b) => !b.disabled));
    hidePreview();

    showPreview('- [X] big x\n- [ ]\n- [ ]no space');
    ok('capital X counts as ticked', boxes()[0].checked === true);
    ok('empty task text is still a task', boxes().length === 2 && boxes()[1].checked === false);
    ok('"[ ]no space" is not a task', preview.querySelectorAll('li')[2].textContent === '[ ]no space');
    hidePreview();

    showPreview('intro\n- [ ] after text\n\n> - [ ] in quote\n\n1. [ ] numbered');
    ok('task directly under a text line', boxes().length === 1 && boxes()[0].dataset.fganLine === '1');
    ok('task syntax inside a quote or numbered list is not a task', preview.querySelectorAll('blockquote .fgan-task-box, ol .fgan-task-box').length === 0);
    hidePreview();

    showPreview('* [ ] star bullet\n- [ ] **bold** `code` [l](https://a.sk)');
    ok('"* [ ]" works', boxes()[0].dataset.fganLine === '0');
    ok('inline markup inside a task', preview.querySelector('.fgan-task-text strong') && preview.querySelector('.fgan-task-text code') && preview.querySelector('.fgan-task-text a'));
    hidePreview();

    showPreview('- [ ] <img src=x onerror=alert(1)>\n- [ ] <script>x</script>');
    ok('HTML in task text is escaped', !preview.querySelector('img, script') && preview.textContent.includes('<script>'));
    ok('only hardcoded attributes on the checkbox', boxes().every((b) => [...b.attributes].every((a) => ['type', 'class', 'data-fgan-line', 'checked', 'disabled'].includes(a.name))));
    hidePreview();

    // --- ticking in the preview ---
    let inputs = 0;

    area.addEventListener('input', () => inputs++);
    area.value = 'intro\n- [ ] one\n- [x] two\n- [ ] three';
    area.dispatchEvent(new w.Event('input', { bubbles: true }));
    inputs = 0;
    toggle.click();
    tick1(boxes()[0]);
    eq('ticking rewrites only that source line', area.value, 'intro\n- [x] one\n- [x] two\n- [ ] three');
    ok('input event fired (dirty tracking, counter)', inputs === 1, String(inputs));
    ok('preview was re-rendered with the new state', boxes()[0].checked === true && boxes().length === 3);
    ok('focus stays on the toggled checkbox', d.activeElement === boxes()[0], d.activeElement && d.activeElement.className);
    tick1(boxes()[1]);
    eq('unticking', area.value, 'intro\n- [x] one\n- [ ] two\n- [ ] three');
    ok('preview still showing', toggle.getAttribute('aria-pressed') === 'true' && !preview.hidden);
    ok('size counter refreshed', counter.textContent.startsWith(`${new TextEncoder().encode(area.value).length} B`), counter.textContent);
    hidePreview();
    eq('back in the editor, the textarea has the new text', area.value, 'intro\n- [x] one\n- [ ] two\n- [ ] three');

    // the textarea is stale -> the box is put back, nothing is corrupted
    area.value = '- [ ] a\n- [ ] b';
    toggle.click();
    const stale = boxes()[1];

    area.value = 'something else';
    tick1(stale);
    eq('a line that no longer is a task is left alone', area.value, 'something else');
    hidePreview();

    // --- read-only ---
    area.readOnly = true;
    area.value = '- [ ] a';
    toggle.click();
    ok('read-only field: boxes render disabled', boxes().length === 1 && boxes()[0].disabled);
    tick1(boxes()[0]);
    eq('read-only field: a forced change does not touch the text', area.value, '- [ ] a');
    ok('read-only field: box is put back', boxes()[0].checked === false);
    hidePreview();
    area.readOnly = false;

    // --- the label text toggles the box too ---
    area.value = '- [ ] click the text';
    toggle.click();
    ok('box and text share a label', boxes()[0].closest('label') === preview.querySelector('.fgan-task-text').closest('label'));
    hidePreview();

    w.close();
    await tick(1);
    done();
});
