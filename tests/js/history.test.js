'use strict';

/*
 * 1.13.0: version history UI (list / restore / delete) and autosave.
 * The network is a small in-memory server that records every request.
 */

const test = require('node:test');
const { boot, tick, checker } = require('./harness');

const HIST = {
    loading: 'Loading...', error: 'History error', empty: 'No versions', unreadable: 'Unreadable',
    emptyVersion: '(empty)', restore: 'Restore', delete: 'Delete', deleteAll: 'Delete all',
    confirmDelete: 'del one?', confirmDeleteAll: 'del all?', replaceConfirm: 'replace?',
    restored: 'Restored', blocked: 'Blocked', itemTemplate: '{name}, {date}'
};

/** Boots the page and replaces fetch by a recording fake server. */
const server = async (extra = {}, state = {}) => {
    const w = await boot(Object.assign({
        historyEnabled: true,
        text: {
            sizeTemplate: '{used} / {max}', saved: 'Saved', autosaved: 'Autosaved', loading: 'Loading',
            unsaved: 'There are unsaved changes. Close anyway?', saveError: 'Save failed', metaTemplate: '{name}, {date}', fmt: { bold: 'b', italic: 'i', code: 'c', link: 'l' }, history: HIST
        }
    }, extra));
    const log = [];
    const s = Object.assign({
        versions: [
            { id: 11, modified: '2026-12-01T10:00:00+00:00', modifiedBy: 'Fero', bytes: 5, preview: 'hello', decryptError: false },
            { id: 10, modified: '2026-11-30T10:00:00+00:00', modifiedBy: null, bytes: 0, preview: '', decryptError: false },
            { id: 9, modified: '2026-11-29T10:00:00+00:00', modifiedBy: 'X', bytes: 3, preview: '', decryptError: true }
        ],
        revision: 5,
        loadReply: null,
        saveReply: null
    }, state);

    w.fetch = async (url, init) => {
        const p = Object.fromEntries(new URLSearchParams(init.body));
        log.push(p);
        let data;

        switch (p.task) {
            case 'history':
                data = { type: p.type, versions: s.versions };
                break;
            case 'historyText':
                data = { type: p.type, id: Number(p.id), note: 'old text ' + p.id };
                break;
            case 'historyDelete':
                if (p.all === '1') {
                    s.versions = [];
                } else {
                    s.versions = s.versions.filter((v) => String(v.id) !== p.id);
                }
                data = { type: p.type, deleted: 1 };
                break;
            case 'save':
                s.revision += 1;
                data = s.saveReply || { type: p.type, revision: s.revision, modified: '2026-12-16T10:00:00+00:00', modifiedBy: 'Fero' };
                break;
            default:
                data = s.loadReply || { shared: { note: '', revision: 5 }, private: { note: '', revision: 5 } };
        }

        return { ok: true, status: 200, json: async () => ({ success: true, data: [data] }) };
    };

    w.document.getElementById('fgan-trigger').click();
    await tick(150);

    return { w, log, s };
};

/** The in-page confirmation dialog (1.14.4); window.confirm must never be used. */
const dlg = (w) => {
    w.confirm = () => { throw new Error('window.confirm used'); };
    const el = w.document.querySelector('.fgan-confirm');

    return {
        el,
        get open() { return !!el && !el.hidden; },
        get text() { return el ? el.querySelector('.fgan-confirm-text').textContent : null; },
        ok: () => el.querySelector('[data-fgan-confirm-ok]').click(),
        cancel: () => el.querySelector('[data-fgan-confirm-cancel]').click()
    };
};

const type = (w, area, text) => {
    area.value = text;
    area.dispatchEvent(new w.Event('input', { bubbles: true }));
};

