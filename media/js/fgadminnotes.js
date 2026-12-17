/**
 * FG Admin Notes - back-end notes modal
 * (C) 2026 Fero - GPLv2+
 */
(() => {
    'use strict';

    // A small, deliberately limited Markdown-like renderer for the optional
    // "Preview" toggle - NOT a full CommonMark implementation, and never
    // touches what actually gets saved (the stored note is always the raw
    // source text the user typed; this only ever builds a throwaway HTML
    // string for display). Supports: **bold**/__bold__, *italic*/_italic_,
    // ~~strikethrough~~, `code`, [text](url) links (http/https/mailto only), "- "/"* " bullet
    // lists, "- [ ] " / "- [x] " task lists (clickable checkboxes), "1. "
    // numbered lists, "# ".."### " headings, "> " quotes, and
    // blank-line-separated paragraphs.
    //
    // Security: the ENTIRE source is HTML-escaped first, before any
    // Markdown syntax is interpreted. Every tag this renderer subsequently
    // produces is one of a small, hardcoded set (<strong>, <em>, <code>,
    // <del>, <a>, <ul>/<ol>/<li>, <h4>-<h6>, <blockquote>, <p>, <br>, <hr>) - there is no
    // path from note content to arbitrary/raw HTML, so a note containing
    // "<script>...</script>" (or any other markup) always renders as inert,
    // visible text, never executes.
    const escapeHtml = (str) => str
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');

    // Only a fully-qualified http(s)/mailto URL becomes a real link -
    // anything else (javascript:, data:, a bare/relative-looking string,
    // ...) is left as plain, unlinked (already-escaped) text instead.
    const sanitizeUrl = (url) => {
        const trimmed = url.trim();
        return /^(https?:|mailto:)/i.test(trimmed) ? trimmed : null;
    };

    const renderInline = (text) => {
        // Code spans and link targets are "stashed" behind opaque
        // placeholders while bold/italic run, then put back. Otherwise the
        // emphasis patterns would chew into `snake_case_code` and into URLs
        // such as https://example.com/subor_verzia_2.pdf. The placeholder
        // delimiters are private-use characters, stripped from the input
        // first so a note cannot forge one.
        const stash = [];
        const hold = (html) => `\uE000${stash.push(html) - 1}\uE001`;

        let out = text.replace(/[\uE000\uE001]/g, '');

        // Inline code first; its (already escaped) content is never
        // reinterpreted as bold/italic/link syntax.
        out = out.replace(/`([^`]+)`/g, (m, code) => hold(`<code>${code}</code>`));

        // [text](url): the URL may contain one level of balanced parentheses
        // (e.g. https://sk.wikipedia.org/wiki/Joomla_(CMS)). Stash only the opening/closing <a> tags (which carry
        // the URL); the label stays in the text so it can still be
        // bold/italic. The whole source was escaped up front, so `url` can
        // never contain a literal quote to break out of href="...".
        out = out.replace(/\[([^\]]+)\]\(((?:[^()]|\([^()]*\))+)\)/g, (m, label, url) => {
            const safeUrl = sanitizeUrl(url);
            return safeUrl && !/[\uE000\uE001]/.test(safeUrl)
                ? `${hold(`<a href="${safeUrl}" target="_blank" rel="noopener noreferrer">`)}${label}${hold('</a>')}`
                : m;
        });

        // Bold before italic, so **x** isn't partially eaten by the italic
        // pattern first. Underscore forms only count at a word boundary, so
        // identifiers like user_id or plg_system_x stay literal.
        out = out.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
        out = out.replace(/(^|[^\w])__([^_]+)__(?!\w)/g, '$1<strong>$2</strong>');
        out = out.replace(/\*([^*]+)\*/g, '<em>$1</em>');
        out = out.replace(/(^|[^\w])_([^_]+)_(?!\w)/g, '$1<em>$2</em>');
        // ~~strikethrough~~: no space just inside the markers, so a stray
        // pair like "a ~~ b ~~ c" stays literal.
        out = out.replace(/~~([^~\s](?:[^~]*[^~\s])?)~~/g, '<del>$1</del>');

        return out.replace(/\uE000(\d+)\uE001/g, (m, i) => stash[Number(i)]);
    };

    // Block parsing is line based (1.10.4): every line is classified on its
    // own, and consecutive lines of the same kind are merged into one element.
    // So a quote, list or heading placed directly under a line of text -
    // exactly what the toolbar produces - still renders as such, without
    // needing a blank line around it. A blank line always ends the current
    // group. The input is already HTML-escaped, so a literal '>' is "&gt;".
    const classifyLine = (line, index) => {
        // Horizontal rule: a line of only 3+ dashes, stars or underscores.
        if (/^(?:-{3,}|\*{3,}|_{3,})\s*$/.test(line)) {
            return { type: 'hr' };
        }

        if (/^&gt;/.test(line)) {
            return { type: 'quote', text: line.replace(/^&gt;\s?/, '') };
        }

        if (/^[-*]\s+/.test(line)) {
            const rest = line.replace(/^[-*]\s+/, '');
            // Task item: "- [ ] text" / "- [x] text". `line` is the index
            // of the source line, so a click in the preview can flip it.
            const task = rest.match(/^\[([ xX])\](?:\s+(.*))?$/);

            return task
                ? { type: 'ul', task: true, checked: task[1] !== ' ', text: task[2] || '', line: index }
                : { type: 'ul', text: rest };
        }

        if (/^\d+\.\s+/.test(line)) {
            return { type: 'ol', text: line.replace(/^\d+\.\s+/, '') };
        }

        // Heading: 1-3 '#' + a space, one line. Mapped to h4-h6 (not h1-h3)
        // so it never outranks the modal's own <h2> title or the admin
        // page's own heading structure.
        const heading = line.match(/^(#{1,3})\s+(.*)$/);

        if (heading) {
            return { type: 'heading', level: heading[1].length + 3, text: heading[2] };
        }

        return { type: 'p', text: line };
    };

    const renderItem = (item, interactive) => {
        if (!item.task) {
            return `<li>${renderInline(item.text)}</li>`;
        }

        // Only hardcoded attributes plus an integer line number: nothing
        // from the note itself reaches an attribute.
        return '<li class="fgan-task"><label>'
            + `<input type="checkbox" class="fgan-task-box" data-fgan-line="${item.line}"`
            + `${item.checked ? ' checked' : ''}${interactive ? '' : ' disabled'}>`
            + `<span class="fgan-task-text">${renderInline(item.text)}</span></label></li>`;
    };

    const renderGroup = (type, items, interactive) => {
        switch (type) {
            case 'quote':
                return `<blockquote>${items.map((i) => renderInline(i.text)).join('<br>')}</blockquote>`;
            case 'ul':
                return `<ul>${items.map((i) => renderItem(i, interactive)).join('')}</ul>`;
            case 'ol':
                return `<ol>${items.map((i) => `<li>${renderInline(i.text)}</li>`).join('')}</ol>`;
            default:
                // Plain paragraph: single newlines within it become <br>.
                return `<p>${items.map((i) => renderInline(i.text)).join('<br>')}</p>`;
        }
    };

    // `interactive` = the task checkboxes may be clicked (the field is
    // editable); otherwise they render disabled.
    const renderMarkdown = (source, interactive = false) => {
        const escaped = escapeHtml(source);
        const out = [];
        let type = null;
        let items = [];

        const flush = () => {
            if (type !== null && items.length) {
                out.push(renderGroup(type, items, interactive));
            }

            type = null;
            items = [];
        };

        escaped.split('\n').forEach((raw, index) => {
            const line = raw.replace(/\r$/, '');

            if (!line.trim()) {
                flush();
                return;
            }

            const info = classifyLine(line, index);

            if (info.type === 'hr') {
                flush();
                out.push('<hr>');
                return;
            }

            if (info.type === 'heading') {
                flush();
                out.push(`<h${info.level}>${renderInline(info.text)}</h${info.level}>`);
                return;
            }

            if (info.type !== type) {
                flush();
                type = info.type;
            }

            items.push(info);
        });

        flush();

        return out.join('\n');
    };

    // --- Markdown formatting helpers (1.10.0) ---------------------------
    // Pure functions: they never touch the DOM. Each returns the one edit
    // needed - replace value[rs..re) with `rep`, then select
    // [selStart..selEnd) of the NEW value - so the caller can apply it with
    // the browser's own undo stack.

    const FMT_WRAP = { bold: '**', italic: '*', code: '`' };

    const fmtWrap = (value, start, end, marker, placeholder) => {
        const m = marker.length;
        let s = start;
        let e = end;

        // Whitespace stays outside the markers ("**bold **" is not bold).
        while (s < e && /\s/.test(value[s])) {
            s++;
        }

        while (e > s && /\s/.test(value[e - 1])) {
            e--;
        }

        const sel = value.slice(s, e);

        if (sel === '') {
            return {
                rs: start,
                re: start,
                rep: marker + placeholder + marker,
                selStart: start + m,
                selEnd: start + m + placeholder.length
            };
        }

        // Toggle off: markers right around the selection...
        const single = marker === '*';
        const around = s - m >= 0
            && value.slice(s - m, s) === marker
            && value.slice(e, e + m) === marker
            // ...but "*x*" inside "**x**" is bold, not italic
            && !(single && (value[s - 2] === '*' || value[e + m] === '*'));

        if (around) {
            return { rs: s - m, re: e + m, rep: sel, selStart: s - m, selEnd: s - m + sel.length };
        }

        // ...or markers inside the selection itself.
        if (sel.length >= 2 * m && sel.startsWith(marker) && sel.endsWith(marker) && !(single && sel.startsWith('**'))) {
            const inner = sel.slice(m, sel.length - m);

            return { rs: s, re: e, rep: inner, selStart: s, selEnd: s + inner.length };
        }

        return { rs: s, re: e, rep: marker + sel + marker, selStart: s + m, selEnd: s + m + sel.length };
    };

    const fmtLink = (value, start, end, placeholder) => {
        let s = start;
        let e = end;

        while (s < e && /\s/.test(value[s])) {
            s++;
        }

        while (e > s && /\s/.test(value[e - 1])) {
            e--;
        }

        const sel = value.slice(s, e);
        const url = 'https://';

        if (sel === '') {
            return {
                rs: start,
                re: start,
                rep: `[${placeholder}](${url})`,
                selStart: start + 1,
                selEnd: start + 1 + placeholder.length
            };
        }

        if (/^(?:https?:\/\/|mailto:)\S+$/i.test(sel)) {
            // A URL is selected: it becomes the target, the text is a placeholder.
            return { rs: s, re: e, rep: `[${placeholder}](${sel})`, selStart: s + 1, selEnd: s + 1 + placeholder.length };
        }

        // Plain text is selected: it becomes the link text, caret goes to the URL.
        const urlStart = s + 1 + sel.length + 2;

        return { rs: s, re: e, rep: `[${sel}](${url})`, selStart: urlStart, selEnd: urlStart + url.length };
    };

    const FMT_BLOCK = /^([ \t]*)(?:#{1,6}[ \t]+|[-*+][ \t]+(?:\[[ xX]\](?:[ \t]+|$))?|\d+[.)][ \t]+|>[ \t]*)/;
    const FMT_HAS = {
        // A task item is not a plain bullet: the bullet button converts it.
        ul: /^[ \t]*[-*+][ \t]+(?!\[[ xX]\](?:[ \t]|$))/,
        task: /^[ \t]*[-*+][ \t]+\[[ xX]\](?:[ \t]|$)/,
        ol: /^[ \t]*\d+[.)][ \t]+/,
        quote: /^[ \t]*>/
    };

    const fmtLines = (value, start, end, kind) => {
        const lineStart = value.lastIndexOf('\n', start - 1) + 1;
        const lastChar = (end > start && value[end - 1] === '\n') ? end - 1 : end;
        let lineEnd = value.indexOf('\n', lastChar);

        if (lineEnd === -1) {
            lineEnd = value.length;
        }

        const lines = value.slice(lineStart, lineEnd).split('\n');
        const single = lines.length === 1;
        // Blank lines are skipped in a multi-line block, but a lone blank
        // line is exactly where someone wants to start a list/heading/quote.
        const targets = lines.filter((line) => single || line.trim() !== '');
        const remove = kind !== 'heading' && targets.length > 0 && targets.every((line) => FMT_HAS[kind].test(line));

        let nextLevel = 0;

        if (kind === 'heading') {
            const m = targets.length ? targets[0].match(/^[ \t]*(#{1,6})[ \t]+/) : null;
            const current = m ? m[1].length : 0;
            nextLevel = current >= 3 ? 0 : current + 1;
        }

        let n = 0;
        const out = lines.map((line) => {
            if (!single && line.trim() === '') {
                return line;
            }

            const body = line.replace(FMT_BLOCK, '$1');
            const indent = body.match(/^[ \t]*/)[0];
            const rest = body.slice(indent.length);

            if (remove) {
                return body;
            }

            n++;

            if (kind === 'ul') {
                return `${indent}- ${rest}`;
            }

            if (kind === 'ol') {
                return `${indent}${n}. ${rest}`;
            }

            if (kind === 'task') {
                return `${indent}- [ ] ${rest}`;
            }

            if (kind === 'quote') {
                return `${indent}> ${rest}`;
            }

            return nextLevel ? `${'#'.repeat(nextLevel)} ${rest}` : rest;
        });

        const rep = out.join('\n');

        if (start === end) {
            const caret = Math.max(lineStart, start + (out[0].length - lines[0].length));

            return { rs: lineStart, re: lineEnd, rep, selStart: caret, selEnd: caret };
        }

        return { rs: lineStart, re: lineEnd, rep, selStart: lineStart, selEnd: lineStart + rep.length };
    };

    // Replace value[rs..re) of a textarea. execCommand keeps the browser's
    // native undo stack; fall back to a plain assignment (plus an input
    // event so dirty tracking still sees it) where it is unavailable.
    const replaceRange = (area, rs, re, rep) => {
        const value = area.value;
        const expected = value.slice(0, rs) + rep + value.slice(re);
        let done = false;

        area.setSelectionRange(rs, re);

        try {
            done = document.execCommand('insertText', false, rep);
        } catch (err) {
            done = false;
        }

        if (!done || area.value !== expected) {
            area.value = expected;
            area.dispatchEvent(new Event('input', { bubbles: true }));
        }
    };

    const init = () => {
        const options = Joomla.getOptions('plg_system_fgadminnotes');

        if (!options) {
            return;
        }

        const trigger = document.getElementById('fgan-trigger');
        const overlay = document.getElementById('fgan-overlay');
        const modal   = document.getElementById('fgan-modal');

        if (!trigger || !modal || !overlay) {
            return;
        }

        // Try to place the trigger button into the admin header (Atum),
        // otherwise it stays fixed at the bottom right (CSS fallback).
        // Native structure: .header-item > .header-item-content > button
        const headerItems = document.querySelector('.header-items');

        if (headerItems) {
            const wrapper = document.createElement('div');
            wrapper.className = 'header-item fgan-header-item';

            const content = document.createElement('div');
            content.className = 'header-item-content';
            content.appendChild(trigger);
            wrapper.appendChild(content);

            headerItems.insertBefore(wrapper, headerItems.firstChild);
            trigger.classList.add('fgan-in-header');
        }

        const dirty = { shared: false, private: false };
        const revision = { shared: 0, private: 0 };
        const decryptBlocked = { shared: false, private: false };

        // Overlapping-save protection (see saveNote()): a pending flag to
        // block a second save from ever starting, a monotonic per-type
        // request id so a response can recognise it's been superseded, and
        // an AbortController per type to actually cancel an abandoned
        // request rather than just ignoring its eventual response.
        const savePending = { shared: false, private: false };
        const saveRequestId = { shared: 0, private: 0 };
        const saveAbortControllers = { shared: null, private: null };

        // 1.13.0: the next save must archive the state it replaces even if
        // the same person saved a moment ago (first save after a restore
        // from the history, and "overwrite anyway"); a "Save & Close" asked
        // for while an autosave is still in flight; the autosave timers.
        const forceArchive = { shared: false, private: false };
        const closeWhenDone = { shared: false, private: false };
        const autosaveTimers = { shared: null, private: null };

        // Distinguishes a genuine, server-provided error message (always
        // safe to show directly - see onAjaxFgadminnotes()'s sanitizing
        // try/catch on the PHP side) from a raw HTTP-level failure where
        // there is no server message to trust (e.g. the request never even
        // reached PHP). Only the former should replace the generic
        // options.text.saveError/loadError fallback text.
        class FganAjaxError extends Error {
            constructor(message, hasServerMessage) {
                super(message);
                this.hasServerMessage = hasServerMessage;
            }
        }

        const ajax = (params, signal) => {
            const url = new URL(options.ajaxUrl, window.location.origin + window.location.pathname.replace(/[^/]*$/, ''));
            const body = new URLSearchParams(params);
            body.set(options.token, '1');

            // Always POST, everything (task, type, note, revision, the CSRF
            // token) in the body - never in the URL, so none of it ends up
            // in server/proxy access logs or browser history. `cache:
            // 'no-store'` stops the browser itself from caching a response
            // that can contain note content, on top of the server's own
            // Cache-Control: no-store header. `signal` (when passed) lets
            // the caller abort this request outright, e.g. a save that gets
            // superseded by a newer one before it completes.
            return fetch(url.toString(), {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: body.toString(),
                credentials: 'same-origin',
                cache: 'no-store',
                signal
            }).then((response) => {
                if (!response.ok) {
                    // No JSON body to trust here - purely an HTTP-level
                    // failure (e.g. a proxy/webserver error before PHP ran).
                    throw new FganAjaxError(`HTTP ${response.status}`, false);
                }
                return response.json();
            }).then((json) => {
                if (!json.success) {
                    // The server's own message - already sanitized and
                    // localized server-side (see onAjaxFgadminnotes()),
                    // so it's always safe and far more specific than a
                    // blanket "Save/Load failed" (expired session, invalid
                    // token, missing permission, note too long, ...).
                    throw new FganAjaxError(json.message || 'Error', true);
                }
                return json.data;
            });
        };

        const setSaveButtonsDisabled = (type, disabled) => {
            modal.querySelectorAll(`[data-fgan-save="${type}"]`).forEach((btn) => {
                btn.disabled = disabled;
            });
        };

        // Prefer the server's own message (specific, already sanitized and
        // localized - see FganAjaxError/onAjaxFgadminnotes()) over the
        // generic fallback text, whenever one is actually available.
        const errorMessage = (err, fallback) => (
            (err instanceof FganAjaxError && err.hasServerMessage && err.message) ? err.message : fallback
        );

        const showDecryptError = (type) => {
            const banner = modal.querySelector(`[data-fgan-decrypt-error="${type}"]`);
            const textarea = modal.querySelector(`[data-fgan-note="${type}"]`);

            if (banner) {
                banner.hidden = false;
            }

            // Leave the field blank rather than showing a misleading "empty
            // note" - the server sent note: null specifically to distinguish
            // this from a genuinely empty note.
            if (textarea) {
                exitPreview(type);
                textarea.value = '';
                textarea.readOnly = true;
                textarea.classList.add('fgan-blocked');
            }

            decryptBlocked[type] = true;
            setSaveButtonsDisabled(type, true);
            refreshTools(type);
        };

        const hideDecryptError = (type) => {
            const banner = modal.querySelector(`[data-fgan-decrypt-error="${type}"]`);
            const textarea = modal.querySelector(`[data-fgan-note="${type}"]`);

            if (banner) {
                banner.hidden = true;
            }

            if (textarea) {
                textarea.classList.remove('fgan-blocked');
            }

            decryptBlocked[type] = false;
            setSaveButtonsDisabled(type, false);
            refreshTools(type);
        };

        const setStatus = (type, text, cssClass) => {
            const el = modal.querySelector(`[data-fgan-status="${type}"]`);
            if (el) {
                el.textContent = text || '';
                el.className = `fgan-status ${cssClass || ''}`;
            }
        };

        // Fills in a {name}/{date} template with a locale-formatted date -
        // the date has to be formatted client-side (the admin's own
        // browser locale and timezone), so this can't be done fully
        // server-side. Returns null when there's nothing to show yet (a
        // note that has never been saved has no modified/modifiedBy at all).
        const formatMeta = (template, name, isoDate) => {
            if (!name || !isoDate) {
                return null;
            }

            const date = new Date(isoDate);

            if (Number.isNaN(date.getTime())) {
                return null;
            }

            const formatted = date.toLocaleString(document.documentElement.lang || undefined, {
                dateStyle: 'medium',
                timeStyle: 'short'
            });

            return template.replace('{name}', name).replace('{date}', formatted);
        };

        const setMeta = (type, modified, modifiedBy) => {
            const el = modal.querySelector(`[data-fgan-meta="${type}"]`);
            if (!el) {
                return;
            }

            const text = formatMeta(options.text.metaTemplate, modifiedBy, modified);

            if (text) {
                el.textContent = text;
                el.hidden = false;
            } else {
                el.hidden = true;
            }
        };

        const setConflictMeta = (type, modified, modifiedBy) => {
            const el = modal.querySelector(`[data-fgan-conflict-meta="${type}"]`);
            if (!el) {
                return;
            }

            const text = formatMeta(options.text.conflictMetaTemplate, modifiedBy, modified);

            if (text) {
                el.textContent = text;
                el.hidden = false;
            } else {
                el.hidden = true;
            }
        };

        // --- 1.9.0: size counter, .md export, "shared note changed" dot ---

        const maxBytes = Number(options.maxBytes) || 1048576;
        const utf8 = (typeof TextEncoder !== 'undefined') ? new TextEncoder() : null;

        const byteLength = (str) => (utf8 ? utf8.encode(str).length : unescape(encodeURIComponent(str)).length);

        const formatBytes = (n) => {
            if (n < 1024) {
                return `${n} B`;
            }

            if (n < 1048576) {
                return `${(n / 1024).toFixed(1)} KB`;
            }

            return `${(n / 1048576).toFixed(2)} MB`;
        };

        const refreshTools = (type) => {
            const textarea = modal.querySelector(`[data-fgan-note="${type}"]`);
            const counter = modal.querySelector(`[data-fgan-size="${type}"]`);
            const exportBtn = modal.querySelector(`[data-fgan-export="${type}"]`);

            if (!textarea) {
                return;
            }

            const used = byteLength(textarea.value);

            if (counter) {
                counter.textContent = (options.text.sizeTemplate || '{used} / {max}')
                    .replace('{used}', formatBytes(used))
                    .replace('{max}', formatBytes(maxBytes));
                counter.classList.toggle('fgan-size-warn', used >= maxBytes * 0.9 && used <= maxBytes);
                counter.classList.toggle('fgan-size-over', used > maxBytes);
            }

            if (exportBtn) {
                // Nothing to download for an empty field, and a field blocked
                // by a decrypt error is deliberately blank.
                exportBtn.disabled = used === 0 || decryptBlocked[type];
            }

            syncToolbar(type);
        };

        // Formatting toolbar: usable only while the textarea itself is
        // editable and visible (not read-only, not showing the preview, not
        // blocked by a decrypt error).
        const syncToolbar = (type) => {
            const textarea = modal.querySelector(`[data-fgan-note="${type}"]`);
            const toolbar = modal.querySelector(`[data-fgan-fmt-toolbar="${type}"]`);

            if (!textarea || !toolbar) {
                return;
            }

            const off = textarea.readOnly || textarea.hidden || decryptBlocked[type];

            toolbar.querySelectorAll('[data-fgan-fmt]').forEach((btn) => {
                btn.disabled = off;
            });
        };

        const applyFormat = (type, kind) => {
            const area = modal.querySelector(`[data-fgan-note="${type}"]`);

            if (!area || area.readOnly || area.hidden || decryptBlocked[type]) {
                return;
            }

            const t = options.text.fmt || {};
            const value = area.value;
            const start = area.selectionStart;
            const end = area.selectionEnd;
            let edit;

            if (FMT_WRAP[kind]) {
                edit = fmtWrap(value, start, end, FMT_WRAP[kind], t[kind] || kind);
            } else if (kind === 'link') {
                edit = fmtLink(value, start, end, t.link || 'link');
            } else {
                edit = fmtLines(value, start, end, kind);
            }

            area.focus();
            replaceRange(area, edit.rs, edit.re, edit.rep);
            area.setSelectionRange(edit.selStart, edit.selEnd);
        };

        const exportNote = (type) => {
            const textarea = modal.querySelector(`[data-fgan-note="${type}"]`);

            if (!textarea || textarea.value === '' || decryptBlocked[type]) {
                return;
            }

            const stamp = new Date().toISOString().slice(0, 10);
            const url = URL.createObjectURL(new Blob([textarea.value], { type: 'text/markdown;charset=utf-8' }));
            const link = document.createElement('a');

            link.href = url;
            link.download = `fg-admin-notes-${type}-${stamp}.md`;
            document.body.appendChild(link);
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
        };

        const dot = trigger.querySelector('.fgan-dot');
        const dotText = trigger.querySelector('.fgan-dot-text');

        const setDot = (visible) => {
            if (dot) {
                dot.hidden = !visible;
            }

            if (dotText) {
                dotText.hidden = !visible;
            }
        };

        // Opening the modal (or saving the note yourself) counts as "seen".
        // The server records it (per user, in the database) as part of the
        // load/save request itself; here only the dot is hidden.
        const markSharedSeen = () => {
            setDot(false);
        };

        const state = options.sharedState;

        if (state && state.revision > 0 && state.modifiedBy !== options.userId && state.seen !== state.revision) {
            setDot(true);
        }

        // "Notes exist" marker on the button: the server's answer on page
        // load; once the notes have been loaded or saved here, what is in the
        // fields (an unreadable note counts as existing).
        const setHasNotes = (has) => {
            trigger.classList.toggle('fgan-has-notes', !!has);
        };

        const syncHasNotes = () => {
            if (options.hasNotes === undefined) {
                return;
            }

            let has = false;

            modal.querySelectorAll('.fgan-textarea[data-fgan-note]').forEach((el) => {
                if (el.value !== '' || decryptBlocked[el.dataset.fganNote]) {
                    has = true;
                }
            });

            setHasNotes(has);
        };

        setHasNotes(options.hasNotes);

        const loadNotes = () => {
            const textareas = modal.querySelectorAll('.fgan-textarea[data-fgan-note]');

            // Protection 1: block typing while the fetch is in flight, so a
            // fast typist can't have their draft overwritten below. Skipped
            // for a field that already has unsaved edits (dirty) - it will
            // never be touched by this load regardless (see Protection 2),
            // so there is nothing to protect it against and no reason to
            // freeze it even briefly on every reopen.
            textareas.forEach((el) => {
                if (!dirty[el.dataset.fganNote]) {
                    el.readOnly = true;
                }
            });

            ['shared', 'private'].forEach((t) => {
                setStatus(t, options.text.loading);
                if (!dirty[t]) {
                    hideConflict(t);
                }
            });

            ajax({ task: 'load' })
                .then((data) => {
                    // com_ajax wraps plugin results in an array
                    const result = Array.isArray(data) ? data[0] : data;

                    ['shared', 'private'].forEach((type) => {
                        const textarea = modal.querySelector(`[data-fgan-note="${type}"]`);
                        const entry = result && result[type];

                        if (!entry) {
                            setStatus(type, '');
                            return;
                        }

                        // Never touch a field the user is actively editing -
                        // not to overwrite its value, and not to slap a
                        // decrypt-error banner over their in-progress text
                        // either. It's re-evaluated the next time this loads
                        // with nothing unsaved (e.g. after they save or
                        // discard their changes).
                        if (dirty[type]) {
                            setStatus(type, '');
                            return;
                        }

                        if (entry.decryptError) {
                            // Data exists but can't be authenticated/decrypted
                            // (corrupted, tampered, or the site secret
                            // changed). Never treat this as an empty note -
                            // block the field until the user explicitly
                            // acknowledges the risk (see the ack handler).
                            revision[type] = entry.revision || 0;
                            showDecryptError(type);
                            // Who/when last touched the note is still valid,
                            // known metadata even though the content itself
                            // can't be read right now.
                            setMeta(type, entry.modified, entry.modifiedBy);
                            setStatus(type, '');
                            return;
                        }

                        // A field that was previously blocked (e.g. the modal
                        // was reopened after the secret got fixed) unblocks
                        // itself on a clean load.
                        if (decryptBlocked[type]) {
                            hideDecryptError(type);
                        }

                        if (textarea) {
                            exitPreview(type);
                            textarea.value = entry.note || '';
                            revision[type] = entry.revision || 0;
                        }

                        setMeta(type, entry.modified, entry.modifiedBy);
                        setStatus(type, '');
                    });

                    ['shared', 'private'].forEach(refreshTools);
                    syncHasNotes();

                    if (result && result.shared) {
                        markSharedSeen();
                    }
                })
                .catch((err) => {
                    const msg = errorMessage(err, options.text.loadError);
                    ['shared', 'private'].forEach((t) => setStatus(t, msg, 'fgan-error'));
                })
                .finally(() => {
                    // Fields blocked by a decrypt error stay read-only until
                    // the user explicitly acknowledges via showDecryptError()'s
                    // ack button. Fields marked data-fgan-view-only are
                    // permanently read-only for this user (no shared-edit
                    // permission) - neither is unlocked here.
                    textareas.forEach((el) => {
                        const type = el.dataset.fganNote;
                        if (el.dataset.fganViewOnly === '1') {
                            return;
                        }
                        if (!type || !decryptBlocked[type]) {
                            el.readOnly = false;
                        }
                    });

                    ['shared', 'private'].forEach(syncToolbar);
                });
        };

        const showConflict = (type, serverNote, serverRevision, serverDecryptError, serverModified, serverModifiedBy) => {
            const banner = modal.querySelector(`[data-fgan-conflict="${type}"]`);
            const preview = modal.querySelector(`[data-fgan-conflict-server="${type}"]`);
            const errorMsg = modal.querySelector(`[data-fgan-conflict-server-decrypt-error="${type}"]`);
            const reloadBtn = modal.querySelector(`[data-fgan-conflict-resolve="reload"][data-fgan-conflict-type="${type}"]`);

            if (serverDecryptError) {
                // Nothing valid to preview or load - disable "load current
                // version" so it can't silently replace the field with an
                // empty string. "Overwrite anyway" remains a deliberate,
                // explicit choice the user can still make.
                if (preview) {
                    preview.hidden = true;
                    preview.value = '';
                }
                if (errorMsg) {
                    errorMsg.hidden = false;
                }
                if (reloadBtn) {
                    reloadBtn.disabled = true;
                }
                // Who/when is still valid metadata even without the content.
                setConflictMeta(type, serverModified, serverModifiedBy);
            } else {
                if (preview) {
                    preview.hidden = false;
                    preview.value = serverNote || '';
                }
                if (errorMsg) {
                    errorMsg.hidden = true;
                }
                if (reloadBtn) {
                    reloadBtn.disabled = false;
                }
                setConflictMeta(type, serverModified, serverModifiedBy);
            }

            if (banner) {
                banner.hidden = false;
                banner.dataset.fganServerRevision = String(serverRevision || 0);
            }
        };

        const hideConflict = (type) => {
            const banner = modal.querySelector(`[data-fgan-conflict="${type}"]`);
            if (banner) {
                banner.hidden = true;
            }
        };

        const saveNote = (type, closeAfter = false, auto = false) => {
            const textarea = modal.querySelector(`[data-fgan-note="${type}"]`);

            if (!textarea) {
                return;
            }

            window.clearTimeout(autosaveTimers[type]);
            autosaveTimers[type] = null;

            // Never let two save requests for the same field race each
            // other. Buttons are disabled below for the normal click path,
            // but this guard also covers any other trigger (Ctrl+S, the
            // conflict banner's "overwrite anyway") firing while a save for
            // this type is already in flight - the extra trigger is simply
            // ignored; the user can act again once the current save settles.
            if (savePending[type]) {
                // A "Save & Close" that arrives while an (auto)save is already
                // running is remembered and honoured when that save succeeds.
                if (closeAfter) {
                    closeWhenDone[type] = true;
                }

                return;
            }

            // Defensive cleanup only - savePending above should already
            // prevent a previous request for this type from still being in
            // flight here, but abort it outright if one somehow is.
            if (saveAbortControllers[type]) {
                saveAbortControllers[type].abort();
            }

            const controller = new AbortController();
            saveAbortControllers[type] = controller;

            const myRequestId = ++saveRequestId[type];
            savePending[type] = true;

            // An autosave stays quiet while it runs (no flickering buttons
            // or "Loading..." under the user's hands).
            if (!auto) {
                setSaveButtonsDisabled(type, true);
                setStatus(type, options.text.loading);
            }

            // What this request carries: the user may keep typing while it
            // is in flight, and that text is NOT saved by it.
            const sentValue = textarea.value;
            const sentArchive = forceArchive[type];

            ajax({
                task: 'save',
                type,
                note: sentValue,
                revision: String(revision[type] || 0),
                archive: sentArchive ? '1' : '0'
            }, controller.signal)
                .then((data) => {
                    // A newer save for this type has since started (should
                    // be unreachable given the guard above, but this is the
                    // safety net) - discard this stale response entirely;
                    // the newer request owns this field's state from here.
                    if (myRequestId !== saveRequestId[type]) {
                        return;
                    }

                    const result = Array.isArray(data) ? data[0] : data;

                    if (result && result.conflict) {
                        // Someone else saved a newer revision first - do NOT
                        // overwrite anything automatically, let the user decide.
                        setStatus(type, '');
                        showConflict(type, result.serverNote, result.serverRevision, result.serverDecryptError, result.serverModified, result.serverModifiedBy);
                        return;
                    }

                    hideConflict(type);
                    dirty[type] = textarea.value !== sentValue;
                    revision[type] = (result && result.revision) || revision[type];

                    if (sentArchive) {
                        forceArchive[type] = false;
                    }

                    refreshTools(type);
                    syncHasNotes();

                    // New version(s) may have been archived by this save.
                    refreshHistory(type);

                    // Typing continued while the request was in flight.
                    if (dirty[type]) {
                        scheduleAutosave(type);
                    }

                    if (type === 'shared') {
                        markSharedSeen();
                    }

                    setMeta(type, result && result.modified, result && result.modifiedBy);
                    setStatus(type, auto ? options.text.autosaved : options.text.saved, 'fgan-success');

                    if (closeAfter || closeWhenDone[type]) {
                        // Close only after a successful save; dirty flag is
                        // already cleared, so no "unsaved changes" prompt.
                        setTimeout(() => closeModal(), 150);
                    } else {
                        setTimeout(() => setStatus(type, ''), 2500);
                    }
                })
                .catch((err) => {
                    // Aborted because a newer save superseded this one -
                    // not a real failure; the newer request's own handler
                    // owns the status feedback from here.
                    if ((err && err.name === 'AbortError') || myRequestId !== saveRequestId[type]) {
                        return;
                    }

                    // On failure keep the modal open so nothing is lost
                    setStatus(type, errorMessage(err, options.text.saveError), 'fgan-error');
                })
                .finally(() => {
                    // A superseded request's own finally() must not clear
                    // the pending state or re-enable buttons on behalf of
                    // the newer request that's still running.
                    if (myRequestId !== saveRequestId[type]) {
                        return;
                    }

                    savePending[type] = false;
                    closeWhenDone[type] = false;
                    setSaveButtonsDisabled(type, false);
                });
        };

        // --- 1.13.0: version history ---
        const hText = options.text.history || {};
        const historyBox = (type) => modal.querySelector(`[data-fgan-history="${type}"]`);

        const historyItem = (type, v) => {
            const li = document.createElement('li');
            li.className = 'fgan-history-item';

            const head = document.createElement('div');
            head.className = 'fgan-history-head';

            const when = document.createElement('span');
            when.className = 'fgan-history-when';
            when.textContent = formatMeta(hText.itemTemplate || '{name}, {date}', v.modifiedBy || '?', v.modified) || '';
            head.appendChild(when);

            const size = document.createElement('span');
            size.className = 'fgan-history-size';
            size.textContent = v.decryptError ? '' : formatBytes(v.bytes);
            head.appendChild(size);
            li.appendChild(head);

            const preview = document.createElement('p');
            preview.className = 'fgan-history-preview';

            if (v.decryptError) {
                preview.textContent = hText.unreadable || '';
            } else if (v.bytes === 0) {
                preview.textContent = hText.emptyVersion || '';
            } else {
                preview.textContent = v.bytes > v.preview.length ? `${v.preview}...` : v.preview;
            }

            li.appendChild(preview);

            const actions = document.createElement('div');
            actions.className = 'fgan-history-actions';

            const mkButton = (cls, label, attr) => {
                const b = document.createElement('button');
                b.type = 'button';
                b.className = `btn btn-sm ${cls}`;
                b.textContent = label;
                b.setAttribute(attr, String(v.id));
                b.dataset.fganHistoryType = type;
                return b;
            };

            if (!v.decryptError) {
                actions.appendChild(mkButton('btn-secondary', hText.restore || 'Restore', 'data-fgan-history-restore'));
            }

            actions.appendChild(mkButton('btn-outline-danger', hText.delete || 'Delete', 'data-fgan-history-delete'));
            li.appendChild(actions);

            return li;
        };

        const loadHistory = (type) => {
            const box = historyBox(type);

            if (!box || !options.historyEnabled) {
                return;
            }

            const list = box.querySelector('[data-fgan-history-list]');
            const info = box.querySelector('[data-fgan-history-info]');
            const clear = box.querySelector('[data-fgan-history-clear]');

            info.textContent = hText.loading || '';

            ajax({ task: 'history', type })
                .then((data) => {
                    const result = Array.isArray(data) ? data[0] : data;
                    const versions = (result && result.versions) || [];

                    list.textContent = '';
                    versions.forEach((v) => list.appendChild(historyItem(type, v)));
                    info.textContent = versions.length ? '' : (hText.empty || '');

                    if (clear) {
                        clear.hidden = versions.length === 0;
                    }
                })
                .catch((err) => {
                    info.textContent = errorMessage(err, hText.error || '');
                });
        };

        // Refresh the list after something changed it - only if it is open.
        const refreshHistory = (type) => {
            const box = historyBox(type);

            if (box && box.open) {
                loadHistory(type);
            }
        };

        // <details> "toggle" does not bubble - listen in the capture phase.
        modal.addEventListener('toggle', (e) => {
            const box = e.target.closest ? e.target.closest('[data-fgan-history]') : null;

            if (box && box === e.target && box.open) {
                loadHistory(box.dataset.fganHistory);
            }
        }, true);

        const restoreVersion = (type, id) => {
            const textarea = modal.querySelector(`[data-fgan-note="${type}"]`);

            if (!textarea || textarea.dataset.fganViewOnly === '1') {
                return;
            }

            if (decryptBlocked[type]) {
                setStatus(type, hText.blocked || '', 'fgan-error');
                return;
            }

            if (dirty[type]) {
                confirmDialog(hText.replaceConfirm || '', hText.restore, false).then((ok) => {
                    if (ok) {
                        fetchAndRestore(type, id, textarea);
                    }
                });

                return;
            }

            fetchAndRestore(type, id, textarea);
        };

        const fetchAndRestore = (type, id, textarea) => {
            ajax({ task: 'historyText', type, id: String(id) })
                .then((data) => {
                    const result = Array.isArray(data) ? data[0] : data;

                    exitPreview(type);
                    textarea.value = (result && result.note) || '';
                    dirty[type] = true;
                    // Keep the note that is being replaced as a version too.
                    forceArchive[type] = true;
                    refreshTools(type);
                    setStatus(type, hText.restored || '', 'fgan-success');
                    textarea.focus();
                })
                .catch((err) => {
                    setStatus(type, errorMessage(err, hText.error || ''), 'fgan-error');
                });
        };

        const deleteVersions = (type, id) => {
            const all = id === null;

            confirmDialog(all ? (hText.confirmDeleteAll || '') : (hText.confirmDelete || ''), all ? hText.deleteAll : hText.delete).then((ok) => {
                if (!ok) {
                    return;
                }

                ajax(all ? { task: 'historyDelete', type, all: '1' } : { task: 'historyDelete', type, id: String(id) })
                    .then(() => loadHistory(type))
                    .catch((err) => {
                        const info = historyBox(type) && historyBox(type).querySelector('[data-fgan-history-info]');

                        if (info) {
                            info.textContent = errorMessage(err, hText.error || '');
                        }
                    });
            });
        };

        modal.addEventListener('click', (e) => {
            const restore = e.target.closest ? e.target.closest('[data-fgan-history-restore]') : null;

            if (restore) {
                restoreVersion(restore.dataset.fganHistoryType, Number(restore.getAttribute('data-fgan-history-restore')));
                return;
            }

            const del = e.target.closest ? e.target.closest('[data-fgan-history-delete]') : null;

            if (del) {
                deleteVersions(del.dataset.fganHistoryType, Number(del.getAttribute('data-fgan-history-delete')));
                return;
            }

            const clearAll = e.target.closest ? e.target.closest('[data-fgan-history-clear]') : null;

            if (clearAll) {
                deleteVersions(clearAll.dataset.fganHistoryClear, null);
            }
        });

        // --- 1.13.0: autosave ---
        // Fires a few seconds after the last keystroke, only while the modal
        // is open and only when it is safe: the field is editable, there is
        // no unresolved conflict and no save is already running. Any failure
        // (conflict, rate limit, network) leaves the note dirty and simply
        // waits for the next keystroke - it never retries in a loop.
        const autosaveNow = (type) => {
            autosaveTimers[type] = null;

            const textarea = modal.querySelector(`[data-fgan-note="${type}"]`);
            const banner = modal.querySelector(`[data-fgan-conflict="${type}"]`);

            if (!options.autosave || modal.hidden || !textarea || !dirty[type] || savePending[type]
                || decryptBlocked[type] || textarea.readOnly || textarea.dataset.fganViewOnly === '1'
                || (banner && !banner.hidden)) {
                return;
            }

            saveNote(type, false, true);
        };

        const scheduleAutosave = (type) => {
            if (!options.autosave) {
                return;
            }

            window.clearTimeout(autosaveTimers[type]);
            autosaveTimers[type] = window.setTimeout(() => autosaveNow(type), Number(options.autosaveDelay) || 3000);
        };

        // Focus/keyboard management for the modal (see openModal/closeModal
        // and the Tab-trap in the keydown handler below):
        // - previouslyFocusedElement: what had focus before opening, so it
        //   can be restored on close instead of leaving focus on <body>.
        // - inertedElements: the top-level page elements we ourselves made
        //   inert while the modal is open, tracked so we only ever remove
        //   inert from elements we actually added it to.
        let previouslyFocusedElement = null;
        let inertedElements = [];

        const setBackgroundInert = (makeInert) => {
            if (makeInert) {
                inertedElements = Array.from(document.body.children).filter((el) => el !== overlay && el !== modal);
                inertedElements.forEach((el) => el.setAttribute('inert', ''));
            } else {
                inertedElements.forEach((el) => el.removeAttribute('inert'));
                inertedElements = [];
            }
        };

        // Elements a keyboard user can land on inside the modal, in DOM
        // (visual) order - used both to pick the first focus target on open
        // and to trap Tab/Shift+Tab within the modal while it's open.
        const isVisible = (el) => {
            if (el.hidden || el.closest('[hidden]')) {
                return false;
            }
            const style = window.getComputedStyle(el);
            return style.display !== 'none' && style.visibility !== 'hidden';
        };

        const getFocusableElements = () => Array.from(
            modal.querySelectorAll('a[href], button:not([disabled]), textarea:not([disabled]), input:not([disabled]), select:not([disabled]), summary, [tabindex]')
        )
            // A roving-tabindex control (e.g. the currently unselected tab
            // button, per the ARIA tabs pattern) is deliberately removed
            // from the sequential Tab order - it's still reachable via
            // ArrowLeft/Right. The base selector above matches it anyway
            // (a <button> matches button:not([disabled]) regardless of its
            // tabindex), so this exclusion has to be applied uniformly
            // afterwards, not folded into just one clause of the selector.
            .filter((el) => el.getAttribute('tabindex') !== '-1')
            .filter(isVisible);

        const openModal = () => {
            previouslyFocusedElement = document.activeElement;

            overlay.hidden = false;
            modal.hidden = false;
            document.body.classList.add('fgan-open');
            trigger.setAttribute('aria-expanded', 'true');
            setBackgroundInert(true);

            // Reload every time the modal opens - not just the first time -
            // so a shared note someone else changed since the last open is
            // never silently stale. loadNotes() itself guarantees a field
            // with unsaved local edits (dirty) is never touched, so this is
            // always safe to call.
            loadNotes();

            const firstArea = modal.querySelector('.fgan-panel.active .fgan-textarea');
            if (firstArea) {
                firstArea.focus();
            }
        };

        // --- 1.14.4: in-page confirmation (replaces window.confirm) ---
        // A small dialog layered over the notes modal: message, a safe
        // "Cancel" (focused by default, Escape and a click on the backdrop
        // also cancel) and the confirming button. Resolves true / false.
        // The notes underneath are made inert while it is open.
        let confirmEl = null;
        let confirmOpen = false;

        const confirmDialog = (message, okLabel, danger = true) => new Promise((resolve) => {
            if (confirmOpen) {
                resolve(false);
                return;
            }

            const cText = options.text.confirm || {};

            if (!confirmEl) {
                confirmEl = document.createElement('div');
                confirmEl.className = 'fgan-confirm';
                confirmEl.hidden = true;
                confirmEl.innerHTML = '<div class="fgan-confirm-box" role="alertdialog" aria-modal="true" aria-labelledby="fgan-confirm-title">'
                    + '<div class="fgan-confirm-icon" aria-hidden="true">'
                    + '<svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
                    + '<circle cx="12" cy="12" r="10"></circle><path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 3-3 3"></path><path d="M12 17h.01"></path></svg></div>'
                    + '<h2 class="fgan-confirm-title" id="fgan-confirm-title"></h2>'
                    + '<p class="fgan-confirm-text" id="fgan-confirm-text"></p>'
                    + '<div class="fgan-confirm-actions">'
                    + '<button type="button" class="btn" data-fgan-confirm-cancel></button>'
                    + '<button type="button" class="btn" data-fgan-confirm-ok></button>'
                    + '</div></div>';
                modal.appendChild(confirmEl);
            }

            const box = confirmEl.querySelector('.fgan-confirm-box');
            const okBtn = confirmEl.querySelector('[data-fgan-confirm-ok]');
            const cancelBtn = confirmEl.querySelector('[data-fgan-confirm-cancel]');
            const previous = document.activeElement;

            confirmEl.querySelector('.fgan-confirm-title').textContent = cText.title || '';
            confirmEl.querySelector('.fgan-confirm-text').textContent = message;
            box.setAttribute('aria-describedby', 'fgan-confirm-text');
            okBtn.textContent = okLabel || cText.ok || 'OK';
            okBtn.className = `btn ${danger ? 'btn-danger' : 'btn-primary'}`;
            cancelBtn.textContent = cText.cancel || 'Cancel';

            const others = Array.from(modal.children).filter((c) => c !== confirmEl);

            others.forEach((c) => c.setAttribute('inert', ''));
            confirmOpen = true;
            confirmEl.hidden = false;
            cancelBtn.focus();

            const finish = (result) => {
                confirmEl.removeEventListener('click', onClick);
                confirmEl.removeEventListener('keydown', onKey);
                confirmEl.hidden = true;
                confirmOpen = false;
                others.forEach((c) => c.removeAttribute('inert'));

                if (previous && document.body.contains(previous) && previous.focus) {
                    previous.focus();
                }

                resolve(result);
            };

            const onClick = (e) => {
                if (e.target.closest('[data-fgan-confirm-ok]')) {
                    finish(true);
                } else if (e.target.closest('[data-fgan-confirm-cancel]') || e.target === confirmEl) {
                    finish(false);
                }
            };

            const onKey = (e) => {
                // Nothing typed here may reach the notes underneath.
                e.stopPropagation();

                if (e.key === 'Escape') {
                    e.preventDefault();
                    finish(false);
                } else if (e.key === 'Tab') {
                    e.preventDefault();
                    (document.activeElement === cancelBtn ? okBtn : cancelBtn).focus();
                }
            };

            confirmEl.addEventListener('click', onClick);
            confirmEl.addEventListener('keydown', onKey);
        });

        const reallyCloseModal = () => {
            // Closing with unsaved text was just confirmed: an autosave must
            // not quietly save it afterwards.
            ['shared', 'private'].forEach((t) => {
                window.clearTimeout(autosaveTimers[t]);
                autosaveTimers[t] = null;
            });

            overlay.hidden = true;
            modal.hidden = true;
            document.body.classList.remove('fgan-open');
            trigger.setAttribute('aria-expanded', 'false');
            setBackgroundInert(false);

            // Return focus to whatever had it before the modal opened (the
            // normal case), falling back to the trigger itself if that
            // element is somehow gone from the page by now.
            const restoreTarget = (previouslyFocusedElement && document.body.contains(previouslyFocusedElement))
                ? previouslyFocusedElement
                : trigger;
            restoreTarget.focus();
            previouslyFocusedElement = null;
        };

        const closeModal = () => {
            if (confirmOpen) {
                return;
            }

            if (dirty.shared || dirty.private) {
                confirmDialog(options.text.unsaved, (options.text.confirm || {}).discard).then((ok) => {
                    if (ok) {
                        reallyCloseModal();
                    }
                });

                return;
            }

            reallyCloseModal();
        };

        trigger.addEventListener('click', openModal);
        overlay.addEventListener('click', closeModal);

        const getTabs = () => Array.from(modal.querySelectorAll('[data-fgan-tab]'));

        const selectTab = (tab, moveFocusIntoPanel) => {
            const type = tab.dataset.fganTab;

            getTabs().forEach((el) => {
                const isSelected = el === tab;
                el.classList.toggle('active', isSelected);
                el.setAttribute('aria-selected', isSelected ? 'true' : 'false');
                // Roving tabindex: only the selected tab sits in the normal
                // Tab order; the others are reachable via ArrowLeft/Right.
                el.setAttribute('tabindex', isSelected ? '0' : '-1');
            });

            modal.querySelectorAll('.fgan-panel').forEach((el) => {
                el.classList.toggle('active', el.dataset.fganPanel === type);
            });

            if (moveFocusIntoPanel) {
                // Mouse click: jump straight into the note (matches the
                // original click behaviour - clicking a tab means "I want
                // to edit this note now").
                const area = modal.querySelector(`[data-fgan-note="${type}"]`);
                if (area) {
                    area.focus();
                }
            } else {
                // Arrow-key navigation: keep focus ON the tab itself, so
                // the standard "arrow to browse tabs" pattern keeps working
                // (jumping into the panel would strand focus there after
                // just one keypress).
                tab.focus();
            }
        };

        // Forces a panel back to its editable textarea, hiding any rendered
        // preview - used whenever textarea.value is about to change
        // programmatically (a fresh load, or the conflict "reload" action),
        // so a visible preview can never go silently stale while the field
        // underneath it changes.
        const exitPreview = (type) => {
            const textarea = modal.querySelector(`[data-fgan-note="${type}"]`);
            const preview = modal.querySelector(`[data-fgan-preview="${type}"]`);
            const btn = modal.querySelector(`[data-fgan-preview-toggle="${type}"]`);

            if (preview) {
                preview.hidden = true;
                preview.innerHTML = '';
            }
            if (textarea) {
                textarea.hidden = false;
            }
            if (btn) {
                btn.setAttribute('aria-pressed', 'false');
                btn.textContent = options.text.previewToggle;
            }

            syncToolbar(type);
        };

        // Switches a note panel between its editable textarea and a
        // read-only rendered preview of the same (unsaved-included)
        // content. Never touches textarea.value - toggling back to "Edit"
        // always shows exactly the source that was there before, dirty
        // state and all.
        const togglePreview = (type) => {
            const textarea = modal.querySelector(`[data-fgan-note="${type}"]`);
            const preview = modal.querySelector(`[data-fgan-preview="${type}"]`);
            const btn = modal.querySelector(`[data-fgan-preview-toggle="${type}"]`);

            if (!textarea || !preview || !btn) {
                return;
            }

            const showingPreview = btn.getAttribute('aria-pressed') === 'true';

            if (showingPreview) {
                exitPreview(type);
                textarea.focus();
            } else {
                // Render whatever is currently in the field right now -
                // including any not-yet-saved edits, since previewing what
                // you're about to save is the whole point.
                preview.innerHTML = renderMarkdown(textarea.value, !textarea.readOnly && !decryptBlocked[type]);
                textarea.hidden = true;
                preview.hidden = false;
                btn.setAttribute('aria-pressed', 'true');
                btn.textContent = options.text.previewToggleEdit;
                syncToolbar(type);
            }
        };

        // Runs the (Super-User-only, server-enforced) key-rotation
        // maintenance action: re-encrypts every note under the site's
        // CURRENT secret, reading each one with the old secret typed into
        // this field. The value never leaves this single request - cleared
        // from the input immediately after, whatever the outcome.
        const triggerKeyRotation = () => {
            const secretInput = modal.querySelector('[data-fgan-rotate-secret]');
            const resultEl = modal.querySelector('[data-fgan-rotate-result]');
            const btn = modal.querySelector('[data-fgan-rotate-trigger]');

            if (!secretInput || !resultEl || !btn) {
                return;
            }

            const oldSecret = secretInput.value;

            btn.disabled = true;
            resultEl.hidden = false;
            resultEl.textContent = options.text.rotateRunning;

            ajax({ task: 'rotateKey', old_secret: oldSecret })
                .then((data) => {
                    const result = Array.isArray(data) ? data[0] : data;
                    resultEl.textContent = options.text.rotateResult
                        .replace('{migrated}', result.migrated)
                        .replace('{skipped}', result.skipped)
                        .replace('{failed}', result.failed);

                    if (Number(result.versionsMigrated) > 0 && options.text.rotateVersions) {
                        resultEl.textContent += ` ${options.text.rotateVersions.replace('{versions}', result.versionsMigrated)}`;
                    }

                    // Notes that previously failed to decrypt may be readable
                    // now - pull the fresh state in. loadNotes() leaves any
                    // field the user has edited (dirty) alone.
                    if (Number(result.migrated) > 0) {
                        loadNotes();
                    }
                })
                .catch((err) => {
                    resultEl.textContent = errorMessage(err, options.text.saveError);
                })
                .finally(() => {
                    btn.disabled = false;
                    // Never leave the typed secret sitting in the DOM any
                    // longer than the single request it was needed for.
                    secretInput.value = '';
                });
        };

        modal.addEventListener('click', (e) => {
            const closeBtn = e.target.closest('[data-fgan-close]');
            if (closeBtn) {
                closeModal();
                return;
            }

            const tab = e.target.closest('[data-fgan-tab]');
            if (tab) {
                selectTab(tab, true);
                return;
            }

            const previewToggle = e.target.closest('[data-fgan-preview-toggle]');
            if (previewToggle) {
                togglePreview(previewToggle.dataset.fganPreviewToggle);
                return;
            }

            const rotateTrigger = e.target.closest('[data-fgan-rotate-trigger]');
            if (rotateTrigger) {
                triggerKeyRotation();
                return;
            }

            const saveBtn = e.target.closest('[data-fgan-save]');
            if (saveBtn) {
                saveNote(saveBtn.dataset.fganSave, saveBtn.dataset.fganCloseAfter === '1');
                return;
            }

            const ackBtn = e.target.closest('[data-fgan-decrypt-ack]');
            if (ackBtn) {
                const type = ackBtn.dataset.fganDecryptAck;
                const textarea = modal.querySelector(`[data-fgan-note="${type}"]`);

                hideDecryptError(type);

                // PHP never renders this button for a view-only user, but
                // keep the client consistent even if the DOM was edited by
                // hand: a view-only field must never be made writable here.
                if (textarea && textarea.dataset.fganViewOnly !== '1') {
                    textarea.readOnly = false;
                    syncToolbar(type);
                    textarea.focus();
                }
                return;
            }

            const resolveBtn = e.target.closest('[data-fgan-conflict-resolve]');
            if (resolveBtn) {
                const type = resolveBtn.dataset.fganConflictType;
                const banner = modal.querySelector(`[data-fgan-conflict="${type}"]`);
                const serverRevision = parseInt(banner?.dataset.fganServerRevision || '0', 10);

                if (resolveBtn.dataset.fganConflictResolve === 'reload') {
                    // Discard local edits, adopt the server's current text.
                    const preview = modal.querySelector(`[data-fgan-conflict-server="${type}"]`);

                    // Defensive: the button is disabled in this state, but
                    // never populate the field from a preview we know is
                    // invalid (server note failed to decrypt) even if this
                    // handler somehow still runs.
                    if (preview && preview.hidden) {
                        return;
                    }

                    const textarea = modal.querySelector(`[data-fgan-note="${type}"]`);

                    if (textarea) {
                        exitPreview(type);
                        textarea.value = preview ? preview.value : '';
                        refreshTools(type);
                    }

                    revision[type] = serverRevision;
                    dirty[type] = false;
                    hideConflict(type);
                } else {
                    // Keep my text, but retry the save against the server's
                    // current revision so it's accepted this time.
                    revision[type] = serverRevision;
                    hideConflict(type);
                    // The other person's version is archived, not lost.
                    forceArchive[type] = true;
                    saveNote(type, false);
                }
            }
        });

        // Ticking a task checkbox in the preview rewrites that one source
        // line ("[ ]" <-> "[x]") in the textarea and re-renders. The field
        // is hidden while previewing, so the value is assigned directly and
        // an input event keeps dirty tracking and the size counter honest.
        modal.addEventListener('change', (e) => {
            const box = e.target.closest ? e.target.closest('.fgan-task-box') : null;
            const preview = box ? box.closest('[data-fgan-preview]') : null;

            if (!preview) {
                return;
            }

            const type = preview.dataset.fganPreview;
            const textarea = modal.querySelector(`[data-fgan-note="${type}"]`);

            if (!textarea) {
                return;
            }

            const index = Number(box.dataset.fganLine);
            const lines = textarea.value.split('\n');
            const m = !textarea.readOnly && !decryptBlocked[type] && lines[index] !== undefined
                ? lines[index].match(/^([-*]\s+\[)([ xX])(\].*)$/)
                : null;

            if (m) {
                lines[index] = m[1] + (box.checked ? 'x' : ' ') + m[3];
                textarea.value = lines.join('\n');
                textarea.dispatchEvent(new Event('input', { bubbles: true }));
            }

            // Re-render in every case: it also puts a box back that could
            // not be applied (read-only field, or a line that has changed).
            preview.innerHTML = renderMarkdown(textarea.value, !textarea.readOnly && !decryptBlocked[type]);

            const again = preview.querySelector(`[data-fgan-line="${index}"]`);

            if (again) {
                again.focus();
            }
        });

        modal.addEventListener('input', (e) => {
            const area = e.target.closest('[data-fgan-note]');
            if (area) {
                dirty[area.dataset.fganNote] = true;
                refreshTools(area.dataset.fganNote);
                scheduleAutosave(area.dataset.fganNote);
            }
        });

        modal.addEventListener('click', (e) => {
            const fmtBtn = e.target.closest('[data-fgan-fmt]');

            if (fmtBtn && !fmtBtn.disabled) {
                applyFormat(fmtBtn.closest('[data-fgan-fmt-toolbar]').dataset.fganFmtToolbar, fmtBtn.dataset.fganFmt);
                return;
            }

            const exportBtn = e.target.closest('[data-fgan-export]');

            if (exportBtn && !exportBtn.disabled) {
                exportNote(exportBtn.dataset.fganExport);
            }
        });

        // Toolbar keyboard support: roving tabindex (one Tab stop for the
        // whole toolbar), Left/Right/Home/End move between the buttons.
        modal.addEventListener('keydown', (e) => {
            const toolbar = e.target.closest ? e.target.closest('[data-fgan-fmt-toolbar]') : null;

            if (!toolbar || !['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key)) {
                return;
            }

            const buttons = Array.from(toolbar.querySelectorAll('[data-fgan-fmt]:not([disabled])'));
            const index = buttons.indexOf(document.activeElement);

            if (index === -1) {
                return;
            }

            let next = index;

            if (e.key === 'ArrowLeft') {
                next = (index - 1 + buttons.length) % buttons.length;
            } else if (e.key === 'ArrowRight') {
                next = (index + 1) % buttons.length;
            } else if (e.key === 'Home') {
                next = 0;
            } else {
                next = buttons.length - 1;
            }

            e.preventDefault();
            toolbar.querySelectorAll('[data-fgan-fmt]').forEach((btn) => btn.setAttribute('tabindex', '-1'));
            buttons[next].setAttribute('tabindex', '0');
            buttons[next].focus();
        });

        // Ctrl/Cmd+B, +I, +K inside a note, when the toolbar exists.
        modal.addEventListener('keydown', (e) => {
            const area = e.target;

            if (!(e.ctrlKey || e.metaKey) || e.altKey || e.shiftKey
                || !area || !area.matches || !area.matches('.fgan-textarea[data-fgan-note]')) {
                return;
            }

            const kind = { b: 'bold', i: 'italic', k: 'link' }[(e.key || '').toLowerCase()];
            const type = area.dataset.fganNote;

            if (!kind || !modal.querySelector(`[data-fgan-fmt-toolbar="${type}"]`)) {
                return;
            }

            e.preventDefault();
            applyFormat(type, kind);
        });

        // Tab / Shift+Tab indent Markdown list items (and any multi-line
        // selection). Deliberately NOT everywhere: on any other line Tab keeps
        // moving focus, so the textarea is never a keyboard trap.
        const LIST_LINE = /^[ \t]*(?:[-*+]|\d+[.)])[ \t]+/;

        modal.addEventListener('keydown', (e) => {
            const area = e.target;

            if (e.key !== 'Tab' || e.ctrlKey || e.altKey || e.metaKey
                || !area || !area.matches || !area.matches('.fgan-textarea[data-fgan-note]') || area.readOnly) {
                return;
            }

            const value = area.value;
            const selStart = area.selectionStart;
            const selEnd = area.selectionEnd;
            const lineStart = value.lastIndexOf('\n', selStart - 1) + 1;
            const lastChar = (selEnd > selStart && value[selEnd - 1] === '\n') ? selEnd - 1 : selEnd;
            let lineEnd = value.indexOf('\n', lastChar);

            if (lineEnd === -1) {
                lineEnd = value.length;
            }

            const lines = value.slice(lineStart, lineEnd).split('\n');

            if (lines.length === 1 && !LIST_LINE.test(lines[0])) {
                return; // ordinary Tab: move focus
            }

            e.preventDefault();
            e.stopPropagation();

            let firstDelta = 0;
            let totalDelta = 0;
            const changed = lines.map((line, i) => {
                let next = line;

                if (e.shiftKey) {
                    next = line.replace(/^(?:\t| {1,2})/, '');
                } else if (line.trim() !== '') {
                    next = `  ${line}`;
                }

                if (i === 0) {
                    firstDelta = next.length - line.length;
                }

                totalDelta += next.length - line.length;

                return next;
            }).join('\n');

            replaceRange(area, lineStart, lineEnd, changed);

            const newStart = Math.max(lineStart, selStart + firstDelta);
            area.setSelectionRange(newStart, Math.max(newStart, selEnd + totalDelta));
        });

        // Optional global shortcut (plugin parameter). Matched on the
        // physical key (e.code), so Option+letter on a Mac - which types a
        // different character - still works.
        const shortcutParts = (options.shortcut || '').split('+');
        const shortcutKey = shortcutParts.length > 1 ? shortcutParts[shortcutParts.length - 1].toUpperCase() : '';

        if (shortcutKey) {
            const mods = shortcutParts.slice(0, -1).map((m) => m.toLowerCase());
            const want = {
                ctrl: mods.includes('ctrl'),
                alt: mods.includes('alt'),
                shift: mods.includes('shift'),
                meta: mods.includes('meta')
            };
            const wantCode = /^[0-9]$/.test(shortcutKey) ? `Digit${shortcutKey}` : `Key${shortcutKey}`;

            document.addEventListener('keydown', (e) => {
                if (e.repeat || e.code !== wantCode
                    || e.ctrlKey !== want.ctrl || e.altKey !== want.alt
                    || e.shiftKey !== want.shift || e.metaKey !== want.meta) {
                    return;
                }

                e.preventDefault();

                if (modal.hidden) {
                    openModal();
                } else {
                    closeModal();
                }
            });
        }

        ['shared', 'private'].forEach(refreshTools);

        // Ctrl+S / Cmd+S saves the active tab while the modal is open
        document.addEventListener('keydown', (e) => {
            if (modal.hidden) {
                return;
            }

            if (e.key === 'Escape') {
                closeModal();
            }

            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
                const activePanel = modal.querySelector('.fgan-panel.active');
                if (activePanel) {
                    const type = activePanel.dataset.fganPanel;
                    const textarea = modal.querySelector(`[data-fgan-note="${type}"]`);

                    e.preventDefault();

                    // Two states must never be saved over via the shortcut,
                    // even though the on-screen Save buttons are already
                    // disabled/absent for both: a view-only panel has no
                    // Save button to begin with, and a decrypt-blocked field
                    // is showing a deliberately blanked textarea - saving
                    // that as-is would permanently destroy the still-present
                    // (just undecryptable) original content.
                    if (textarea && (textarea.dataset.fganViewOnly === '1' || decryptBlocked[type])) {
                        return;
                    }

                    saveNote(type);
                }
            }

            const activeTab = document.activeElement && document.activeElement.matches('[data-fgan-tab]')
                ? document.activeElement
                : null;

            if (activeTab && ['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key)) {
                const tabs = getTabs();
                const currentIndex = tabs.indexOf(activeTab);

                if (currentIndex === -1) {
                    return;
                }

                let nextIndex;

                if (e.key === 'ArrowLeft') {
                    nextIndex = (currentIndex - 1 + tabs.length) % tabs.length;
                } else if (e.key === 'ArrowRight') {
                    nextIndex = (currentIndex + 1) % tabs.length;
                } else if (e.key === 'Home') {
                    nextIndex = 0;
                } else {
                    nextIndex = tabs.length - 1;
                }

                e.preventDefault();
                selectTab(tabs[nextIndex], false);
                return;
            }

            if (e.key === 'Tab') {
                // Belt-and-suspenders alongside setBackgroundInert(): inert
                // already stops the rest of the page from being reachable in
                // browsers that support it, but this keeps Tab cycling
                // correctly within the modal regardless (older browsers,
                // or simply as a second, independent guarantee).
                const focusable = getFocusableElements();

                if (focusable.length === 0) {
                    e.preventDefault();
                    return;
                }

                const first = focusable[0];
                const last = focusable[focusable.length - 1];
                const active = document.activeElement;

                if (e.shiftKey) {
                    if (active === first || !modal.contains(active)) {
                        e.preventDefault();
                        last.focus();
                    }
                } else if (active === last || !modal.contains(active)) {
                    e.preventDefault();
                    first.focus();
                }
            }
        });

        // Closing the modal (its own close button/overlay/Escape) already
        // confirms via closeModal()'s confirmation dialog when something is
        // dirty. This covers every OTHER way to lose that unsaved text:
        // navigating to a different admin page, refreshing, or closing the
        // tab/browser. Only registers the prompt when there is actually
        // something unsaved - never nags on a clean page.
        window.addEventListener('beforeunload', (e) => {
            if (!dirty.shared && !dirty.private) {
                return;
            }

            // Modern browsers ignore any custom text and show their own
            // generic message, but both preventDefault() and setting
            // returnValue are needed for the prompt to appear consistently
            // across browsers.
            e.preventDefault();
            e.returnValue = '';
        });

        // Setting "Open notes after login": the server asks for it once, on
        // the first page after a back-end login.
        if (options.openOnLoad) {
            openModal();
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
