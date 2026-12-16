<p align="center">
  <img src="assets/logo.webp" alt="plg_system_fgadminnotes logo" width="128" height="128">
</p>

<h1 align="center">FG Admin Notes</h1>

<p align="center">
  <a href="https://github.com/FGcodework/plg_system_fgadminnotes/releases"><img alt="Release" src="https://img.shields.io/github/v/release/FGcodework/plg_system_fgadminnotes?color=ff6b4a"></a>
  <a href="https://www.joomla.org"><img alt="Joomla" src="https://img.shields.io/badge/Joomla-6.x-1a3867?logo=joomla&logoColor=white"></a>
  <a href="https://www.php.net"><img alt="PHP" src="https://img.shields.io/badge/PHP-8.3%2B-purple?logo=php&logoColor=white"></a>
  <a href="LICENSE"><img alt="License" src="https://img.shields.io/badge/license-GPL--2.0+-green.svg"></a>
  <a href="/../../releases"><img src="https://img.shields.io/github/downloads/FGcodework/plg_system_fgadminnotes/total?cacheSeconds=3600&color=brown" alt="Downloads"></a>
  <a href="https://ko-fi.com/FGcodework"><img alt="Ko-fi" src="https://img.shields.io/badge/Ko--fi-support-ff5e5b?logo=ko-fi&logoColor=white"></a>
</p>

<p align="center"><em>Shared and private admin notes for the Joomla 6 back-end.</em></p>

A native Joomla 6 system plugin that adds **shared and private notes** to the
administrator back-end - a button in the Atum header opens a small modal where
you can read and edit them without leaving the page. Part of the FG series of
Joomla extensions. Inspired by Quick Admin Notes by Kubik-Rubik.

Changes between versions are listed in [CHANGELOG.md](CHANGELOG.md).

## Features

- **Shared note** (one for all permitted back-end users) and **private note**
  (one per user), each in its own tab.
- Saving over AJAX (`com_ajax`, CSRF token) - the page is never left;
  `Ctrl+S` saves the active tab; "Save" keeps the modal open, "Save & Close"
  closes it.
- **Optional encryption**: AES-256-CBC + HMAC-SHA256 (encrypt-then-MAC) with
  keys derived from the `secret` in `configuration.php`; private notes use a
  per-user key.
- **Conflict-safe**: optimistic locking via a `revision` column. If someone
  else saved first you get a banner with the current server version and the
  choice to load it or overwrite it - nothing is lost silently.
- Unsaved-text protection: reloads never overwrite a field you are typing in,
  the modal asks before closing with unsaved changes, and the browser warns
  when you leave the page.
- "Last edited by {name}, {date}" under every note.
- **Version history**: the state a save replaces is kept as a version (default
  20 per note, max. 50, 0 = off). Expand "Previous versions" under a note to
  see who/when/size and a preview, restore one into the editor (it is only
  saved when you save) or delete versions. Versions are encrypted exactly like
  the note and belong to the same owner.
- Optional **autosave** a few seconds after you stop typing (off by default).
- Optional **Markdown preview** (bold, italic, strikethrough, code, links,
  lists, task lists, headings, quotes, rules) - the stored note is always your plain source text - with a
  **formatting toolbar** for exactly that syntax (see below).
- **"Shared note changed" dot** on the button when someone else saved the
  shared note since you last opened it. What you have seen is remembered per
  user in the database (`#__user_profiles`), so it follows you across
  browsers and devices.
- The button is **underlined in green while a visible note contains text**.
  Dot and underline come from one small lookup per page; no note is read or
  decrypted for them.
- Optionally **open the notes after login** - always, or only when someone
  else changed the shared note since you last saw it.
- **Download as `.md`** (done in the browser, no server call) and a **size
  counter** against the 1 MB limit, in UTF-8 bytes.
- **Tab / Shift+Tab** indent Markdown list items and multi-line selections;
  on any other line Tab keeps moving focus (no keyboard trap).
- Optional **keyboard shortcut** to open/close the notes (off by default).
- Separate permission for **editing** the shared note (read-only for everyone
  else).
- Accessible: labelled fields, ARIA tabs with arrow-key navigation, focus
  trap, `inert` background, live status messages.
- Settings: allowed user groups, excluded components, button style (icon +
  text / icon / text), icon CSS class (IcoMoon or Font Awesome), button label,
  Markdown preview, save rate limit.
- The button is placed in the Atum header (`.header-items`); if there is no
  header it falls back to a fixed button at the bottom right.
- English and Slovak language files.

## Requirements

- Joomla 6, PHP 8.3 or newer.
- **MySQL or MariaDB.** Other database drivers are not supported: the plugin
  deliberately stays hidden on them instead of failing on a missing table.
  (To add PostgreSQL you would need `sql/install.postgresql.sql`, the matching
  uninstall file, `<file driver="postgresql">` entries in the manifest and a
  review of every query for MySQL-specific syntax.)

## Installation

1. Download `plg_system_fgadminnotes_vX.Y.Z.zip` from the
   [releases](https://github.com/FGcodework/plg_system_fgadminnotes/releases).
2. Install it in **System -> Install -> Extensions**.
3. Enable **System - FG Admin Notes** in **System -> Plugins**.

Updates are delivered through Joomla's update system (the manifest registers
`updates.xml` from this repository as an update server).