test('history: lazy load, render, restore, delete', async () => {
    const { ok, done } = checker();
    const { w, log, s } = await server();
    const d = w.document;
    const box = d.querySelector('[data-fgan-history="private"]');
    const area = d.querySelector('[data-fgan-note="private"]');

    ok('markup present', !!box);
    ok('nothing loaded before opening', !log.some((r) => r.task === 'history'));

    box.open = true; // jsdom fires "toggle" itself
    await tick();

    ok('history requested on open', log.filter((r) => r.task === 'history' && r.type === 'private').length === 1);

    const items = box.querySelectorAll('.fgan-history-item');
    ok('3 items rendered', items.length === 3, String(items.length));
    ok('preview text rendered', items[0].textContent.includes('hello'));
    ok('empty version label', items[1].textContent.includes('(empty)'));
    ok('null author does not crash / shows placeholder', items[1].querySelector('.fgan-history-when').textContent !== '');
    ok('unreadable version has no restore button', !items[2].querySelector('[data-fgan-history-restore]'));
    ok('unreadable label', items[2].textContent.includes('Unreadable'));
    ok('delete-all visible', box.querySelector('[data-fgan-history-clear]').hidden === false);

    // Restore into a clean editor
    area.value = '';
    items[0].querySelector('[data-fgan-history-restore]').click();
    await tick();
    ok('restore fetched the text', log.some((r) => r.task === 'historyText' && r.id === '11'));
    ok('textarea holds restored text', area.value === 'old text 11', area.value);
    ok('status says restored', d.querySelector('[data-fgan-status="private"]').textContent === 'Restored');

    // Save after restore must ask the server to archive
    d.querySelector('[data-fgan-save="private"]').click();
    await tick();
    const save1 = log.filter((r) => r.task === 'save').pop();
    ok('first save after restore sends archive=1', save1 && save1.archive === '1', JSON.stringify(save1));

    type(w, area, 'next');
    d.querySelector('[data-fgan-save="private"]').click();
    await tick();
    const save2 = log.filter((r) => r.task === 'save').pop();
    ok('later save sends archive=0', save2 && save2.archive === '0', JSON.stringify(save2));

    // Restore over unsaved text asks first; declining keeps the text
    type(w, area, 'unsaved');
    w.confirm = () => { throw new Error('window.confirm used'); };
    box.querySelector('[data-fgan-history-restore]').click();
    await tick();
    let c = dlg(w);
    ok('asks before replacing unsaved text', c.open && c.text === 'replace?', String(c.text));
    ok('restore confirm is not styled as dangerous', c.el.querySelector('[data-fgan-confirm-ok]').classList.contains('btn-primary'));
    ok('restore button labels the confirm', c.el.querySelector('[data-fgan-confirm-ok]').textContent === 'Restore');
    c.cancel();
    await tick();
    ok('declined: dialog closed', !c.open);
    ok('declined: text untouched', area.value === 'unsaved');
    ok('declined: no text request', !log.some((r) => r.task === 'historyText' && r.type === 'private' && area.value !== 'unsaved'));

    box.querySelector('[data-fgan-history-restore]').click();
    await tick();
    c.ok();
    await tick();
    ok('accepted: restored text replaces the unsaved one', area.value === 'old text 11', area.value);
    type(w, area, 'unsaved again');

    // Delete one: cancel -> nothing; confirm -> request + reload
    box.querySelector('[data-fgan-history-delete]').click();
    await tick();
    ok('delete asks first', c.open && c.text === 'del one?');
    ok('delete confirm is styled as dangerous', c.el.querySelector('[data-fgan-confirm-ok]').classList.contains('btn-danger'));
    ok('delete button labels the confirm', c.el.querySelector('[data-fgan-confirm-ok]').textContent === 'Delete');
    c.cancel();
    await tick();
    ok('declined delete sends nothing', !log.some((r) => r.task === 'historyDelete'));

    box.querySelector('[data-fgan-history-delete]').click();
    await tick();
    c.ok();
    await tick();
    ok('delete sent', log.some((r) => r.task === 'historyDelete' && r.id === '11'));
    ok('list reloaded without it', box.querySelectorAll('.fgan-history-item').length === 2);

    box.querySelector('[data-fgan-history-clear]').click();
    await tick();
    ok('delete all asks first', c.open && c.text === 'del all?');
    ok('nothing deleted before confirming', s.versions.length === 2);
    c.ok();
    await tick();
    ok('delete all sent', log.some((r) => r.task === 'historyDelete' && r.all === '1'));
    ok('empty message shown', box.querySelector('[data-fgan-history-info]').textContent === 'No versions');
    ok('delete-all hidden again', box.querySelector('[data-fgan-history-clear]').hidden === true);
    ok('server list empty', s.versions.length === 0);

    done();
});

