# Changelog

All notable changes to **FG Admin Notes** (`plg_system_fgadminnotes`). The
format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).
Versions before 1.3.0 were developed as "Quick Admin Notes"; dates are listed
from 1.6.1 on.

## [1.14.5] - 2026-12-17

### Changed
- The confirmation dialog now looks like the one in FG Sites Manager: round
  question-mark icon, "Please confirm" heading, centred text, two equal
  buttons (outlined Cancel, filled confirm button) and a blurred backdrop.

## [1.14.4] - 2026-12-17

### Changed
- The browser's native `confirm()` popup is replaced by an in-page dialog
  layered over the notes: deleting a version / all versions, restoring over
  unsaved text and closing with unsaved changes. The confirming button names
  the action, "Cancel" is focused by default, Escape or a click on the
  backdrop cancels, Tab stays inside the dialog and the notes underneath are
  inert while it is open.

## [1.14.3] - 2026-12-16

### Changed
- Version history list is a striped ("zebra") table: alternating row
  backgrounds in a bordered box instead of separator lines.

## [1.14.2] - 2026-12-16

### Changed
- Version history list is more compact: Restore/Delete sit beside each
  version instead of under it, the preview is limited to two lines and the
  spacing is tighter.

## [1.14.1] - 2026-12-16

### Changed
- The "notes exist" marker is now a small green badge on the icon circle of
  the button (after the text for styles without an icon) instead of an
  underline under the label.
- Language strings of the setting updated accordingly.

## [1.14.0] - 2026-12-16

### Added
- The button is underlined in green while a visible note contains text
  (setting "Mark the button when notes exist", on by default). It comes from
  the same single lookup as the change dot; nothing is read or decrypted.
- Setting "Open notes after login": never (default), always, or only when
  someone else changed the shared note since you last saw it.

### Changed
- The "shared note changed" dot no longer relies on the browser's
  localStorage: the revision each user has seen is stored server-side in
  `#__user_profiles` (key `fgadminnotes.sharedSeen`), recorded when the notes
  are loaded or the shared note is saved, and removed with the user and on
  uninstall. It now follows the user across browsers and devices. Everyone
  sees the dot once after the update if the shared note was last changed by
  someone else.
- An empty note is stored as an empty string instead of the ciphertext of
  nothing (needed to tell "has text" from "empty" without decrypting).
  A note emptied before 1.14.0 counts as having text for the button
  underline until it is saved again.

## [1.13.0] - 2026-12-16

### Added
- **Version history.** A save that replaces a note archives the old text
  (new table `#__fgadminnotes_revisions`, created by the update). "Previous
  versions" under each note lists who/when/size with a preview; restore puts
  a version into the editor (still needs saving), versions can be deleted one
  by one or all at once. New setting "Versions to keep per note" (default 20,
  0-50, 0 = off). Saves by the same person within 5 minutes are one editing
  burst; other authors, the first save after a restore and "overwrite anyway"
  are always archived. Versions are stored with the same ciphertext as the
  note, are covered by key rotation (web and CLI, with their own counters)
  and are removed with the user / on uninstall.
- **Autosave** (setting, off by default): saves about 3 seconds after the last
  keystroke, quietly, with the usual conflict handling.

### Fixed
- Text typed while a save was in flight was treated as saved (the unsaved
  marker was cleared when the response arrived). It now stays unsaved.
- "Save & Close" pressed while another save is running now closes once that
  save succeeds instead of doing nothing.

## [1.12.0] - 2026-12-16

### Added
- Markdown preview: `~~strikethrough~~` and horizontal rules (a line of only
  `---`, `***` or `___`). Tables stay unsupported on purpose, to keep the
  renderer small and safe.

## [1.11.0] - 2026-12-16