## Configuration

| Setting | Default | Meaning |
|---|---|---|
| Show shared note / Show private note | on / on | Enable each note type; if both are off the plugin does nothing. |
| Encrypt notes | on | Encrypt notes in the database. Existing rows keep an `encrypted` flag, so switching the option is safe; the new state applies on the next save. |
| User groups | none (everyone permitted) | Who gets the button and can read notes. |
| Groups allowed to edit the shared note | inherit | Empty = same as "User groups"; otherwise a stricter subset. Enforced on the server. |
| Excluded components | - | Comma-separated `option` values where the button is not shown. |
| Markdown preview | on | Show the Preview/Edit toggle. |
| Mark the button when notes exist | on | Green underline on the button while a visible note contains text. |
| Open notes after login | never | `Never`, `Always`, or `Only when the shared note changed` (someone else saved it since you last opened or saved it). Applies to the first back-end page after a login. |
| Keyboard shortcut | empty (off) | e.g. `Alt+Shift+N`: at least one of Ctrl/Alt/Shift/Meta plus one letter or digit. Matched on the physical key, so Option works on a Mac. |
| Button style, icon class, label | full, `icon-pencil-alt`, "Admin Notes" | Appearance of the header button. |
| Versions to keep per note | 20 | Version history size (0-50, 0 = history off). Also capped at about 8 MB per note. |
| Autosave | off | Save about 3 seconds after the last keystroke. Skipped while a conflict is shown or the field is read-only; never retries in a loop. |
| Max. saves per window / Window (seconds) | 20 / 60 | Per-user save rate limit; max 0 disables it. |

## Version history and autosave

Every save that replaces an existing note archives the replaced text
(`#__fgadminnotes_revisions`). To keep the list useful, several saves by the
same person within 5 minutes count as one editing burst and only the first
one is archived; a save by someone else, the first save after a restore and
"overwrite anyway" after a conflict are always archived. Identical text and
empty notes are not archived. A problem with the history never blocks saving.

The shared note's history is visible only to users who may edit the shared
note; a private note's history only to its owner. Versions that can no longer
be decrypted are listed as unreadable and can be deleted.

Autosave sends the same request as "Save" (same conflict handling, rate limit
and history rules). If it fails, nothing is retried until you type again.

## Markdown preview and toolbar

Supported syntax: `**bold**` / `__bold__`, `*italic*` / `_italic_`,
`~~strikethrough~~`, `` `code` ``, `[text](url)` (http, https and mailto only), `- ` / `* ` bullet
lists, `- [ ]` / `- [x]` task lists, `1. ` numbered lists, `#` / `##` / `###`
headings (rendered as h4-h6), `> ` quotes, `---` horizontal rules (also `***` / `___` on a line of their
own), and paragraphs. Blocks are
recognised line by line, so a quote, list or heading directly under a line of
text works without a blank line around it. The source is
HTML-escaped first and only a small fixed set of tags is produced, so note
content can never become executable HTML.

In the preview, task items are real checkboxes: ticking one rewrites that line
of the note (`[ ]` ↔ `[x]`) and marks the note as changed, so it still has to
be saved. They are disabled when the note is read-only.

The toolbar above an editable note has buttons for bold, italic, code, link,
heading, bulleted list, numbered list, task list and quote (`Ctrl/Cmd+B`, `+I`,
`+K` for bold, italic and link). It works on the selection, and a second click undoes
the formatting: inline buttons wrap or unwrap the selection (with a
placeholder when nothing is selected), the heading button cycles `#` → `##` →
`###` → none, and the list/quote buttons add or remove the prefix on every
selected line. Edits go through the browser's own undo stack (`Ctrl+Z`). The
toolbar is a single Tab stop (arrow keys move between the buttons), is disabled
while previewing or when the field is read-only, and is shown only when the
Markdown preview option is on.

## Security notes

- **Encryption**: separate AES and HMAC subkeys are derived from a master key
  (`HMAC(context, secret)`, context `fgadminnotes-shared` or
  `fgadminnotes-user-N`). Payloads are versioned (`fgan:v1:...`); the older
  `qan:v1:` and the unprefixed pre-1.2.8 formats are still readable and are
  rewritten in the current format on the next save.
- **Changing the `secret`** in `configuration.php` makes encrypted notes
  unreadable (unless you use a dedicated key, see "Dedicated encryption key"). The plugin shows an explicit error and keeps the field locked
  rather than displaying garbage or silently overwriting the data. Use the key
  rotation helper (below) to migrate.
- **Endpoint hardening**: POST only, CSRF token only in the request body,
  `Cache-Control: no-store`, strict `task` / `type` validation, permission
  checks on the server (the UI is never the security boundary), unexpected
  errors are logged (category `plg_system_fgadminnotes`) and replaced by a
  generic message for the browser.
- **Rate limiting**: saves are throttled per user with Joomla's cache (it
  fails open - a cache problem never blocks a legitimate save). Back-end key
  rotation has its own fixed limit of 5 attempts per user per 5 minutes.