test('history: restore and autosave refused while decryption is blocked', async () => {
    const { ok, done } = checker();
    const { w, log } = await server({ autosave: true, autosaveDelay: 40 }, {
        loadReply: { shared: { note: '', revision: 1 }, private: { note: null, revision: 3, decryptError: true } }
    });
    const d = w.document;
    const box = d.querySelector('[data-fgan-history="private"]');
    const area = d.querySelector('[data-fgan-note="private"]');

    ok('banner shown (blocked state reached)', d.querySelector('[data-fgan-decrypt-error="private"]').hidden === false);

    box.open = true;
    await tick();
    box.querySelector('[data-fgan-history-restore]').click();
    await tick();
    ok('no text request while blocked', !log.some((r) => r.task === 'historyText'));
    ok('blocked message shown', d.querySelector('[data-fgan-status="private"]').textContent === 'Blocked');
    ok('field untouched', area.value === '');

    done();
});

test('autosave: debounce, guards, status, no loop', async () => {
    const { ok, done } = checker();
    const { w, log } = await server({ autosave: true, autosaveDelay: 60 });
    const d = w.document;
    const area = d.querySelector('[data-fgan-note="private"]');
    const status = d.querySelector('[data-fgan-status="private"]');
    const saves = () => log.filter((r) => r.task === 'save');

    type(w, area, 'a');
    await tick(30);
    type(w, area, 'ab');
    await tick(30);
    type(w, area, 'abc');
    await tick(30);
    ok('debounced: nothing sent while typing', saves().length === 0, String(saves().length));
    await tick(150);
    ok('one save after the pause', saves().length === 1, String(saves().length));
    ok('saved the latest text', saves()[0].note === 'abc');
    ok('autosave status', status.textContent === 'Autosaved', status.textContent);
    ok('no further saves when clean', (await tick(200), saves().length === 1));

    // Typing during an in-flight save is not lost
    let release;
    const gate = new Promise((r) => { release = r; });
    const realFetch = w.fetch;
    w.fetch = async (url, init) => {
        const p = Object.fromEntries(new URLSearchParams(init.body));
        if (p.task === 'save') {
            log.push(p);
            await gate;
            return { ok: true, status: 200, json: async () => ({ success: true, data: [{ type: 'private', revision: 9, modified: '2026-12-16T10:00:00+00:00', modifiedBy: 'Fero' }] }) };
        }
        return realFetch(url, init);
    };
    type(w, area, 'one');
    await tick(120);
    ok('in-flight save started', saves().length === 2);
    type(w, area, 'one two');
    await tick(150); // the debounce fires while the first save is still in flight: it must be skipped, not lost
    ok('no parallel save', saves().length === 2);
    release();
    await tick(250);
    ok('follow-up autosave carried the extra typing', saves().length === 3 && saves()[2].note === 'one two', JSON.stringify(saves().map((r) => r.note)));

    // Conflict banner stops autosave
    w.fetch = realFetch;
    d.querySelector('[data-fgan-conflict="private"]').hidden = false;
    type(w, area, 'conflicted');
    await tick(200);
    ok('no autosave while a conflict is shown', saves().length === 3);
    d.querySelector('[data-fgan-conflict="private"]').hidden = true;

    // Closing the modal cancels a pending autosave
    type(w, area, 'closing');
    d.querySelector('[data-fgan-close]').click();
    await tick(20);
    dlg(w).ok();
    await tick(200);
    ok('pending autosave cancelled on close', saves().length === 3, String(saves().length));

    done();
});

test('autosave off: typing never saves', async () => {
    const { ok, done } = checker();
    const { w, log } = await server({ autosave: false, autosaveDelay: 30 });
    const area = w.document.querySelector('[data-fgan-note="private"]');

    type(w, area, 'x');
    await tick(200);
    ok('no save', !log.some((r) => r.task === 'save'));
    done();
});