### Added
- Task lists: `- [ ] text` / `- [x] text` render as checkboxes in the preview.
  Ticking one rewrites that line of the note and marks it as changed (it still
  has to be saved); the boxes are disabled for a read-only note. New toolbar
  button for them; the bulleted-list button converts a task into a plain
  bullet instead of just stripping it.
- Automated browser-side tests (`tests/js`, jsdom, `npm test`) for the
  Markdown renderer, toolbar, task lists, counter, export, change dot and
  shortcuts. Development only - not part of the install ZIP.

## [1.10.4] - 2026-12-16

### Fixed
- Markdown preview: a quote, list or heading written directly under a line of
  text (no blank line in between) was shown as plain text with a literal `>`,
  `-` or `#`. Blocks are now recognised line by line, so the toolbar buttons
  render correctly wherever they are used. Lines after a quote are no longer
  swallowed into it.

## [1.10.3] - 2026-12-16

### Fixed
- Stale CSS/JS after an update: the assets now carry a version derived from
  the files' modification time, so browsers fetch the new files whenever they
  change (Joomla's default only refreshes after a normal extension install).

## [1.10.2] - 2026-12-16

### Changed
- Editor layout: Preview and "Download .md" (now with an icon) moved from the
  footer to the right end of the row above the note, next to the formatting
  toolbar. The footer keeps only the size counter, the status and the save
  buttons, so Download no longer looks like a way of saving.

## [1.10.1] - 2026-12-16

### Fixed
- Header button layout broken since 1.9.0: the change dot made the button a
  positioned element, which moved Atum's absolutely positioned icon and text.
  The dot is now a plain inline element and the button keeps
  `position: static` in the header.

## [1.10.0] - 2026-12-16

### Added
- Markdown formatting toolbar (bold, italic, code, link, heading, bulleted
  list, numbered list, quote) above editable notes, shown when the Markdown
  option is on. Toggles formatting on the selection, `Ctrl/Cmd+B/I/K`, one Tab
  stop with arrow-key navigation, undo-friendly, disabled in preview and for
  read-only or undecryptable fields.

### Changed
- Tab indentation and the toolbar share one text-replace helper.

## [1.9.0] - 2026-12-16

### Added
- Dot on the button when another user saved the shared note since you last
  opened it (parameter, on by default). Uses the note's revision and last
  editor only; nothing is decrypted and a failing lookup never breaks a page.
- "Download .md" button per note (client-side Blob, no server call) and a size
  counter in UTF-8 bytes against the 1 MB limit; the limit is now a single
  constant shared by server and client.
- Tab / Shift+Tab indent Markdown list items and multi-line selections only,
  so Tab still moves focus everywhere else.
- Optional keyboard shortcut (parameter, off by default), matched on the
  physical key so it also works with Option on a Mac.

## [1.8.0] - 2026-12-16

### Changed
- CLI key rotation is now a native Joomla console command:
  `php cli/joomla.php fgadminnotes:rotate-key`. The plugin registers it on the
  CLI application, so Joomla does the bootstrapping and the hand-written
  bootstrap script is gone. The terminal-restoring hidden prompt, piped stdin,
  `--old-secret` and the 0/1/2 exit codes are kept.

### Removed
- `cli/rotate-key.php` (use the command above).

## [1.7.3] - 2026-12-16

### Added
- The encryption secret can be decoupled from Joomla's `secret`: the
  `FGADMINNOTES_SECRET` constant or the `FGADMINNOTES_KEY` environment
  variable is used when set, with a fallback to the site secret. Changing the
  Joomla secret no longer makes notes unreadable.
- The CLI rotation script prints which key source it re-encrypts under.

### Security
- Key rotation from the back-end is rate-limited (5 attempts per user per
  5 minutes, always on), so a hijacked Super User session cannot brute-force
  the old secret.

## [1.7.2] - 2026-12-16

### Added
- `CHANGELOG.md` and `LICENSE` are shipped in the install package; README rewritten in English.

### Changed
- License aligned with the other FG extensions: GPL-2.0-or-later (was GPL-3.0-or-later).

### Fixed
- Payload length is validated before key derivation (at least 64 bytes,
  ciphertext a multiple of 16).
- CLI key rotation: Ctrl+C at the secret prompt no longer leaves the terminal
  with echo off.
- Markdown links accept one level of parentheses in the URL
  (e.g. `.../Joomla_(CMS)`).
- "Acknowledge decryption error" can no longer unlock a view-only field.

## [1.7.1] - 2026-12-15

### Added
- Update server entry in the manifest.

### Changed
- Settings form hides options that have no effect (`showon`); explicit
  `filter="string"` on text fields.

## [1.7.0] - 2026-12-15

### Changed
- Encryption moved to a Joomla-independent `NoteCipher` class (formats unchanged).

### Added
- PHPUnit tests for all payload formats.

## [1.6.2] - 2026-12-15

### Changed
- Key rotation "old secret" field opts out of password managers.

## [1.6.1] - 2026-12-15

### Fixed
- Insert-race retry now also works with the PDO MySQL driver.
- Key rotation is atomic (single transaction with row locks; rolled back on failure).
- Markdown no longer mangles `` `snake_case` `` code and URLs containing underscores.
- Notes reload after a successful key rotation.
- CLI exits with code 2 when nothing could be decrypted; `stty` only used on a real TTY.

## [1.6.0] - Development (1.3.1 - 1.6.0)

Versions 1.3.1 to 1.6.0 are merged here.

### Added
- Key rotation helper for changing the site `secret`: Super User panel in the
  modal and `cli/rotate-key.php`.
- Optional Markdown preview (bold, italic, code, links, lists, headings,
  quotes), safely escaped.
- Per-user save rate limit (`rate_limit_max_saves`, `rate_limit_window_seconds`);
  fails open.
- "Last edited by {name}, {date}" under each note.
- Private notes are removed when their user is deleted, plus a periodic
  cleanup of notes whose user no longer exists.

### Changed
- Internal prefix `qan-` renamed to `fgan-`; encrypted payload prefix is now
  `fgan:v1:` (`qan:v1:` still readable); default button label "Admin Notes".
- MySQL/MariaDB-only support is enforced and schema versioning restored.
- Documented Content-Security-Policy friendliness (no inline scripts needed).

### Fixed
- Modal markup is injected once (before the last `</body>`), not at every
  occurrence.
- No assets or page scanning when both note types are disabled.
- Outdated default label in language strings; placeholder `authorEmail`.

## [1.3.0] - Rebrand to the FG series

### Changed
- Renamed to "System - FG Admin Notes" (element `fgadminnotes`, namespace
  `FG\Plugin\System\Fgadminnotes`, table `#__fgadminnotes`). Install as a new
  extension; data from the old plugin is not migrated.

## [1.2.13] - Initial development (1.0.0 - 1.2.13)

Developed as "Quick Admin Notes"; individual versions are merged here.

### Added
- Shared and private notes in a modal opened from a native Atum header button
  (`button_icon` setting), AJAX saving with "Save" / "Save & Close".
- Optional AES-256-CBC + HMAC-SHA256 encryption with separate subkeys and a
  versioned payload format; user-group and component restrictions; separate
  group setting for editing the shared note (`shared_edit_usergroups`).
- Optimistic locking: concurrent edits show a conflict banner instead of
  silently overwriting each other.
- Accessibility: labelled fields, ARIA tabs with arrow keys, focus trap and
  restore, inert page background, screen-reader status messages.
- Warning when leaving the page with unsaved text; notes reload on every open.

### Security
- POST only, CSRF token only in the request body, `no-store` responses,
  strict `type` / `task` validation, safe error messages with details logged.

### Fixed
- Loading, double-click saves and Ctrl+S can no longer overwrite typed or
  unreadable text; a decryption failure is no longer shown as an empty note;
  concurrent first saves are retried.
