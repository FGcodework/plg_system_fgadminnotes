'use strict';

/*
 * The Markdown preview renderer, tested through the real UI: type into the
 * textarea, click "Preview", read the rendered HTML back.
 *
 * Two things matter here: that block recognition is line based (a quote, list
 * or heading directly under a line of text still renders), and that note
 * content can never turn into live markup (XSS).
 */

const test = require('node:test');
const { open, tick, checker } = require('./harness');

const { ok, done } = checker();

test('markdown preview renderer', async () => {
    const w = await open();
    const d = w.document;
    const area = d.querySelector('[data-fgan-note="private"]');
    const toggle = d.querySelector('[data-fgan-preview-toggle="private"]');
    const preview = d.querySelector('[data-fgan-preview="private"]');

    const render = (source) => {
        area.value = source;
        toggle.click();
        const out = preview.innerHTML;
        toggle.click();

        return out;
    };
    const eq = (name, input, expected) => {
        const got = render(input);

        ok(name, got === expected, `in ${JSON.stringify(input)}\n      got ${JSON.stringify(got)}\n      want ${JSON.stringify(expected)}`);
    };
    const has = (name, input, predicate) => {
        const got = render(input);

        ok(name, predicate(got), `in ${JSON.stringify(input)} -> ${JSON.stringify(got)}`);
    };

    // --- block structure (line based, 1.10.4) ---
    eq('quote under a line of text, text after it (reported case)', 'pokus1\n> alo\npokus2', '<p>pokus1</p>\n<blockquote>alo</blockquote>\n<p>pokus2</p>');
    eq('quote alone, several lines', '> a\n> b', '<blockquote>a<br>b</blockquote>');
    eq('quote without a space after >', '>a', '<blockquote>a</blockquote>');
    eq('empty quote line stays inside the quote', '> a\n>\n> b', '<blockquote>a<br><br>b</blockquote>');
    eq('blank line separates two quotes', '> a\n\n> b', '<blockquote>a</blockquote>\n<blockquote>b</blockquote>');
    eq('list directly under text', 'Nákup:\n- a\n- b', '<p>Nákup:</p>\n<ul><li>a</li><li>b</li></ul>');
    eq('bullet list followed by numbered list', '- a\n1. b', '<ul><li>a</li></ul>\n<ol><li>b</li></ol>');
    eq('heading between text lines', 'x\n# H\ny', '<p>x</p>\n<h4>H</h4>\n<p>y</p>');
    eq('several blank lines', 'a\n\n\n\nb', '<p>a</p>\n<p>b</p>');
    eq('whitespace-only line separates paragraphs', 'a\n   \nb', '<p>a</p>\n<p>b</p>');
    eq('single newline inside a paragraph is a <br>', 'a\nb', '<p>a<br>b</p>');
    eq('CRLF input', 'a\r\n> q\r\nb', '<p>a</p>\n<blockquote>q</blockquote>\n<p>b</p>');
    eq('*italic* line before a "* item"', '*kurz* text\n* item', '<p><em>kurz</em> text</p>\n<ul><li>item</li></ul>');
    eq('"#" without a space is text', '#nie', '<p>#nie</p>');
    eq('four hashes is not a heading', '#### x', '<p>#### x</p>');
    eq('empty note', '', '');
    eq('inline markup inside a quote', '> **b** `c_d`', '<blockquote><strong>b</strong> <code>c_d</code></blockquote>');
    eq('heading + list', '# H\n\n- a_b\n- *c*', '<h4>H</h4>\n<ul><li>a_b</li><li><em>c</em></li></ul>');

    // --- horizontal rule ---
    eq('--- between paragraphs', 'a\n\n---\n\nb', '<p>a</p>\n<hr>\n<p>b</p>');
    eq('--- directly under text (no blank line)', 'a\n---\nb', '<p>a</p>\n<hr>\n<p>b</p>');
    eq('*** is a rule', '***', '<hr>');
    eq('___ is a rule', '___', '<hr>');
    eq('long rule with trailing spaces', '-------  ', '<hr>');
    eq('two dashes are text', '--', '<p>--</p>');
    eq('"--- text" is text', '--- text', '<p>--- text</p>');
    eq('"***bold***" is not a rule', '***bold***', '<p><em><strong>bold</strong></em></p>');
    eq('a rule inside a quote stays quote text', '> ---', '<blockquote>---</blockquote>');
    eq('bullet "- ---" is a list item, not a rule', '- ---', '<ul><li>---</li></ul>');

    // --- strikethrough ---
    eq('~~x~~', '~~weg~~', '<p><del>weg</del></p>');
    eq('two strikes on a line', '~~a~~ a ~~b c~~', '<p><del>a</del> a <del>b c</del></p>');
    eq('inside bold', '**~~x~~**', '<p><strong><del>x</del></strong></p>');
    eq('around bold', '~~**x** y~~', '<p><del><strong>x</strong> y</del></p>');
    eq('single tildes are text', 'a ~ b ~ c', '<p>a ~ b ~ c</p>');
    eq('spaces just inside the markers: stays literal', 'a ~~ b ~~ c', '<p>a ~~ b ~~ c</p>');
    eq('code keeps ~~ literal', '`~~x~~`', '<p><code>~~x~~</code></p>');
    eq('in a list item', '- ~~done~~', '<ul><li><del>done</del></li></ul>');
    eq('in a link label', '[~~old~~](https://a.sk)', '<p><a href="https://a.sk" target="_blank" rel="noopener noreferrer"><del>old</del></a></p>');
    eq('HTML inside is escaped', '~~<b>x</b>~~', '<p><del>&lt;b&gt;x&lt;/b&gt;</del></p>');

    // --- inline ---
    has('italic _x_', 'toto je _kurziva_ ok', (o) => o.includes('<em>kurziva</em>'));
    has('bold __x__', '__tučné__ text', (o) => o.includes('<strong>tučné</strong>'));
    has('bold and italic stars', '**tučné** a *kurz*', (o) => o.includes('<strong>tučné</strong>') && o.includes('<em>kurz</em>'));
    has('snake_case stays literal', 'pole user_id a second_name', (o) => !o.includes('<em>'));
    has('underscores inside code stay literal', '`user_id` a `plg_system_fgadminnotes`', (o) => o.includes('<code>user_id</code>') && o.includes('<code>plg_system_fgadminnotes</code>') && !o.includes('<em>'));
    has('markup inside code is not interpreted', '`**nie bold**`', (o) => o.includes('<code>**nie bold**</code>'));
    has('URL with underscores is not emphasised', '[Dokument](https://example.com/subor_verzia_2.pdf)', (o) => o.includes('href="https://example.com/subor_verzia_2.pdf"') && !o.includes('<em>'));
    has('bold inside a link label', '[**dôležité** link](https://a.sk/x_y)', (o) => o.includes('<a href="https://a.sk/x_y"') && o.includes('<strong>dôležité</strong> link</a>'));
    has('code inside a link label', '[`kod_x`](https://a.sk)', (o) => o.includes('<code>kod_x</code></a>'));
    has('URL with balanced parentheses', '[Joomla](https://sk.wikipedia.org/wiki/Joomla_(CMS))', (o) => o.includes('href="https://sk.wikipedia.org/wiki/Joomla_(CMS)"') && o.endsWith('Joomla</a></p>'));
    has('link inside parentheses', '(pozri [x](https://a.sk/p))', (o) => o.includes('href="https://a.sk/p"') && o.includes('x</a>)'));
    has('two links on one line', '[a](https://a.sk/1_(x)) a [b](https://b.sk/2)', (o) => (o.match(/<a /g) || []).length === 2 && o.includes('href="https://b.sk/2"'));
    has('parentheses and underscores together', '[x](https://a.sk/a_b_(c_d))', (o) => o.includes('href="https://a.sk/a_b_(c_d)"') && !o.includes('<em>'));
    has('plain parentheses are text', 'funkcia(a) a (b)', (o) => !o.includes('<a ') && o.includes('funkcia(a) a (b)'));
    has('mailto link', '[m](mailto:a@b.sk)', (o) => o.includes('href="mailto:a@b.sk"'));

    // --- security: note content never becomes live markup ---
    has('<script> is shown as text', '<script>alert(1)</script>', (o) => !o.includes('<script') && o.includes('&lt;script'));
    has('<img onerror> is shown as text', '<img src=x onerror=alert(1)>', (o) => !o.includes('<img'));
    has('HTML inside a quote is escaped', '> <b>x</b>', (o) => o === '<blockquote>&lt;b&gt;x&lt;/b&gt;</blockquote>');
    has('javascript: URL is not linked', '[x](javascript:alert(1))', (o) => !o.includes('<a '));
    has('data: URL is not linked', '[x](data:text/html;base64,AAA)', (o) => !o.includes('<a '));
    has('quote in a URL cannot break out of href', '[x](https://a.sk/"onmouseover="alert(1))', (o) => /^<p><a href="[^"]*" target="_blank" rel="noopener noreferrer">x<\/a>\)?<\/p>$/.test(o));
    has('nested parentheses cannot inject attributes', '[x](https://a.sk/a_(b_(c)))', (o) => !/<a [^>]*on\w+=/.test(o) && (o.match(/<a /g) || []).length <= 1);
    has('forged placeholder characters are stripped', '0 `a`', (o) => !o.includes('undefined') && o.includes('<code>a</code>') && !/[]/.test(o));
    has('placeholder characters inside a URL', '[x](https://a.sk/0`c`)', (o) => !o.includes('undefined') && !/[]/.test(o));

    w.close();
    await tick(1);
    done();
});
