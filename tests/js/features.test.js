'use strict';

const test = require('node:test');
const { JSDOM, src, html, tick, checker } = require('./harness');

const { ok, done } = checker();

async function boot(extraOpts = {}, seen = null, loadShared = {note: 'S', revision: 3}) {
  const dom = new JSDOM('<!doctype html><html><body>' + html + '</body></html>', {runScripts: 'outside-only', url: 'https://x.test/administrator/', pretendToBeVisual: true});
  const w = dom.window;
  if (seen !== null) w.localStorage.setItem('fgan-seen-shared-1', seen);
  const opts = Object.assign({ajaxUrl: 'x', token: 'T', showShared: true, showPrivate: true, userId: 1, maxBytes: 1048576,
    sharedState: null, shortcut: '', text: {sizeTemplate: '{used} / {max}', metaTemplate: '{name}, {date}', saved: 'Saved'}}, extraOpts);
  w.Joomla = {getOptions: () => opts};
  w.fetch = async () => ({ok: true, status: 200, json: async () => ({success: true, data: [{shared: loadShared, private: {note: '', revision: 0}}]})});
  w.eval(src); await tick();
  return w;
}
const key = (w, el, init) => { const e = new w.KeyboardEvent('keydown', Object.assign({bubbles: true, cancelable: true}, init)); let reached = false; const f = () => { reached = true; }; w.document.addEventListener('keydown', f); el.dispatchEvent(e); w.document.removeEventListener('keydown', f); e.reachedDocument = reached; return e; };
test('size counter, export, change dot, Tab indent, shortcut', async () => {
    // ---- size counter + export ----
    let w = await boot(); let d = w.document;
    d.getElementById('fgan-trigger').click(); await tick(200);
    const ta = d.querySelector('[data-fgan-note="private"]'); const cnt = d.querySelector('[data-fgan-size="private"]'); const exp = d.querySelector('[data-fgan-export="private"]');
    ok('counter at start', cnt.textContent === '0 B / 1.00 MB', cnt.textContent); ok('export disabled when empty', exp.disabled === true);
    ta.value = 'ľščť'; ta.dispatchEvent(new w.Event('input', {bubbles: true}));
    ok('counter counts UTF-8 bytes (4 chars = 8 B)', cnt.textContent.startsWith('8 B'), cnt.textContent); ok('export enabled', exp.disabled === false);
    ta.value = 'x'.repeat(1048576 * 0.95 | 0); ta.dispatchEvent(new w.Event('input', {bubbles: true}));
    ok('warn class >=90%', cnt.classList.contains('fgan-size-warn') && !cnt.classList.contains('fgan-size-over'), cnt.textContent);
    ta.value = 'x'.repeat(1048577); ta.dispatchEvent(new w.Event('input', {bubbles: true}));
    ok('over class >max', cnt.classList.contains('fgan-size-over'));
    ta.value = '# Hello\n\n- a'; ta.dispatchEvent(new w.Event('input', {bubbles: true}));
    let blobs = [], clicks = [];
    w.URL.createObjectURL = (b) => { blobs.push(b); return 'blob:x'; }; w.URL.revokeObjectURL = () => {};
    w.HTMLAnchorElement.prototype.click = function () { clicks.push(this.download); };
    exp.click(); await tick(10);
    ok('export triggered once', clicks.length === 1 && blobs.length === 1);
    ok('export filename', /^fg-admin-notes-private-\d{4}-\d{2}-\d{2}\.md$/.test(clicks[0]), clicks[0]);
    ok('export blob type/content', blobs[0].type.startsWith('text/markdown') && (await new Promise((res) => { const fr = new w.FileReader(); fr.onload = () => res(fr.result); fr.readAsText(blobs[0]); })) === '# Hello\n\n- a');
    // decrypt-blocked field: export disabled
    w.close();

    // ---- dot (1.14.0: the "seen" revision comes from the server) ----
    const dotVisible = (w) => !w.document.querySelector('.fgan-dot').hidden;
    const st = (revision, modifiedBy, seen = null) => ({sharedState: {revision, modifiedBy, seen}});
    w = await boot(st(3, 2), null); ok('dot: other user changed, never seen -> visible', dotVisible(w) && !w.document.querySelector('.fgan-dot-text').hidden);
    w.document.getElementById('fgan-trigger').click(); await tick(200);
    ok('dot: hidden after opening modal', !dotVisible(w)); w.close();
    w = await boot(st(3, 2, 3), null); ok('dot: same revision already seen (server) -> hidden', !dotVisible(w)); w.close();
    w = await boot(st(4, 2, 3), null); ok('dot: newer revision -> visible', dotVisible(w)); w.close();
    w = await boot(st(4, 1, 3), null); ok('dot: my own change -> hidden', !dotVisible(w)); w.close();
    w = await boot(st(0, 0), null); ok('dot: never edited -> hidden', !dotVisible(w)); w.close();
    w = await boot({sharedState: null}, null); ok('dot: indicator off -> hidden', !dotVisible(w)); w.close();
    w = await boot(st(3, 2), null);
    Object.defineProperty(w, 'localStorage', {get() { throw new Error('blocked'); }});
    ok('dot: browser storage is not used at all (blocked storage, still fine)', dotVisible(w)); w.close();
    w = await boot(st(3, 2), null); w.document.getElementById('fgan-trigger').click(); await tick(200);
    ok('dot: nothing written to localStorage', w.localStorage.length === 0); w.close();

    // ---- "notes exist" marker on the button ----
    const marked = (w) => w.document.getElementById('fgan-trigger').classList.contains('fgan-has-notes');
    w = await boot({hasNotes: true}, null); ok('has-notes: server says yes -> marked', marked(w)); w.close();
    w = await boot({hasNotes: false}, null); ok('has-notes: server says no -> not marked', !marked(w)); w.close();
    w = await boot({}, null); ok('has-notes: option absent (older markup) -> not marked', !marked(w)); w.close();
    w = await boot({hasNotes: false}, null, {note: '', revision: 3});
    w.document.getElementById('fgan-trigger').click(); await tick(200);
    const pa = w.document.querySelector('[data-fgan-note="private"]');
    pa.value = 'text'; pa.dispatchEvent(new w.Event('input', {bubbles: true}));
    w.document.querySelector('[data-fgan-save="private"]').click(); await tick(300);
    ok('has-notes: marked after saving text', marked(w));
    pa.value = ''; pa.dispatchEvent(new w.Event('input', {bubbles: true}));
    w.document.querySelector('[data-fgan-save="private"]').click(); await tick(300);
    ok('has-notes: unmarked after saving an empty note', !marked(w)); w.close();

    w = await boot({hasNotes: false}, null); w.document.getElementById('fgan-trigger').click(); await tick(200);
    ok('has-notes: marked once a load shows text', marked(w)); w.close();
    w = await boot({hasNotes: false}, null, {note: null, revision: 3, decryptError: true}); w.document.getElementById('fgan-trigger').click(); await tick(200);
    ok('has-notes: an unreadable note counts as existing', marked(w)); w.close();

    // ---- open after login ----
    w = await boot({openOnLoad: true}, null); await tick(200);
    ok('open-after-login: modal open', w.document.getElementById('fgan-modal').hidden === false); w.close();
    w = await boot({openOnLoad: false}, null); await tick(200);
    ok('open-after-login: not requested -> closed', w.document.getElementById('fgan-modal').hidden === true); w.close();

    // ---- Tab indent ----
    w = await boot(); d = w.document; d.getElementById('fgan-trigger').click(); await tick(200);
    const t = d.querySelector('[data-fgan-note="private"]'); let inputs = 0; t.addEventListener('input', () => inputs++);
    const setup = (v, s, e = s) => { t.value = v; t.setSelectionRange(s, e); inputs = 0; };
    setup('- a\n- b\nplain', 1); let ev = key(w, t, {key: 'Tab'});
    ok('Tab on list line indents and stops propagation (focus trap not run)', t.value === '  - a\n- b\nplain' && ev.defaultPrevented && !ev.reachedDocument, JSON.stringify(t.value)); ok('  caret moved with text', t.selectionStart === 3, String(t.selectionStart)); ok('  input event fired', inputs >= 1);
    setup('  - a\n- b', 4); ev = key(w, t, {key: 'Tab', shiftKey: true}); ok('Shift+Tab outdents', t.value === '- a\n- b' && ev.defaultPrevented, JSON.stringify(t.value));
    setup('- a\n- b\nplain', 10); ev = key(w, t, {key: 'Tab'}); ok('Tab on plain line = not handled by indent code (event passes through, text unchanged)', ev.reachedDocument && t.value === '- a\n- b\nplain');
    setup('plain', 2); ev = key(w, t, {key: 'Shift', shiftKey: true}); ev = key(w, t, {key: 'Tab', shiftKey: true}); ok('Shift+Tab on plain line passes through', ev.reachedDocument);
    setup('- a\n- b\nplain', 0, 7); ev = key(w, t, {key: 'Tab'}); ok('multi-line selection indents all selected lines', t.value === '  - a\n  - b\nplain' && ev.defaultPrevented, JSON.stringify(t.value));
    ok('  selection grown by total delta', t.selectionStart === 2 && t.selectionEnd === 11, t.selectionStart + '-' + t.selectionEnd);
    setup('a\n\nb', 0, 4); key(w, t, {key: 'Tab'}); ok('blank lines not padded', t.value === '  a\n\n  b', JSON.stringify(t.value));
    setup('1. x\n2. y', 7); key(w, t, {key: 'Tab'}); ok('numbered list indents', t.value === '1. x\n  2. y', JSON.stringify(t.value));
    setup('- a', 1); ev = key(w, t, {key: 'Tab', ctrlKey: true}); ok('Ctrl+Tab ignored', ev.reachedDocument && t.value === '- a');
    t.readOnly = true; setup('- a', 1); ev = key(w, t, {key: 'Tab'}); ok('read-only field untouched', ev.reachedDocument && t.value === '- a'); t.readOnly = false; w.close();

    // ---- shortcut ----
    w = await boot({shortcut: 'Alt+Shift+N'}); d = w.document; const modal = d.getElementById('fgan-modal');
    key(w, d.body, {code: 'KeyN', key: 'Dead', altKey: true}); ok('wrong modifiers ignored', modal.hidden);
    ev = key(w, d.body, {code: 'KeyN', key: 'Dead', altKey: true, shiftKey: true}); await tick(50); ok('shortcut opens (matched by e.code, key=Dead)', !modal.hidden && ev.defaultPrevented);
    key(w, d.body, {code: 'KeyN', key: 'N', altKey: true, shiftKey: true}); await tick(50); ok('shortcut again closes', modal.hidden); w.close();
    w = await boot({shortcut: 'Ctrl+5'}); d = w.document; key(w, d.body, {code: 'Digit5', key: '5', ctrlKey: true}); await tick(50); ok('digit shortcut Ctrl+5', !d.getElementById('fgan-modal').hidden); w.close();
    w = await boot({shortcut: ''}); d = w.document; key(w, d.body, {code: 'KeyN', altKey: true, shiftKey: true}); ok('empty shortcut = disabled', d.getElementById('fgan-modal').hidden); w.close();
  done();
});
