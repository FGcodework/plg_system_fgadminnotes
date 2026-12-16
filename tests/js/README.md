# Client-side tests

Tests for `media/js/fgadminnotes.js`, run with Node's built-in test runner
against [jsdom](https://github.com/jsdom/jsdom). They evaluate the real script
against the real modal markup, so they exercise what a user actually gets.

```
npm install
npm test
```

| File | Covers |
| --- | --- |
| `renderer.test.js` | Markdown preview: block recognition, inline rules, XSS safety |
| `toolbar.test.js` | Formatting toolbar, Ctrl+B/I/K, roving tabindex, disabled states |
| `tasks.test.js` | Task lists: toolbar button, rendering, ticking in the preview |
| `features.test.js` | Size counter, `.md` export, change dot, Tab indent, global shortcut |

`fixtures/modal.html` is the modal markup produced by `Fgadminnotes::getMarkup()`
with the default settings. Regenerate it whenever the markup in
`src/Extension/Fgadminnotes.php` changes (instantiate the plugin with a stubbed
Joomla application and echo `getMarkup()`); the language keys stay unresolved
there, which is fine for the tests.

Not covered: anything that needs a real browser (the native undo stack,
layout) and anything that needs a running Joomla.