test('dirty stays set when text changed while the save was in flight', async () => {
    const { ok, done } = checker();
    const { w, log } = await server({ autosave: false });
    const d = w.document;
    const area = d.querySelector('[data-fgan-note="private"]');
    let release;
    const gate = new Promise((r) => { release = r; });

    w.fetch = async (url, init) => {
        log.push(Object.fromEntries(new URLSearchParams(init.body)));
        await gate;
        return { ok: true, status: 200, json: async () => ({ success: true, data: [{ type: 'private', revision: 9, modified: '2026-12-16T10:00:00+00:00', modifiedBy: 'Fero' }] }) };
    };

    type(w, area, 'first');
    d.querySelector('[data-fgan-save="private"]').click();
    await tick();
    type(w, area, 'first second');
    release();
    await tick(150);

    // Closing must still warn: the second edit was never saved.
    d.querySelector('[data-fgan-close]').click();
    await tick();
    const c = dlg(w);
    ok('still dirty -> close asks for confirmation', c.open);
    c.cancel();
    done();
});

test('Save & Close during an in-flight autosave closes once it succeeds', async () => {
    const { ok, done } = checker();
    const { w, log } = await server({ autosave: true, autosaveDelay: 30 });
    const d = w.document;
    const area = d.querySelector('[data-fgan-note="private"]');
    let release;
    const gate = new Promise((r) => { release = r; });

    w.fetch = async (url, init) => {
        log.push(Object.fromEntries(new URLSearchParams(init.body)));
        await gate;
        return { ok: true, status: 200, json: async () => ({ success: true, data: [{ type: 'private', revision: 9, modified: '2026-12-16T10:00:00+00:00', modifiedBy: 'Fero' }] }) };
    };

    type(w, area, 'text');
    await tick(100);
    ok('autosave in flight', log.filter((r) => r.task === 'save').length === 1);
    d.querySelector('[data-fgan-save="private"][data-fgan-close-after]').click();
    await tick(50);
    ok('modal still open while saving', d.getElementById('fgan-modal') ? !d.getElementById('fgan-modal').hidden : true);
    release();
    await tick(500);
    const modal = d.querySelector('.fgan-modal') || d.getElementById('fgan-modal');
    ok('closed after the save succeeded', modal && modal.hidden === true);
    ok('only one save request', log.filter((r) => r.task === 'save').length === 1);
    done();
});

test('confirm dialog: keyboard, backdrop, focus, inert, no window.confirm', async () => {
    const { ok, done } = checker();
    const { w } = await server({ autosave: false });
    const d = w.document;
    const modal = d.getElementById('fgan-modal');
    const area = d.querySelector('[data-fgan-note="private"]');

    type(w, area, 'dirty');
    d.querySelector('[data-fgan-close]').click();
    await tick();
    const c = dlg(w);
    ok('open: unsaved warning', c.open && c.text === 'There are unsaved changes. Close anyway?', String(c.text));
    ok('ok button says "Close without saving" (discard label) or default', c.el.querySelector('[data-fgan-confirm-ok]').textContent.length > 0);
    ok('cancel is focused by default', d.activeElement === c.el.querySelector('[data-fgan-confirm-cancel]'));
    ok('notes underneath are inert', Array.from(modal.children).filter((x) => x !== c.el).every((x) => x.hasAttribute('inert')));

    // Tab stays inside the dialog
    c.el.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true }));
    ok('Tab moves to the other button', d.activeElement === c.el.querySelector('[data-fgan-confirm-ok]'));
    c.el.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true }));
    ok('Tab wraps back', d.activeElement === c.el.querySelector('[data-fgan-confirm-cancel]'));

    // Escape cancels the dialog only
    d.activeElement.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
    await tick();
    ok('Escape closes the dialog', !c.open);
    ok('Escape does not close the notes modal', modal.hidden === false);
    ok('inert removed again', Array.from(modal.children).every((x) => !x.hasAttribute('inert')));
    ok('text kept', area.value === 'dirty');

    // Backdrop click cancels
    d.querySelector('[data-fgan-close]').click();
    await tick();
    c.el.click();
    await tick();
    ok('backdrop click cancels', !c.open && modal.hidden === false);

    // Second close request while the dialog is open is ignored (Esc on the document)
    d.querySelector('[data-fgan-close]').click();
    await tick();
    d.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    await tick();
    ok('still one open dialog, notes still open', c.open && modal.hidden === false);

    // Confirm discards and closes
    c.ok();
    await tick();
    ok('confirmed: notes modal closed', modal.hidden === true);
    ok('dialog hidden', !c.open);
    done();
});