- **Content-Security-Policy friendly**: no inline script, inline event
  handler, `eval()` or dynamically created `<script>`; JS and CSS are loaded
  only through the Joomla web asset manager. A `script-src 'self'` policy is
  enough for the plugin itself (the rest of your administrator must also be
  free of inline scripts).
- **Orphaned notes**: private notes of deleted users are removed
  automatically (on user deletion, plus an occasional sweep for rows removed
  outside Joomla).

## Dedicated encryption key (optional)

By default notes are encrypted under the Joomla `secret`. To keep the two
independent (so rotating the Joomla secret after an incident does not lock
your notes), define a dedicated key. Lookup order:

1. the `FGADMINNOTES_SECRET` constant, e.g. `define('FGADMINNOTES_SECRET', '...');`
2. the `FGADMINNOTES_KEY` environment variable
3. the Joomla `secret` (default)

**The web back-end and the CLI must see the same key.** The back-end loads
`administrator/defines.php`, Joomla's CLI (`cli/joomla.php`) loads `defines.php`
from the Joomla root, and an environment variable set for PHP-FPM / Apache is not
automatically present in your shell. If they differ, a CLI rotation would
re-encrypt under the wrong key. The CLI prints the key source it uses.

Switching to or from a dedicated key is a key change like any other: run the
rotation below with the previously used secret as the "old" one.

## Key rotation (after changing the site secret or the dedicated key)

If you change `secret` in `configuration.php`, re-encrypt the notes with the
**old** secret as input. Rows (and saved versions) that cannot be decrypted with it
are left untouched and reported as skipped. The whole run is one database transaction:
on any failure nothing is changed.

**In the back-end** (Super Users only): open the notes modal, expand
"Maintenance", enter the old secret and run the rotation. The old secret is
sent only in the POST body and cleared from the field afterwards.

**On the command line:**

```
php cli/joomla.php fgadminnotes:rotate-key
```

The command is registered by the plugin itself (it must be enabled), so Joomla
does the bootstrapping. You are asked for the old secret with hidden input.
It can also be piped on stdin (`echo "..." | php cli/joomla.php
fgadminnotes:rotate-key`) or given as `--old-secret="..."`, which can end up in
your shell history. Exit codes: `0` success, `1` error (rolled back), `2`
nothing could be decrypted with the given secret (usually the wrong old
secret).

> The command is tested against the real `symfony/console` and
> `joomla-framework/console` (hidden prompt, Ctrl+C restoring the terminal,
> piped stdin, exit codes, rollback) but has not been run inside a live Joomla
> installation. Try it first on a copy of the database.

## Technical overview

- `services/provider.php` - dependency-injection provider.
- `src/Extension/Fgadminnotes.php` - the plugin (`SubscriberInterface`,
  typed events, `DatabaseAwareTrait`): AJAX endpoint, permissions, locking,
  rate limit, markup.
- `src/Extension/NoteCipher.php` - encryption, with no Joomla dependency.
- `src/Extension/NoteDecryptionException.php`.
- `media/js`, `media/css` - modal logic and styles (prefix `fgan-`).
- `src/Console/RotateKeyCommand.php` - the `fgadminnotes:rotate-key` console
  command, registered by the plugin on the CLI application's `BEFORE_EXECUTE`.
- `sql/` - install, uninstall and per-version update files. Every release has a
  matching file in `sql/updates/mysql/` (comment-only when there is no schema
  change) so `#__schemas` stays in step with the manifest version.
- Table `#__fgadminnotes`: `user_id` `0` is the shared note, otherwise the
  owner's Joomla user id (unique), plus `note`, `encrypted`, `revision`,
  `modified`, `modified_by`.
- Table `#__fgadminnotes_revisions`: archived versions (`user_id` as above,
  the stored `note` copied as it was, `encrypted`, `modified`, `modified_by`,
  `archived`).
- AJAX endpoint:
  `index.php?option=com_ajax&group=system&plugin=fgadminnotes&format=json`
  (`task=load`, `task=save`, `task=history`, `task=historyText`,
  `task=historyDelete`, `task=rotateKey`).
- PHP namespace `FG\Plugin\System\Fgadminnotes`. To use another vendor, change
  it in the manifest (`<namespace>`), `services/provider.php` and
  `src/Extension/*.php`.

## Development

Unit tests for the encryption (all three payload formats, tampering,
malformed input) need only PHPUnit 9+, not Joomla:

```
phpunit
```

The browser-side code (Markdown renderer, toolbar, task lists, counter,
export, change dot, shortcuts) has tests that run the real script against the
real modal markup in jsdom - see `tests/js/README.md`:

```
npm install
npm test
```

`tests/fixtures/golden-payloads.json` holds payloads captured from earlier
releases; if a refactoring ever stops them decrypting, existing notes on real
sites would become unreadable.

The install ZIP contains only what the manifest lists plus `CHANGELOG.md`;
`tests/`, `phpunit.xml.dist`, `package.json`, this README and the git files are development
files (see `.gitattributes`).

## License

GNU General Public License version 2 or later.

Copyright (C) 2026 Fero.
