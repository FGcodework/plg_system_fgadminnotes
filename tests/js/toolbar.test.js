'use strict';

const test = require('node:test');
const { JSDOM, src, html, tick, checker } = require('./harness');

const { ok, done } = checker();

test('formatting toolbar and keyboard shortcuts', async () => {
    const dom = new JSDOM('<!doctype html><html><body>' + html + '</body></html>', {runScripts: 'outside-only', url: 'https://x.test/administrator/', pretendToBeVisual: true});
    const w = dom.window; const d = w.document;
    w.Joomla = {getOptions: () => ({ajaxUrl: 'x', token: 'T', showShared: true, showPrivate: true, userId: 1, maxBytes: 1048576, sharedState: null, shortcut: '',
      text: {sizeTemplate: '{used} / {max}', fmt: {bold: 'bold text', italic: 'italic text', code: 'code', link: 'link text'}}})};
    w.fetch = async () => ({ok: true, status: 200, json: async () => ({success: true, data: [{shared: {note: '', revision: 1}, private: {note: '', revision: 0}}]})});
    w.eval(src); await tick(); d.getElementById('fgan-trigger').click(); await tick(200);
    const t = d.querySelector('[data-fgan-note="private"]'); const tb = d.querySelector('[data-fgan-fmt-toolbar="private"]');
    const run = (kind, v, s, e = s) => { t.value = v; t.setSelectionRange(s, e); tb.querySelector(`[data-fgan-fmt="${kind}"]`).click(); return {v: t.value, s: t.selectionStart, e: t.selectionEnd, sel: t.value.slice(t.selectionStart, t.selectionEnd)}; };
    const eq = (name, r, v, sel) => ok(name, r.v === v && (sel === undefined || r.sel === sel), `got ${JSON.stringify(r.v)} sel=${JSON.stringify(r.sel)} want ${JSON.stringify(v)} sel=${JSON.stringify(sel)}`);

    // --- wrap ---
    eq('bold: selection wrapped, inner stays selected', run('bold', 'a word b', 2, 6), 'a **word** b', 'word');
    eq('bold: caret inserts placeholder, selected', run('bold', 'ab', 1), 'a**bold text**b', 'bold text');
    eq('bold: toggle off (markers around selection)', run('bold', 'a **word** b', 4, 8), 'a word b', 'word');
    eq('bold: toggle off (markers inside selection)', run('bold', 'a **word** b', 2, 10), 'a word b', 'word');
    eq('bold: surrounding whitespace kept outside', run('bold', 'x  word  y', 1, 9), 'x  **word**  y', 'word');
    eq('italic: wrap', run('italic', 'a word b', 2, 6), 'a *word* b', 'word');
    eq('italic: toggle off', run('italic', 'a *word* b', 3, 7), 'a word b', 'word');
    eq('italic on bold text adds italic (does not strip one * of **)', run('italic', '**word**', 2, 6), '***word***', 'word');
    eq('bold on italic text', run('bold', '*word*', 1, 5), '***word***'.replace('***word***', '***word***'));
    eq('code: wrap / toggle', run('code', 'a x b', 2, 3), 'a `x` b', 'x'); eq('code: toggle off', run('code', 'a `x` b', 3, 4), 'a x b', 'x');
    eq('wrap at start of text (no negative slice)', run('bold', 'word', 0, 4), '**word**', 'word');
    eq('whitespace-only selection -> placeholder, whitespace kept', run('bold', 'a   b', 1, 4), 'a**bold text**   b');
    // --- link ---
    eq('link: caret -> [link text](https://), text selected', run('link', 'x', 1), 'x[link text](https://)', 'link text');
    eq('link: plain text -> url part selected', run('link', 'see docs now', 4, 8), 'see [docs](https://) now', 'https://');
    eq('link: selected URL becomes target', run('link', 'go https://a.sk/x ok', 3, 17), 'go [link text](https://a.sk/x) ok', 'link text');
    eq('link: mailto selection', run('link', 'mailto:a@b.sk', 0, 13), '[link text](mailto:a@b.sk)', 'link text');
    // --- lines ---
    eq('ul: single line', run('ul', 'one\ntwo', 1), '- one\ntwo'); eq('ul: toggle off', run('ul', '- one\ntwo', 2), 'one\ntwo');
    eq('ul: multi-line, blank lines skipped', run('ul', 'a\n\nb', 0, 4), '- a\n\n- b');
    eq('ul: partially listed -> all listed', run('ul', '- a\nb', 0, 5), '- a\n- b');
    eq('ul: ol prefix replaced', run('ul', '1. a\n2. b', 0, 9), '- a\n- b');
    eq('ol: numbered 1..n', run('ol', 'a\nb\nc', 0, 5), '1. a\n2. b\n3. c'); eq('ol: toggle off', run('ol', '1. a\n2. b', 0, 9), 'a\nb');
    eq('ol: blank lines do not consume numbers', run('ol', 'a\n\nb', 0, 4), '1. a\n\n2. b');
    eq('ol: ul prefix replaced', run('ol', '- a\n- b', 0, 7), '1. a\n2. b');
    eq('quote: add / remove', run('quote', 'hi', 1), '> hi'); eq('quote: remove', run('quote', '> hi', 3), 'hi');
    eq('indent preserved for nested list item', run('ul', '  nested', 3), '  - nested');
    eq('heading cycles 1', run('heading', 'Title', 2), '# Title'); eq('heading cycles 2', run('heading', '# Title', 3), '## Title');
    eq('heading cycles 3', run('heading', '## Title', 3), '### Title'); eq('heading cycles off', run('heading', '### Title', 3), 'Title');
    eq('heading: #### treated as off-cycle', run('heading', '#### Title', 3), 'Title');
    eq('heading replaces list marker', run('heading', '- item', 2), '# item');
    eq('empty line + ul inserts prefix, caret after it', run('ul', '', 0), '- '); ok('  caret after prefix', t.selectionStart === 2, String(t.selectionStart));
    eq('empty line + ol inserts "1. "', run('ol', 'a\n\nb', 2), 'a\n1. \nb');
    let r = run('ul', 'one\ntwo\nthree', 0, 7); ok('multi-line: whole block stays selected', r.s === 0 && r.e === '- one\n- two'.length + 0 && r.sel === '- one\n- two', JSON.stringify(r));
    r = run('quote', 'abc', 2); ok('caret keeps position relative to text (collapsed)', r.v === '> abc' && r.s === 4 && r.e === 4, JSON.stringify(r));

    // --- dirty / input event ---
    let inputs = 0; t.addEventListener('input', () => inputs++); run('bold', 'x', 0, 1); ok('formatting fires input (dirty tracking)', inputs >= 1);

    // --- keyboard ---
    const key = (el, init) => { const e = new w.KeyboardEvent('keydown', Object.assign({bubbles: true, cancelable: true}, init)); el.dispatchEvent(e); return e; };
    t.value = 'a word b'; t.setSelectionRange(2, 6); let e = key(t, {key: 'b', ctrlKey: true}); ok('Ctrl+B bolds + preventDefault', t.value === 'a **word** b' && e.defaultPrevented, t.value);
    t.value = 'a word b'; t.setSelectionRange(2, 6); key(t, {key: 'I', metaKey: true}); ok('Cmd+I italic', t.value === 'a *word* b', t.value);
    t.value = 'a word b'; t.setSelectionRange(2, 6); key(t, {key: 'k', ctrlKey: true}); ok('Ctrl+K link', t.value === 'a [word](https://) b', t.value);
    t.value = 'x'; t.setSelectionRange(0, 1); e = key(t, {key: 'b', ctrlKey: true, shiftKey: true}); ok('Ctrl+Shift+B ignored', t.value === 'x' && !e.defaultPrevented);
    t.value = 'x'; t.setSelectionRange(0, 1); e = key(t, {key: 's', ctrlKey: true}); ok('Ctrl+S untouched by formatting', t.value === 'x');
    const btns = [...tb.querySelectorAll('[data-fgan-fmt]')];
    ok('roving tabindex: one tab stop', btns.filter(b => b.tabIndex === 0).length === 1 && btns[0].tabIndex === 0);
    btns[0].focus(); key(btns[0], {key: 'ArrowRight'}); ok('ArrowRight moves focus + tabindex', d.activeElement === btns[1] && btns[1].tabIndex === 0 && btns[0].tabIndex === -1);
    key(btns[1], {key: 'End'}); ok('End -> last', d.activeElement === btns[btns.length - 1]); key(d.activeElement, {key: 'ArrowRight'}); ok('wraps to first', d.activeElement === btns[0]);
    key(btns[0], {key: 'ArrowLeft'}); ok('ArrowLeft wraps to last', d.activeElement === btns[btns.length - 1]); key(d.activeElement, {key: 'Home'}); ok('Home -> first', d.activeElement === btns[0]);

    // --- disabled states ---
    const prevBtn = d.querySelector('[data-fgan-preview-toggle="private"]');
    prevBtn.click(); ok('preview mode disables toolbar', btns.every(b => b.disabled));
    t.value = 'keep'; t.setSelectionRange(0, 4); btns[0].click(); ok('  click while preview does nothing', t.value === 'keep');
    prevBtn.click(); ok('back to edit re-enables toolbar', btns.every(b => !b.disabled));
    t.readOnly = true; w.document.querySelector('[data-fgan-note="private"]').dispatchEvent(new w.Event('input', {bubbles: true})); ok('readOnly textarea disables toolbar (on next sync)', btns.every(b => b.disabled));
    t.value = 'keep'; t.setSelectionRange(0, 4); w.HTMLButtonElement.prototype.click.call(btns[0]); ok('  disabled button inert', t.value === 'keep');
    t.readOnly = false; t.dispatchEvent(new w.Event('input', {bubbles: true})); ok('writable again -> enabled', btns.every(b => !b.disabled));
    // shared view-only has no toolbar
  done();
});
