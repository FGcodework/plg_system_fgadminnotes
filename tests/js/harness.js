'use strict';

/*
 * Shared helpers for the client-side tests (node:test + jsdom).
 *
 * The real media/js/fgadminnotes.js is evaluated against the real modal
 * markup (fixtures/modal.html, generated from the plugin's PHP). Nothing
 * here mocks the plugin's own code - only the browser's network.
 *
 * If you change the modal markup in src/Extension/Fgadminnotes.php,
 * regenerate fixtures/modal.html (see tests/js/README.md).
 */

const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const ROOT = path.resolve(__dirname, '..', '..');
const src = fs.readFileSync(path.join(ROOT, 'media', 'js', 'fgadminnotes.js'), 'utf8');
const html = fs.readFileSync(path.join(__dirname, 'fixtures', 'modal.html'), 'utf8');

const tick = (ms = 80) => new Promise((resolve) => setTimeout(resolve, ms));

/**
 * Collects named checks so one test can run many of them against shared DOM
 * state and report every failure at once (not only the first).
 */
const checker = () => {
    const failures = [];
    let count = 0;

    const ok = (name, condition, extra = '') => {
        count++;

        if (!condition) {
            failures.push(extra ? `${name}  [${extra}]` : name);
        }
    };

    const done = () => {
        if (failures.length) {
            throw new Error(`${failures.length} of ${count} checks failed:\n  - ${failures.join('\n  - ')}`);
        }
    };

    return { ok, done };
};

/**
 * A fresh page with the plugin's script evaluated.
 *
 * @param {object} extra   Options merged over the defaults (what PHP passes via Joomla.getOptions).
 * @param {object} loaded  What the mocked "load" request returns for the two notes.
 */
const boot = async (extra = {}, loaded = {}) => {
    const dom = new JSDOM(`<!doctype html><html><body>${html}</body></html>`, {
        runScripts: 'outside-only',
        url: 'https://x.test/administrator/',
        pretendToBeVisual: true
    });
    const w = dom.window;
    const options = Object.assign({
        ajaxUrl: 'x',
        token: 'T',
        showShared: true,
        showPrivate: true,
        userId: 1,
        maxBytes: 1048576,
        sharedState: null,
        shortcut: '',
        text: {
            sizeTemplate: '{used} / {max}',
            fmt: { bold: 'bold text', italic: 'italic text', code: 'code', link: 'link text' }
        }
    }, extra);
    const data = {
        shared: Object.assign({ note: '', revision: 1 }, loaded.shared),
        private: Object.assign({ note: '', revision: 0 }, loaded.private)
    };

    w.Joomla = { getOptions: () => options };
    w.fetch = async () => ({ ok: true, status: 200, json: async () => ({ success: true, data: [data] }) });
    w.eval(src);
    await tick();

    return w;
};

/** Boots and opens the modal. */
const open = async (extra, loaded) => {
    const w = await boot(extra, loaded);

    w.document.getElementById('fgan-trigger').click();
    await tick(200);

    return w;
};

module.exports = { JSDOM, src, html, tick, checker, boot, open };
