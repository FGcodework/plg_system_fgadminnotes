<?php

/**
 * @package     FG.Plugin
 * @subpackage  System.Fgadminnotes
 *
 * @copyright   (C) 2026 Fero
 * @license     GNU General Public License version 2 or later
 */

namespace FG\Plugin\System\Fgadminnotes\Extension;

\defined('_JEXEC') or die;

use FG\Plugin\System\Fgadminnotes\Console\RotateKeyCommand;
use Joomla\Application\ApplicationEvents;
use Joomla\CMS\Cache\CacheControllerFactoryAwareTrait;
use Joomla\CMS\Event\Application\AfterRenderEvent;
use Joomla\CMS\Event\Application\BeforeCompileHeadEvent;
use Joomla\CMS\Event\Plugin\AjaxEvent;
use Joomla\CMS\Event\User\AfterDeleteEvent;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Session\Session;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\ParameterType;
use Joomla\Console\Application as ConsoleApp;
use Joomla\Event\EventInterface;
use Joomla\Event\SubscriberInterface;

/**
 * Quick Admin Notes - shared and private notes in the Joomla! back-end.
 *
 * @since  1.0.0
 */
final class Fgadminnotes extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;
    use CacheControllerFactoryAwareTrait;

    /**
     * Load plugin language files automatically.
     *
     * @var    boolean
     * @since  1.0.0
     */
    protected $autoloadLanguage = true;

    /**
     * Shared note row uses user_id = 0.
     *
     * @var    integer
     * @since  1.0.0
     */
    private const SHARED_USER_ID = 0;

    /**
     * #__user_profiles key holding the shared-note revision a user has last
     * seen (server side, so it follows the user across browsers).
     *
     * @var    string
     * @since  1.14.0
     */
    private const SEEN_PROFILE_KEY = 'fgadminnotes.sharedSeen';

    /**
     * Session flag: a back-end login just happened, "open after login" may
     * apply on the next page.
     *
     * @var    string
     * @since  1.14.0
     */
    private const LOGIN_FLAG = 'plg_system_fgadminnotes.afterLogin';

    /**
     * HTTP status codes used for our own deliberate, already-safe-to-show
     * validation/permission errors (see onAjaxFgadminnotes()). Every
     * \RuntimeException this plugin throws with one of these codes must
     * carry a message that is fine to send to the browser as-is - i.e.
     * always a Text::_() localized string, never raw technical detail.
     *
     * @since  1.2.11
     */
    private const SAFE_ERROR_CODES = [400, 403, 405, 429];

    /**
     * Key-rotation attempts allowed per user per window (web UI only).
     *
     * @since  1.7.3
     */
    private const ROTATE_MAX_ATTEMPTS = 5;

    /**
     * Largest note accepted by saveNote(), in BYTES (the client counter uses
     * the same value, see the `maxBytes` script option).
     *
     * @since  1.9.0
     */
    private const MAX_NOTE_BYTES = 1048576;

    /**
     * Version history (1.13.0). A save only archives the state it replaces
     * if the same person did not already save within this many seconds
     * AND a version was archived within that time too - i.e. a burst of
     * saves (autosave!) yields one snapshot per window, not one per save.
     * A different author, a restore and "overwrite anyway" always archive.
     *
     * @since  1.13.0
     */
    private const HISTORY_GAP_SECONDS = 300;

    /**
     * Upper bounds for the history: versions per note (also the ceiling of
     * the `history_versions` parameter) and the total size of the stored
     * versions of one note, whichever is hit first. The oldest go first.
     *
     * @since  1.13.0
     */
    private const HISTORY_MAX_VERSIONS = 50;
    private const HISTORY_MAX_BYTES    = 8388608;

    /**
     * Characters of a version shown as its preview in the history list.
     *
     * @since  1.13.0
     */
    private const HISTORY_PREVIEW_CHARS = 200;

    /**
     * Idle time before autosave fires, in milliseconds (client side).
     *
     * @since  1.13.0
     */
    private const AUTOSAVE_DELAY_MS = 3000;

    /**
     * Window for ROTATE_MAX_ATTEMPTS, in seconds.
     *
     * @since  1.7.3
     */
    private const ROTATE_WINDOW_SECONDS = 300;

    /**
     * Returns an array of events this subscriber will listen to.
     *
     * @return  array
     *
     * @since   1.0.0
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'onBeforeCompileHead'   => 'onBeforeCompileHead',
            'onAfterRender'         => 'onAfterRender',
            'onAjaxFgadminnotes'    => 'onAjaxFgadminnotes',
            'onUserAfterDelete'     => 'onUserAfterDelete',
            'onUserAfterLogin'      => 'onUserAfterLogin',
            // Fired by the Joomla CLI application only, never on web requests.
            ApplicationEvents::BEFORE_EXECUTE => 'registerConsoleCommands',
        ];
    }

    /**
     * Register `fgadminnotes:rotate-key` with Joomla's console application
     * (php cli/joomla.php fgadminnotes:rotate-key).
     *
     * @param   EventInterface  $event  The application event.
     *
     * @return  void
     *
     * @since   1.8.0
     */
    public function registerConsoleCommands(EventInterface $event): void
    {
        $app = \method_exists($event, 'getApplication') ? $event->getApplication() : $this->getApplication();

        if ($app instanceof ConsoleApp) {
            $app->addCommand(new RotateKeyCommand($this));
        }
    }

    /**
     * Register assets and script options in the back-end.
     *
     * @param   BeforeCompileHeadEvent  $event  The event object.
     *
     * @return  void
     *
     * @since   1.0.0
     */
    public function onBeforeCompileHead(BeforeCompileHeadEvent $event): void
    {
        if (!$this->isAllowed()) {
            return;
        }

        // Nothing to show at all - getMarkup() would return '' anyway, but
        // that's only discovered in onAfterRender(); check it here too so
        // this event doesn't register CSS/JS/script options for a feature
        // that has no button and no modal to power.
        if (!(int) $this->params->get('show_shared', 1) && !(int) $this->params->get('show_private', 1)) {
            return;
        }

        $app = $this->getApplication();
        $doc = $app->getDocument();

        if ($doc->getType() !== 'html') {
            return;
        }

        $wa = $doc->getWebAssetManager();

        // Explicit version = newest mtime of our media files, so the URL
        // changes whenever a file does. Joomla's default ('auto') only changes
        // when Joomla itself flushes its media version, which does not happen
        // if the files were replaced any other way than a normal install.
        $assetVersion = $this->getAssetVersion();

        $wa->registerAndUseStyle(
            'plg.system.fgadminnotes',
            'plg_system_fgadminnotes/fgadminnotes.css',
            ['version' => $assetVersion],
            []
        );

        $wa->registerAndUseScript(
            'plg.system.fgadminnotes',
            'plg_system_fgadminnotes/fgadminnotes.js',
            ['version' => $assetVersion],
            ['defer' => true],
            ['core']
        );

        $state = $this->getNotesState();

        $doc->addScriptOptions(
            'plg_system_fgadminnotes',
            [
                'ajaxUrl'     => 'index.php?option=com_ajax&group=system&plugin=fgadminnotes&format=json',
                'token'       => Session::getFormToken(),
                'showShared'  => (bool) $this->params->get('show_shared', 1),
                'showPrivate' => (bool) $this->params->get('show_private', 1),
                'userId'      => (int) $this->getApplication()->getIdentity()->id,
                'maxBytes'    => self::MAX_NOTE_BYTES,
                'sharedState' => $state['sharedState'],
                'hasNotes'    => $state['hasNotes'],
                'openOnLoad'  => $state['openOnLoad'],
                'shortcut'    => $this->getShortcut(),
                'historyEnabled' => $this->getHistoryLimit() > 0,
                'autosave'       => (int) $this->params->get('autosave', 0) === 1,
                'autosaveDelay'  => self::AUTOSAVE_DELAY_MS,
                'text'        => [
                    'autosaved'            => Text::_('PLG_SYSTEM_FGADMINNOTES_JS_AUTOSAVED'),
                    'history'              => [
                        'loading'        => Text::_('PLG_SYSTEM_FGADMINNOTES_HISTORY_LOADING'),
                        'error'          => Text::_('PLG_SYSTEM_FGADMINNOTES_HISTORY_ERROR'),
                        'empty'          => Text::_('PLG_SYSTEM_FGADMINNOTES_HISTORY_EMPTY'),
                        'unreadable'     => Text::_('PLG_SYSTEM_FGADMINNOTES_HISTORY_UNREADABLE'),
                        'emptyVersion'   => Text::_('PLG_SYSTEM_FGADMINNOTES_HISTORY_EMPTY_VERSION'),
                        'restore'        => Text::_('PLG_SYSTEM_FGADMINNOTES_HISTORY_RESTORE'),
                        'delete'         => Text::_('PLG_SYSTEM_FGADMINNOTES_HISTORY_DELETE'),
                        'deleteAll'      => Text::_('PLG_SYSTEM_FGADMINNOTES_HISTORY_DELETE_ALL'),
                        'confirmDelete'  => Text::_('PLG_SYSTEM_FGADMINNOTES_HISTORY_CONFIRM_DELETE'),
                        'confirmDeleteAll' => Text::_('PLG_SYSTEM_FGADMINNOTES_HISTORY_CONFIRM_DELETE_ALL'),
                        'replaceConfirm' => Text::_('PLG_SYSTEM_FGADMINNOTES_HISTORY_REPLACE_CONFIRM'),
                        'restored'       => Text::_('PLG_SYSTEM_FGADMINNOTES_HISTORY_RESTORED'),
                        'blocked'        => Text::_('PLG_SYSTEM_FGADMINNOTES_HISTORY_BLOCKED'),
                        'itemTemplate'   => Text::_('PLG_SYSTEM_FGADMINNOTES_HISTORY_ITEM_TEMPLATE'),
                    ],
                    'fmt'           => [
                        'bold'   => Text::_('PLG_SYSTEM_FGADMINNOTES_FMT_PLACEHOLDER_BOLD'),
                        'italic' => Text::_('PLG_SYSTEM_FGADMINNOTES_FMT_PLACEHOLDER_ITALIC'),
                        'code'   => Text::_('PLG_SYSTEM_FGADMINNOTES_FMT_PLACEHOLDER_CODE'),
                        'link'   => Text::_('PLG_SYSTEM_FGADMINNOTES_FMT_PLACEHOLDER_LINK'),
                    ],
                    'sizeTemplate'  => Text::_('PLG_SYSTEM_FGADMINNOTES_JS_SIZE_TEMPLATE'),
                    'saved'         => Text::_('PLG_SYSTEM_FGADMINNOTES_JS_SAVED'),
                    'saveError'     => Text::_('PLG_SYSTEM_FGADMINNOTES_JS_SAVE_ERROR'),
                    'loadError'     => Text::_('PLG_SYSTEM_FGADMINNOTES_JS_LOAD_ERROR'),
                    'loading'       => Text::_('PLG_SYSTEM_FGADMINNOTES_JS_LOADING'),
                    'unsaved'       => Text::_('PLG_SYSTEM_FGADMINNOTES_JS_UNSAVED'),
                    // {name} and {date} are replaced client-side - the date
                    // has to be formatted in the admin's own browser/locale/
                    // timezone, so it can't be rendered fully server-side.
                    'metaTemplate'         => Text::_('PLG_SYSTEM_FGADMINNOTES_JS_META_TEMPLATE'),
                    'conflictMetaTemplate' => Text::_('PLG_SYSTEM_FGADMINNOTES_JS_CONFLICT_META_TEMPLATE'),
                    'previewToggle'        => Text::_('PLG_SYSTEM_FGADMINNOTES_PREVIEW_TOGGLE'),
                    'previewToggleEdit'    => Text::_('PLG_SYSTEM_FGADMINNOTES_PREVIEW_TOGGLE_EDIT'),
                    'rotateRunning'        => Text::_('PLG_SYSTEM_FGADMINNOTES_JS_ROTATE_RUNNING'),
                    'rotateResult'         => Text::_('PLG_SYSTEM_FGADMINNOTES_JS_ROTATE_RESULT'),
                    'confirm'              => [
                        'title'   => Text::_('PLG_SYSTEM_FGADMINNOTES_JS_CONFIRM_TITLE'),
                        'ok'      => Text::_('JYES'),
                        'cancel'  => Text::_('JCANCEL'),
                        'discard' => Text::_('PLG_SYSTEM_FGADMINNOTES_JS_CONFIRM_DISCARD'),
                    ],
                    'rotateVersions'       => Text::_('PLG_SYSTEM_FGADMINNOTES_JS_ROTATE_VERSIONS'),
                ],
            ]
        );
    }

    /**
     * Cache-busting version for the plugin's CSS/JS: the newest modification
     * time of the two files, or Joomla's own 'auto' if they cannot be read.
     *
     * @return  string
     *
     * @since   1.10.3
     */
    private function getAssetVersion(): string
    {
        $newest = 0;

        foreach (['css/fgadminnotes.css', 'js/fgadminnotes.js'] as $file) {
            $newest = \max($newest, (int) @\filemtime(JPATH_ROOT . '/media/plg_system_fgadminnotes/' . $file));
        }

        return $newest > 0 ? (string) $newest : 'auto';
    }

    /**
     * What the button needs to know about the notes, from ONE indexed lookup
     * per back-end page (revision, last editor and whether there is any text
     * - the content itself is neither read nor decrypted):
     *  - `sharedState`: revision / last editor / the revision this user has
     *    seen, for the "changed by someone else" dot (null when that dot is
     *    off or the shared note is hidden);
     *  - `hasNotes`: at least one visible note contains text;
     *  - `openOnLoad`: open the modal now (setting "open after login").
     * Anything going wrong yields "nothing to show" - an indicator must never
     * break a page.
     *
     * @return  array{sharedState: array|null, hasNotes: bool, openOnLoad: bool}
     *
     * @since   1.14.0
     */
    private function getNotesState(): array
    {
        $none = ['sharedState' => null, 'hasNotes' => false, 'openOnLoad' => false];

        $app        = $this->getApplication();
        $userId     = (int) $app->getIdentity()->id;
        $showShared = (int) $this->params->get('show_shared', 1) === 1;
        $showOwn    = (int) $this->params->get('show_private', 1) === 1;
        $mode       = (int) $this->params->get('open_after_login', 0);

        // The flag is consumed by the first page that renders the plugin.
        $session   = $app->getSession();
        $afterLogin = (bool) $session->get(self::LOGIN_FLAG, false);

        if ($afterLogin) {
            $session->clear(self::LOGIN_FLAG);
        }

        $wantDot   = $showShared && (int) $this->params->get('show_change_indicator', 1) === 1;
        $wantHas   = (int) $this->params->get('notes_indicator', 1) === 1;
        $needState = $wantDot || $wantHas || ($afterLogin && $mode === 2);

        if (!$needState) {
            return ['sharedState' => null, 'hasNotes' => false, 'openOnLoad' => $afterLogin && $mode === 1];
        }

        try {
            $db    = $this->getDatabase();
            $query = $db->getQuery(true)
                ->select([
                    $db->quoteName('user_id'),
                    $db->quoteName('revision'),
                    $db->quoteName('modified_by'),
                    'LENGTH(' . $db->quoteName('note') . ') AS ' . $db->quoteName('len'),
                ])
                ->from($db->quoteName('#__fgadminnotes'))
                ->where($db->quoteName('user_id') . ' IN (' . self::SHARED_USER_ID . ', ' . $userId . ')');

            $rows = $db->setQuery($query)->loadObjectList('user_id');
            $seen = $this->getSeenRevision($userId);
        } catch (\Throwable $e) {
            $this->logUnexpectedError($e);

            return $none;
        }

        $shared = $rows[self::SHARED_USER_ID] ?? null;
        $own    = $rows[$userId] ?? null;

        $sharedState = null;
        $changed     = false;

        if ($showShared && $shared !== null) {
            $sharedState = [
                'revision'   => (int) $shared->revision,
                'modifiedBy' => (int) $shared->modified_by,
                'seen'       => $seen,
            ];

            $changed = $sharedState['revision'] > 0
                && $sharedState['modifiedBy'] !== $userId
                && $sharedState['seen'] !== $sharedState['revision'];
        }

        $hasNotes = $wantHas && (
            ($showShared && $shared !== null && (int) $shared->len > 0)
            || ($showOwn && $own !== null && (int) $own->len > 0)
        );

        return [
            'sharedState' => $wantDot ? $sharedState : null,
            'hasNotes'    => $hasNotes,
            'openOnLoad'  => $afterLogin && ($mode === 1 || ($mode === 2 && $changed)),
        ];
    }

    /**
     * The shared-note revision this user has seen (null = never).
     *
     * @param   integer  $userId  The user.
     *
     * @return  integer|null
     *
     * @since   1.14.0
     */
    private function getSeenRevision(int $userId): ?int
    {
        $db    = $this->getDatabase();
        $key   = self::SEEN_PROFILE_KEY;
        $query = $db->getQuery(true)
            ->select($db->quoteName('profile_value'))
            ->from($db->quoteName('#__user_profiles'))
            ->where($db->quoteName('user_id') . ' = :userId')
            ->where($db->quoteName('profile_key') . ' = :key')
            ->bind(':userId', $userId, ParameterType::INTEGER)
            ->bind(':key', $key);

        $value = $db->setQuery($query)->loadResult();

        return ($value === null || !ctype_digit((string) $value)) ? null : (int) $value;
    }

    /**
     * Remember that the user has seen this revision of the shared note.
     * Best effort: never makes loading or saving fail.
     *
     * @param   integer  $userId    The user.
     * @param   integer  $revision  The revision seen.
     *
     * @return  void
     *
     * @since   1.14.0
     */
    private function setSeenRevision(int $userId, int $revision): void
    {
        if ($userId <= 0 || $revision <= 0) {
            return;
        }

        try {
            if ($this->getSeenRevision($userId) === $revision) {
                return;
            }

            $db    = $this->getDatabase();
            $value = $db->quote((string) $revision);

            // (user_id, profile_key) is unique: one row per user. Plain
            // quoted values on purpose - a query cast to string loses its
            // bound parameters (see attemptSaveNote()); $userId and
            // $revision are integers.
            $db->setQuery(
                'INSERT INTO ' . $db->quoteName('#__user_profiles')
                . ' (' . $db->quoteName('user_id') . ', ' . $db->quoteName('profile_key') . ', ' . $db->quoteName('profile_value') . ', ' . $db->quoteName('ordering') . ')'
                . ' VALUES (' . (int) $userId . ', ' . $db->quote(self::SEEN_PROFILE_KEY) . ', ' . $value . ', 0)'
                . ' ON DUPLICATE KEY UPDATE ' . $db->quoteName('profile_value') . ' = ' . $value
            )->execute();
        } catch (\Throwable $e) {
            $this->logUnexpectedError($e);
        }
    }

    /**
     * Back-end login succeeded: remember it so the next page can open the
     * notes (setting "open after login"). Nothing else happens here.
     *
     * @param   EventInterface  $event  The event.
     *
     * @return  void
     *
     * @since   1.14.0
     */
    public function onUserAfterLogin(EventInterface $event): void
    {
        $app = $this->getApplication();

        if (!$app->isClient('administrator') || (int) $this->params->get('open_after_login', 0) === 0) {
            return;
        }

        $app->getSession()->set(self::LOGIN_FLAG, true);
    }

    /**
     * The optional keyboard shortcut for opening the modal, e.g. "Alt+Shift+N".
     * Empty (disabled) unless it is a valid combination with at least one
     * modifier and exactly one letter or digit.
     *
     * @return  string
     *
     * @since   1.9.0
     */
    private function getShortcut(): string
    {
        $value = \trim((string) $this->params->get('shortcut_key', ''));

        return \preg_match('/^(?:(?:Ctrl|Alt|Shift|Meta)\+){1,3}[A-Za-z0-9]$/', $value) === 1 ? $value : '';
    }

    /**
     * Inject the trigger button and the modal markup into the rendered page.
     *
     * @param   AfterRenderEvent  $event  The event object.
     *
     * @return  void
     *
     * @since   1.0.0
     */
    public function onAfterRender(AfterRenderEvent $event): void
    {
        if (!$this->isAllowed()) {
            return;
        }

        // Same check as onBeforeCompileHead(): with both note types
        // disabled, getMarkup() returns '' anyway (see its own check on
        // $tabs === ''), but there's no reason to even scan the rendered
        // body for </body> and build an empty injection for it.
        if (!(int) $this->params->get('show_shared', 1) && !(int) $this->params->get('show_private', 1)) {
            return;
        }

        $app = $this->getApplication();

        if ($app->getDocument()->getType() !== 'html') {
            return;
        }

        $body = $app->getBody();

        // strripos(), not str_ireplace(): the naive str_ireplace() approach
        // replaces EVERY "</body>" occurrence, not just the real closing
        // document tag - the same literal text can appear inside an inline
        // <script> block, JSON-embedded HTML, or other third-party content,
        // which would inject our markup (and re-declare our element ids)
        // multiple times. strripos() finds only the LAST occurrence, which
        // in well-formed HTML is the actual closing tag.
        $position = strripos($body, '</body>');

        if ($position === false) {
            return;
        }

        // Guard against double-injection outright (e.g. this event somehow
        // firing twice for the same response) rather than relying solely on
        // "insert once" call semantics.
        if (str_contains($body, 'id="fgan-modal"')) {
            return;
        }

        $body = substr_replace($body, $this->getMarkup(), $position, 0);

        $app->setBody($body);
    }

    /**
     * Ajax endpoint: load and save notes.
     *
     * URL: index.php?option=com_ajax&group=system&plugin=fgadminnotes&format=json
     *
     * Any exception thrown here ends up in the JSON response's `message`
     * field verbatim (Joomla's JsonResponse just calls getMessage() on it -
     * see com_ajax's ajax.php) - so this method only ever lets through
     * exceptions it deliberately threw itself, with a known-safe, already
     * localized message (see SAFE_ERROR_CODES). Anything else - a database
     * failure, a bug, any other \Throwable - is logged with full technical
     * detail via logUnexpectedError() and replaced with one generic,
     * localized message before it can reach the browser.
     *
     * @param   AjaxEvent  $event  The event object.
     *
     * @return  void
     *
     * @since   1.0.0
     */
    public function onAjaxFgadminnotes(AjaxEvent $event): void
    {
        try {
            $this->dispatchAjax($event);
        } catch (\RuntimeException $e) {
            if (\in_array($e->getCode(), self::SAFE_ERROR_CODES, true)) {
                // One of our own deliberate validation/permission checks -
                // its message is already safe and localized, let it through.
                throw $e;
            }

            $this->logUnexpectedError($e);
            throw new \RuntimeException(Text::_('PLG_SYSTEM_FGADMINNOTES_ERROR_SERVER'), 500);
        } catch (\Throwable $e) {
            // Not even one of our own RuntimeExceptions - definitely not a
            // deliberate, safe validation error (e.g. a DB driver exception,
            // a TypeError, ...).
            $this->logUnexpectedError($e);
            throw new \RuntimeException(Text::_('PLG_SYSTEM_FGADMINNOTES_ERROR_SERVER'), 500);
        }
    }

    /**
     * Log the technical detail of an unexpected error server-side, so it
     * never has to reach the UI to be diagnosable. Uses Joomla's standard
     * logging (a no-op if the site has no logger configured for this
     * category - never fatal either way).
     *
     * @param   \Throwable  $e  The exception to log.
     *
     * @return  void
     *
     * @since   1.2.11
     */
    private function logUnexpectedError(\Throwable $e): void
    {
        Log::add(
            sprintf('%s: %s in %s:%d', \get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()),
            Log::ERROR,
            'plg_system_fgadminnotes'
        );
    }

    /**
     * Clean up an orphaned private note when the Joomla user who owned it is
     * deleted. `user_id = 0` is reserved for the shared note (see
     * SHARED_USER_ID), so a straightforward foreign key against `#__users`
     * isn't viable here - row 0 would never correspond to a real user row.
     * A real Joomla user id is always > 0, so keying this off the deleted
     * user's actual id naturally can never touch the shared note by
     * mistake, without needing any special-casing.
     *
     * Deliberately does nothing (rather than throwing) on any failure here:
     * this runs strictly after the user row has already been deleted (see
     * UserModel::delete() - the event only fires once `$table->delete()`
     * has succeeded, outside any transaction that could still roll back),
     * so a problem cleaning up one leftover note must never be allowed to
     * disrupt the user-deletion flow that already completed successfully.
     *
     * @param   AfterDeleteEvent  $event  The event object.
     *
     * @return  void
     *
     * @since   1.3.6
     */
    public function onUserAfterDelete(AfterDeleteEvent $event): void
    {
        if (!$event->getDeletingResult()) {
            return;
        }

        $userId = (int) ($event->getUser()['id'] ?? 0);

        if ($userId <= 0) {
            return;
        }

        // Consistent with isAllowed(): this plugin only ever created rows
        // on MySQL/MariaDB (see README) - on any other driver there is
        // nothing of ours to clean up.
        if ($this->getDatabase()->getServerType() !== 'mysql') {
            return;
        }

        try {
            $db = $this->getDatabase();

            $key   = self::SEEN_PROFILE_KEY;
            $query = $db->getQuery(true)
                ->delete($db->quoteName('#__user_profiles'))
                ->where($db->quoteName('user_id') . ' = :userId')
                ->where($db->quoteName('profile_key') . ' = :key')
                ->bind(':userId', $userId, ParameterType::INTEGER)
                ->bind(':key', $key);

            $db->setQuery($query)->execute();

            foreach (['#__fgadminnotes', '#__fgadminnotes_revisions'] as $table) {
                $query = $db->getQuery(true)
                    ->delete($db->quoteName($table))
                    ->where($db->quoteName('user_id') . ' = :userId')
                    ->bind(':userId', $userId, ParameterType::INTEGER);

                $db->setQuery($query)->execute();
            }
        } catch (\Throwable $e) {
            $this->logUnexpectedError($e);
        }
    }

    /**
     * The actual endpoint logic, split out from onAjaxFgadminnotes() so
     * that method can wrap it in one place with the exception-sanitizing
     * try/catch described there.
     *
     * @param   AjaxEvent  $event  The event object.
     *
     * @return  void
     *
     * @since   1.2.11
     */
    private function dispatchAjax(AjaxEvent $event): void
    {
        if (!$this->isAllowed(false)) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $app   = $this->getApplication();
        $input = $app->getInput();

        // The whole endpoint is POST-only now (both load and save): this
        // keeps the CSRF token, and the note content the response carries
        // back, out of the URL entirely - out of server/proxy access logs,
        // browser history, and any GET-based caching layer.
        if ($input->getMethod() !== 'POST') {
            throw new \RuntimeException(Text::_('PLG_SYSTEM_FGADMINNOTES_ERROR_METHOD_NOT_ALLOWED'), 405);
        }

        // Check the token from the POST body only - never accept it via a
        // query string parameter, even though Joomla's own checkToken('request')
        // would technically still honour one there.
        if (!Session::checkToken('post')) {
            throw new \RuntimeException(Text::_('JINVALID_TOKEN'), 403);
        }

        // Every response from this endpoint can contain note content -
        // never let it be cached by the browser, a shared proxy, or stored
        // in disk/back-forward cache. Joomla's own com_ajax entry point
        // already calls allowCache(false), but that only ever produces the
        // weaker "Cache-Control: no-cache" (still storable, just requires
        // revalidation) - this adds the stricter "no-store" directive.
        $app->setHeader('Cache-Control', 'no-store', true);

        $task = $input->getCmd('task', 'load');

        switch ($task) {
            case 'save':
                $event->addResult($this->saveNote());
                break;

            case 'load':
                $event->addResult($this->loadNotes());
                break;

            case 'history':
                $event->addResult($this->listHistory());
                break;

            case 'historyText':
                $event->addResult($this->historyText());
                break;

            case 'historyDelete':
                $event->addResult($this->deleteHistory());
                break;

            case 'rotateKey':
                // A genuinely destructive maintenance action (touches every
                // encrypted row, using a secret typed into this very
                // request) - gated separately from the general
                // isAllowed()/canEditShared() checks above, which are about
                // ordinary note-taking access, not this. Only a Super User
                // may run it, regardless of usergroups/canEditShared config.
                if (!$app->getIdentity()->authorise('core.admin')) {
                    throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
                }

                // Fixed, always-on limit (independent of the save limiter's
                // settings): every attempt costs a full table scan and a
                // wrong old_secret is a guessable input, so a hijacked
                // Super User session must not be able to try them in bulk.
                $this->checkRateLimit((int) $app->getIdentity()->id, 'rotate', self::ROTATE_MAX_ATTEMPTS, self::ROTATE_WINDOW_SECONDS);

                $oldSecret = (string) $input->post->get('old_secret', '', 'raw');

                if ($oldSecret === '') {
                    throw new \RuntimeException(Text::_('PLG_SYSTEM_FGADMINNOTES_ERROR_ROTATE_MISSING_SECRET'), 400);
                }

                $event->addResult($this->rotateEncryptionKey($oldSecret));
                break;

            default:
                throw new \RuntimeException(Text::_('PLG_SYSTEM_FGADMINNOTES_ERROR_INVALID_TASK'), 400);
        }

        // Opportunistic complement to onUserAfterDelete(): that event only
        // ever fires for a deletion that goes through Joomla's own
        // application layer. A user row removed directly in the database
        // (a manual DELETE, a restored backup, some other tool entirely)
        // never triggers any Joomla event at all, so it would otherwise
        // leave that user's private note orphaned forever with nothing to
        // ever notice. This runs the same cleanup as a cheap, state-based
        // sweep instead of relying on a specific deletion path - low-odds
        // per call (this endpoint is hit often enough, on every modal open
        // and every save, that real coverage adds up quickly) rather than
        // needing a dedicated Joomla Scheduler task for what is a very
        // low-value, rare cleanup.
        if (random_int(1, 50) === 1) {
            $this->cleanupOrphanedPrivateNotes();
        }
    }

    /**
     * Delete any private note whose owning Joomla user no longer exists,
     * regardless of how that user was removed. Unlike onUserAfterDelete()
     * (which only reacts to a deletion that actually went through Joomla's
     * own event system), this is a state-based sweep: it looks at what's
     * actually in the database right now, so it also catches a user row
     * removed by a direct SQL DELETE, a restored backup missing that user,
     * or any other route that bypasses Joomla's application layer entirely.
     *
     * `user_id = 0` (the shared note) is excluded explicitly - it will
     * never match a real row in `#__users` either way (Joomla user ids are
     * always > 0), but the exclusion is spelled out anyway so this stays
     * correct even if that ever stopped being true.
     *
     * Never lets a failure here propagate - this is best-effort background
     * hygiene, not something that should ever affect the actual request
     * that happened to trigger it.
     *
     * @return  void
     *
     * @since   1.3.8
     */
    private function cleanupOrphanedPrivateNotes(): void
    {
        if ($this->getDatabase()->getServerType() !== 'mysql') {
            return;
        }

        try {
            $db = $this->getDatabase();

            $query = 'DELETE n FROM ' . $db->quoteName('#__fgadminnotes', 'n')
                . ' LEFT JOIN ' . $db->quoteName('#__users', 'u') . ' ON ' . $db->quoteName('u.id') . ' = ' . $db->quoteName('n.user_id')
                . ' WHERE ' . $db->quoteName('n.user_id') . ' != 0 AND ' . $db->quoteName('u.id') . ' IS NULL';

            $db->setQuery($query)->execute();

            // Versions of a removed user's private note go with it.
            $query = 'DELETE r FROM ' . $db->quoteName('#__fgadminnotes_revisions', 'r')
                . ' LEFT JOIN ' . $db->quoteName('#__users', 'u') . ' ON ' . $db->quoteName('u.id') . ' = ' . $db->quoteName('r.user_id')
                . ' WHERE ' . $db->quoteName('r.user_id') . ' != 0 AND ' . $db->quoteName('u.id') . ' IS NULL';

            $db->setQuery($query)->execute();
        } catch (\Throwable $e) {
            $this->logUnexpectedError($e);
        }
    }

    /**
     * Re-encrypt every encrypted note under the site's CURRENT secret,
     * reading each one with a caller-supplied OLD secret first.
     *
     * This exists for the situation where the `secret` in
     * configuration.php has already been changed (or is about to be): once
     * that happens, deriveKey() only ever knows the CURRENT value - there is
     * no way to recover the old one from anywhere else, so the caller must
     * supply it explicitly (typed once, used only for the duration of this
     * single call, never stored).
     *
     * "Dual-key" in the sense requested: within this one pass, both keys
     * are meaningfully in play at once - the OLD-secret-derived key to READ
     * each row, the CURRENT-secret-derived key (via the normal encrypt(),
     * unchanged) to WRITE it back - without ever persisting the old secret
     * anywhere or leaving a longer-lived "dual key mode" toggled on
     * afterwards. Given this plugin's table is always small (one shared
     * note plus one private note per admin who's ever used it), the whole
     * table is processed synchronously in a single call rather than needing
     * a background/long-running migration.
     *
     * A row that fails to decrypt under the supplied old secret is left
     * completely untouched and reported as "skipped" - it might already be
     * on the current secret (nothing to do), or the caller may simply have
     * the wrong old secret, or it could be tampered/corrupted; this method
     * has no way to tell those apart, and touching a row it can't verify
     * would risk exactly the kind of silent data loss NoteDecryptionException
     * exists elsewhere in this plugin to prevent.
     *
     * @param   string  $oldSecret  The site secret notes are currently encrypted under.
     *
     * @return  array{migrated: int, skipped: int, versionsMigrated: int, versionsSkipped: int, failed: int, notes: string[]}
     *
     * @since   1.6.0
     */
    public function rotateEncryptionKey(string $oldSecret): array
    {
        $migrated = 0;
        $skipped  = 0;
        $failed   = 0; // stays 0 unless the whole run is rolled back
        $notes    = [];

        // The archived versions (1.13.0) are encrypted under the same
        // per-owner keys and are migrated in the same transaction.
        $versionsMigrated = 0;
        $versionsSkipped  = 0;

        $db = $this->getDatabase();

        // All-or-nothing: one transaction, every encrypted row locked with
        // FOR UPDATE for its duration. This (a) stops a concurrent save from
        // landing between our SELECT and UPDATE and being overwritten by
        // older text, and (b) means a DB failure half-way rolls everything
        // back instead of leaving a mix of old-key and new-key rows.
        $db->transactionStart();

        try {
            $query = $db->getQuery(true)
                ->select($db->quoteName(['id', 'user_id', 'note', 'revision']))
                ->from($db->quoteName('#__fgadminnotes'))
                ->where($db->quoteName('encrypted') . ' = 1');

            $db->setQuery(((string) $query) . ' FOR UPDATE');
            $rows = $db->loadObjectList();

            foreach ($rows as $row) {
                $ownerId = (int) $row->user_id;

                try {
                    $plain = $this->decrypt((string) $row->note, $ownerId, $oldSecret);
                } catch (NoteDecryptionException $e) {
                    $skipped++;
                    $notes[] = "user_id={$ownerId}: could not decrypt with the supplied old secret (already migrated, wrong secret, or corrupted) - left untouched";
                    continue;
                }

                $newPayload = $this->encrypt($plain, $ownerId);

                $update = (object) [
                    'id'       => $row->id,
                    'note'     => $newPayload,
                    'revision' => (int) $row->revision + 1,
                ];

                $db->updateObject('#__fgadminnotes', $update, 'id');
                $migrated++;
            }

            $query = $db->getQuery(true)
                ->select($db->quoteName(['id', 'user_id', 'note']))
                ->from($db->quoteName('#__fgadminnotes_revisions'))
                ->where($db->quoteName('encrypted') . ' = 1');

            $db->setQuery(((string) $query) . ' FOR UPDATE');

            foreach ($db->loadObjectList() as $version) {
                $ownerId = (int) $version->user_id;

                try {
                    $plain = $this->decrypt((string) $version->note, $ownerId, $oldSecret);
                } catch (NoteDecryptionException $e) {
                    $versionsSkipped++;
                    continue;
                }

                $update = (object) [
                    'id'        => $version->id,
                    'note'      => $this->encrypt($plain, $ownerId),
                    'encrypted' => 1,
                ];

                $db->updateObject('#__fgadminnotes_revisions', $update, 'id');
                $versionsMigrated++;
            }

            $db->transactionCommit();
        } catch (\Throwable $e) {
            try {
                $db->transactionRollback();
            } catch (\Throwable $rollbackError) {
                $this->logUnexpectedError($rollbackError);
            }

            $this->logUnexpectedError($e);

            // Nothing was changed (rolled back), so report that honestly.
            return [
                'migrated' => 0,
                'skipped'  => $skipped,
                'versionsMigrated' => 0,
                'versionsSkipped'  => 0,
                'failed'   => 1,
                'notes'    => array_merge($notes, [
                    'Rotation aborted and rolled back - no row was changed: ' . $e->getMessage(),
                ]),
            ];
        }

        return [
            'migrated' => $migrated,
            'skipped'  => $skipped,
            'versionsMigrated' => $versionsMigrated,
            'versionsSkipped'  => $versionsSkipped,
            'failed'   => $failed,
            'notes'    => $notes,
        ];
    }

    /**
     * Load both notes for the current user.
     *
     * @return  array
     *
     * @since   1.0.0
     */
    private function loadNotes(): array
    {
        $userId = (int) $this->getApplication()->getIdentity()->id;
        $result = [];

        if ((int) $this->params->get('show_shared', 1) === 1) {
            $result['shared'] = $this->readNote(self::SHARED_USER_ID);

            // Opening the notes = the current shared revision has been seen.
            $this->setSeenRevision($userId, (int) $result['shared']['revision']);
        }

        if ((int) $this->params->get('show_private', 1) === 1) {
            $result['private'] = $this->readNote($userId);
        }

        return $result;
    }

    /**
     * Simple per-user throttle on saving, backed by Joomla's own cache
     * layer (no extra DB table). A fixed window: at most `rate_limit_max_saves`
     * saves per `rate_limit_window_seconds` seconds per user id. Protects
     * against a compromised/scripted session hammering writes (encryption +
     * DB work on every call) - deliberately NOT applied to `load`, which is
     * read-only and far cheaper.
     *
     * Fails OPEN, not closed: if the cache layer itself is unavailable or
     * misbehaves (including a site with no real cache handler configured,
     * where every read is always a "miss"), this never blocks a legitimate
     * save - it just means the throttle is a no-op on that particular site,
     * which is logged so it's not a silent surprise if noticed later. A
     * `rate_limit_max_saves` of 0 (or less) disables the check outright.
     *
     * @param   integer  $userId  The current user's id (already authenticated by this point).
     *
     * @return  void
     *
     * @throws  \RuntimeException  With code 429 (in SAFE_ERROR_CODES) when the limit is exceeded.
     *
     * @since   1.5.0
     */
    private function checkRateLimit(int $userId, string $bucket = 'save', ?int $maxOverride = null, ?int $windowOverride = null): void
    {
        $maxSaves = $maxOverride ?? (int) $this->params->get('rate_limit_max_saves', 20);

        if ($maxSaves <= 0) {
            return;
        }

        $windowSeconds = max(1, $windowOverride ?? (int) $this->params->get('rate_limit_window_seconds', 60));
        $count         = null;
        $retryAfter    = $windowSeconds;

        try {
            $cache = $this->getCacheControllerFactory()->createCacheController('output', [
                'defaultgroup' => 'plg_system_fgadminnotes_ratelimit',
                // Force caching ON for this controller specifically,
                // regardless of the site's global caching setting - a
                // rate limiter that silently does nothing whenever the
                // site has caching turned off would be a confusing,
                // invisible failure mode.
                'caching'      => true,
                // Joomla cache lifetime is in MINUTES; our own window is in
                // seconds and tracked inside the stored value itself (see
                // below), so this only needs to outlive one window with a
                // little headroom, not match it exactly.
                'lifetime'     => max(1, (int) ceil($windowSeconds / 60)) + 1,
            ]);

            $key = $bucket . '-' . $userId;
            $now = time();

            $raw   = $cache->get($key);
            $entry = \is_string($raw) ? json_decode($raw, true) : null;

            if (!\is_array($entry) || !isset($entry['start'], $entry['count']) || ($now - (int) $entry['start']) >= $windowSeconds) {
                // No entry, a corrupt/unexpected value, or the previous
                // window has fully elapsed - start a fresh one.
                $entry = ['start' => $now, 'count' => 0];
            }

            $entry['count']++;

            $cache->store(json_encode($entry), $key);

            $count      = (int) $entry['count'];
            $retryAfter = max(1, $windowSeconds - ($now - (int) $entry['start']));
        } catch (\Throwable $e) {
            $this->logUnexpectedError($e);

            return;
        }

        if ($count > $maxSaves) {
            throw new \RuntimeException(
                Text::sprintf(
                    $bucket === 'rotate'
                        ? 'PLG_SYSTEM_FGADMINNOTES_ERROR_ROTATE_RATE_LIMITED'
                        : 'PLG_SYSTEM_FGADMINNOTES_ERROR_RATE_LIMITED',
                    $retryAfter
                ),
                429
            );
        }
    }

    /**
     * Save one note (shared or private) from the request.
     *
     * Uses optimistic locking on the `revision` column: the client must send
     * back the revision it last loaded. The row is locked with SELECT ... FOR
     * UPDATE inside a transaction so two concurrent saves (e.g. two admins
     * saving the shared note, or the same admin in two tabs) can never race
     * past each other - the second save always sees the first one's new
     * revision and is rejected as a conflict instead of silently overwriting it.
     *
     * @return  array
     *
     * @since   1.0.0
     */
    private function saveNote(): array
    {
        $app     = $this->getApplication();
        $input   = $app->getInput();
        $type    = $input->getCmd('type', 'shared');
        $note    = (string) $input->post->get('note', '', 'raw');
        $userId  = (int) $app->getIdentity()->id;
        $clientRevision = $input->post->getInt('revision', 0);

        // Set by the client for the first save after a restore from the
        // history and for "overwrite anyway": the state being replaced is
        // then always archived, whatever the burst rule says.
        $forceArchive = $input->post->getInt('archive', 0) === 1;

        $this->checkRateLimit($userId);

        if (!\in_array($type, ['shared', 'private'], true)) {
            throw new \RuntimeException(Text::_('PLG_SYSTEM_FGADMINNOTES_ERROR_INVALID_TYPE'), 400);
        }

        // Basic sanity limit (1 MB of text is more than enough)
        if (\strlen($note) > self::MAX_NOTE_BYTES) {
            throw new \RuntimeException(Text::_('PLG_SYSTEM_FGADMINNOTES_ERROR_NOTE_TOO_LONG'), 400);
        }

        if ($type === 'private') {
            if ((int) $this->params->get('show_private', 1) !== 1) {
                throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
            }

            $ownerId = $userId;
        } else {
            // At this point $type is guaranteed to be exactly 'shared' by
            // the in_array() check above - never an arbitrary/mistyped
            // value silently treated as shared.
            if ((int) $this->params->get('show_shared', 1) !== 1) {
                throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
            }

            // Being allowed to USE the plugin (isAllowed()/usergroups) and
            // being allowed to VIEW the shared note (show_shared) does not
            // imply being allowed to OVERWRITE it. This is checked here,
            // authoritatively, server-side - the client only hides the Save
            // buttons for a view-only user as a UX nicety, which is not a
            // security boundary on its own.
            if (!$this->canEditShared($app->getIdentity())) {
                throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
            }

            $ownerId = self::SHARED_USER_ID;
        }

        // An empty note is stored as an empty string, not as ciphertext of
        // nothing: "does this note contain text?" is then a plain length
        // check (button indicator) and there is nothing to protect anyway.
        $encrypt = (int) $this->params->get('encrypt', 1) === 1 && $note !== '';
        $stored  = $encrypt ? $this->encrypt($note, $ownerId) : $note;

        $db  = $this->getDatabase();

        // Two admins can both pass the "no row yet" check in lockRow() at the
        // same time (InnoDB gap locks from a SELECT ... FOR UPDATE that finds
        // no match do not block each other - only the subsequent INSERT does).
        // The loser's INSERT then fails with a duplicate-key error (1062) or,
        // if both gap locks are held simultaneously, InnoDB detects a genuine
        // deadlock (1213) and kills one side. Retrying re-runs the lock+decide
        // step, which now finds the winner's row and returns the normal,
        // friendly conflict response instead of a raw exception.
        $maxAttempts = 3;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $result = $this->attemptSaveNote($db, $type, $ownerId, $userId, $clientRevision, $stored, $encrypt, $note, $forceArchive);

                if ($ownerId === self::SHARED_USER_ID && !empty($result['saved'])) {
                    $this->setSeenRevision($userId, (int) $result['revision']);
                }

                return $result;
            } catch (\Throwable $e) {
                // Not only MySQLi: see isTransientDbError().
                if (!self::isTransientDbError($e) || $attempt === $maxAttempts) {
                    throw $e;
                }

                // Brief jittered backoff before retrying, so both sides of a
                // real race don't immediately collide again.
                usleep(random_int(20000, 60000));
            }
        }

        // Unreachable (loop always returns or throws), but keeps static
        // analysis happy about a guaranteed return type.
        throw new \RuntimeException('Save failed', 500);
    }

    /**
     * Is this a transient InnoDB error that is worth retrying - duplicate key
     * on a racing first INSERT (1062), deadlock (1213), lock wait timeout
     * (1205)?
     *
     * The numeric code alone is NOT portable between Joomla's DB drivers:
     *  - MySQLi puts the MySQL errno (1062/1213/1205) in getCode().
     *  - PDO MySQL's driver does `(int) $statement->errorCode()`, and that is
     *    an SQLSTATE *string*: '23000' (duplicate key) -> 23000, '40001'
     *    (deadlock) -> 40001, 'HY000' (lock wait timeout) -> 0. The real
     *    MySQL errno is only present inside the message, which Joomla builds
     *    as implode(', ', errorInfo()) = "<SQLSTATE>, <errno>, <text>".
     *
     * So check the code, the message's errno field, and any previous
     * exception in the chain.
     *
     * @param   \Throwable  $e  The exception caught while saving.
     *
     * @return  boolean
     *
     * @since   1.6.1
     */
    private static function isTransientDbError(\Throwable $e): bool
    {
        $errnos = [1062, 1213, 1205];

        for ($cur = $e, $depth = 0; $cur !== null && $depth < 5; $cur = $cur->getPrevious(), $depth++) {
            $code = $cur->getCode();

            // MySQLi errno, or the (int)-cast SQLSTATE of PDO for the two
            // states that map unambiguously (40001 = deadlock/serialization).
            if (\in_array($code, $errnos, true) || $code === 40001) {
                return true;
            }

            $message = (string) $cur->getMessage();

            // PDO: "23000, 1062, Duplicate entry ..." / "HY000, 1205, Lock wait ..."
            // PDO exception text: "SQLSTATE[23000]: ...: 1062 Duplicate entry ..."
            if (preg_match('/(?:^|[\s,:\]])(1062|1213|1205)(?:[\s,:]|$)/', $message) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * One attempt at the locked read-then-write sequence used by saveNote().
     * Split out so saveNote() can retry it on a transient InnoDB error from
     * the concurrent-first-insert race (see saveNote() for details).
     *
     * @param   \Joomla\Database\DatabaseInterface  $db              The database driver.
     * @param   string                              $type            'shared' or 'private'.
     * @param   integer                             $ownerId         0 for shared, user id for private.
     * @param   integer                             $userId          Current user id (for modified_by).
     * @param   integer                             $clientRevision  Revision the client last loaded.
     * @param   string                              $stored          Note text as it will be stored (already encrypted if applicable).
     * @param   boolean                             $encrypt         Whether $stored is encrypted.
     * @param   string                              $plain           The note text as typed (for the "unchanged" check of the history).
     * @param   boolean                             $forceArchive    Archive the replaced state regardless of the burst rule.
     *
     * @return  array
     *
     * @since   1.2.2
     */
    private function attemptSaveNote($db, string $type, int $ownerId, int $userId, int $clientRevision, string $stored, bool $encrypt, string $plain = '', bool $forceArchive = false): array
    {
        $now = (new \DateTime('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        $db->transactionStart();

        try {
            // Lock the row (if it exists) for the duration of the transaction
            // so a concurrent save has to wait here instead of racing us.
            //
            // NOTE: we deliberately do NOT use ->bind() + (string) cast here.
            // DatabaseDriver::setQuery() re-wraps a plain string in a brand
            // new, empty query object, which silently drops any previously
            // bound parameters - the literal text ":ownerId" would then be
            // sent to MySQL as-is and fail with a syntax error on every
            // single save. $ownerId is always an internally-derived integer
            // (self::SHARED_USER_ID or the current user's id), never raw
            // user input, so interpolating it directly is safe here.
            $query = $db->getQuery(true)
                ->select($db->quoteName(['id', 'revision', 'note', 'encrypted', 'modified', 'modified_by']))
                ->from($db->quoteName('#__fgadminnotes'))
                ->where($db->quoteName('user_id') . ' = ' . (int) $ownerId);

            $db->setQuery(((string) $query) . ' FOR UPDATE');
            $row = $db->loadObject();

            if ($row === null) {
                // First save ever for this owner: the client can only be
                // in sync with "nothing exists yet", i.e. revision 0.
                if ($clientRevision !== 0) {
                    $db->transactionRollback();

                    return $this->conflictResponse($type, null);
                }

                $insert = (object) [
                    'user_id'     => $ownerId,
                    'note'        => $stored,
                    'encrypted'   => $encrypt ? 1 : 0,
                    'revision'    => 1,
                    'modified'    => $now,
                    'modified_by' => $userId,
                ];

                $db->insertObject('#__fgadminnotes', $insert);
                $newRevision = 1;
            } else {
                if ((int) $row->revision !== $clientRevision) {
                    $db->transactionRollback();

                    return $this->conflictResponse($type, $row, $ownerId);
                }

                $newRevision = (int) $row->revision + 1;

                if ($this->getHistoryLimit() > 0) {
                    $this->archiveVersion($db, $ownerId, $row, $userId, $plain, $forceArchive, $now);
                }

                $update = (object) [
                    'id'          => $row->id,
                    'note'        => $stored,
                    'encrypted'   => $encrypt ? 1 : 0,
                    'revision'    => $newRevision,
                    'modified'    => $now,
                    'modified_by' => $userId,
                ];

                $db->updateObject('#__fgadminnotes', $update, 'id');
            }

            $db->transactionCommit();
        } catch (\Throwable $e) {
            $db->transactionRollback();
            throw $e;
        }

        return [
            'type'       => $type,
            'saved'      => true,
            'conflict'   => false,
            'revision'   => $newRevision,
            'modified'   => $this->formatModifiedForClient($now),
            'modifiedBy' => $this->getApplication()->getIdentity()->name,
        ];
    }

    /**
     * Number of versions kept per note (`history_versions`); 0 = history off.
     *
     * @return  integer
     *
     * @since   1.13.0
     */
    private function getHistoryLimit(): int
    {
        return max(0, min(self::HISTORY_MAX_VERSIONS, (int) $this->params->get('history_versions', 20)));
    }

    /**
     * Archive the state a save is about to replace (called inside the save
     * transaction, with the note row already locked).
     *
     * The stored text is copied as it is - same ciphertext, same `encrypted`
     * flag - because a version belongs to the same owner as the note and is
     * therefore readable with the same per-owner key; nothing is decrypted
     * or encrypted again here except for the "is this really a change?"
     * check.
     *
     * Best effort: a problem with the history must never make saving the
     * note itself fail, so errors are logged and swallowed - except a
     * transient InnoDB error (deadlock...), which has already aborted the
     * transaction and must reach saveNote()'s retry logic.
     *
     * @param   \Joomla\Database\DatabaseInterface  $db       The database driver.
     * @param   integer                             $ownerId  0 = shared, else the user id.
     * @param   object                              $row      The locked note row being replaced.
     * @param   integer                             $editorId The user saving now.
     * @param   string                              $newPlain The text being saved.
     * @param   boolean                             $force    Archive regardless of the burst rule.
     * @param   string                              $now      UTC "Y-m-d H:i:s".
     *
     * @return  void
     *
     * @since   1.13.0
     */
    private function archiveVersion($db, int $ownerId, object $row, int $editorId, string $newPlain, bool $force, string $now): void
    {
        try {
            $old = (string) $row->note;

            // An empty note is not worth a version.
            if ($old === '') {
                return;
            }

            if (!$force && (int) $row->modified_by === $editorId) {
                $query = $db->getQuery(true)
                    ->select($db->quoteName('archived'))
                    ->from($db->quoteName('#__fgadminnotes_revisions'))
                    ->where($db->quoteName('user_id') . ' = ' . $ownerId)
                    ->order($db->quoteName('id') . ' DESC');

                $latest = $db->setQuery($query, 0, 1)->loadResult();

                // Same author, and a version was archived a moment ago: this
                // state is just a step of the same editing burst.
                if ($latest !== null && (strtotime($now . ' UTC') - strtotime($latest . ' UTC')) < self::HISTORY_GAP_SECONDS) {
                    return;
                }
            }

            $oldPlain = $old;

            if ((int) $row->encrypted === 1) {
                try {
                    $oldPlain = $this->decrypt($old, $ownerId);
                } catch (NoteDecryptionException $e) {
                    // Unreadable now - still worth keeping as-is: it may become
                    // readable again once the secret is fixed (or rotated).
                    $oldPlain = null;
                }
            }

            if ($oldPlain === '' || $oldPlain === $newPlain) {
                return;
            }

            // insertObject() takes the object by reference: it needs a variable.
            $version = (object) [
                'user_id'     => $ownerId,
                'note'        => $old,
                'encrypted'   => (int) $row->encrypted,
                'modified'    => $row->modified,
                'modified_by' => (int) $row->modified_by,
                'archived'    => $now,
            ];

            $db->insertObject('#__fgadminnotes_revisions', $version);

            $this->pruneHistory($db, $ownerId);
        } catch (\Throwable $e) {
            if (self::isTransientDbError($e)) {
                throw $e;
            }

            $this->logUnexpectedError($e);
        }
    }

    /**
     * Drop the oldest versions of one note beyond the configured count and
     * the total-size ceiling. The newest version is always kept.
     *
     * @param   \Joomla\Database\DatabaseInterface  $db       The database driver.
     * @param   integer                             $ownerId  0 = shared, else the user id.
     *
     * @return  void
     *
     * @since   1.13.0
     */
    private function pruneHistory($db, int $ownerId): void
    {
        $limit = $this->getHistoryLimit();

        $query = $db->getQuery(true)
            ->select([$db->quoteName('id'), 'LENGTH(' . $db->quoteName('note') . ') AS ' . $db->quoteName('len')])
            ->from($db->quoteName('#__fgadminnotes_revisions'))
            ->where($db->quoteName('user_id') . ' = ' . $ownerId)
            ->order($db->quoteName('id') . ' DESC');

        $drop  = [];
        $bytes = 0;

        foreach ($db->setQuery($query)->loadObjectList() as $i => $version) {
            $bytes += (int) $version->len;

            if ($i >= $limit || ($i > 0 && $bytes > self::HISTORY_MAX_BYTES)) {
                $drop[] = (int) $version->id;
            }
        }

        if ($drop !== []) {
            $db->setQuery(
                'DELETE FROM ' . $db->quoteName('#__fgadminnotes_revisions')
                . ' WHERE ' . $db->quoteName('user_id') . ' = ' . $ownerId
                . ' AND ' . $db->quoteName('id') . ' IN (' . implode(',', $drop) . ')'
            )->execute();
        }
    }

    /**
     * Resolve and authorise the owner of the history a request is about.
     * Shared history needs the same right as overwriting the shared note
     * (a view-only user gets no history), private history is the caller's.
     *
     * @return  array{0: string, 1: integer}  [type, owner id]
     *
     * @since   1.13.0
     */
    private function historyOwner(): array
    {
        $app  = $this->getApplication();
        $type = $app->getInput()->getCmd('type', '');

        if ($this->getHistoryLimit() < 1) {
            throw new \RuntimeException(Text::_('PLG_SYSTEM_FGADMINNOTES_ERROR_INVALID_TASK'), 400);
        }

        if ($type === 'private') {
            if ((int) $this->params->get('show_private', 1) !== 1) {
                throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
            }

            return ['private', (int) $app->getIdentity()->id];
        }

        if ($type === 'shared') {
            if ((int) $this->params->get('show_shared', 1) !== 1 || !$this->canEditShared($app->getIdentity())) {
                throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
            }

            return ['shared', self::SHARED_USER_ID];
        }

        throw new \RuntimeException(Text::_('PLG_SYSTEM_FGADMINNOTES_ERROR_INVALID_TYPE'), 400);
    }

    /**
     * The history list of one note, newest first: who/when, size and a short
     * preview of every version (the full text is fetched on restore).
     *
     * @return  array
     *
     * @since   1.13.0
     */
    private function listHistory(): array
    {
        [$type, $ownerId] = $this->historyOwner();

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['id', 'note', 'encrypted', 'modified', 'modified_by']))
            ->from($db->quoteName('#__fgadminnotes_revisions'))
            ->where($db->quoteName('user_id') . ' = ' . $ownerId)
            ->order($db->quoteName('id') . ' DESC');

        $names    = [];
        $versions = [];

        foreach ($db->setQuery($query, 0, $this->getHistoryLimit())->loadObjectList() as $row) {
            $by = (int) $row->modified_by;

            if (!\array_key_exists($by, $names)) {
                $names[$by] = $this->resolveUserName($by);
            }

            $entry = [
                'id'           => (int) $row->id,
                'modified'     => $this->formatModifiedForClient($row->modified),
                'modifiedBy'   => $names[$by],
                'bytes'        => 0,
                'preview'      => '',
                'decryptError' => false,
            ];

            try {
                $plain = (int) $row->encrypted === 1 ? $this->decrypt((string) $row->note, $ownerId) : (string) $row->note;

                $entry['bytes']   = \strlen($plain);
                $entry['preview'] = mb_substr($plain, 0, self::HISTORY_PREVIEW_CHARS, 'UTF-8');
            } catch (NoteDecryptionException $e) {
                $entry['decryptError'] = true;
            }

            $versions[] = $entry;
        }

        return ['type' => $type, 'versions' => $versions];
    }

    /**
     * The full text of one version, for "restore".
     *
     * @return  array
     *
     * @since   1.13.0
     */
    private function historyText(): array
    {
        [$type, $ownerId] = $this->historyOwner();

        $id    = $this->getApplication()->getInput()->post->getInt('id', 0);
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['note', 'encrypted']))
            ->from($db->quoteName('#__fgadminnotes_revisions'))
            ->where($db->quoteName('user_id') . ' = ' . $ownerId)
            ->where($db->quoteName('id') . ' = ' . $id);

        $row = $db->setQuery($query)->loadObject();

        if ($row === null) {
            throw new \RuntimeException(Text::_('PLG_SYSTEM_FGADMINNOTES_ERROR_HISTORY_NOT_FOUND'), 400);
        }

        try {
            $plain = (int) $row->encrypted === 1 ? $this->decrypt((string) $row->note, $ownerId) : (string) $row->note;
        } catch (NoteDecryptionException $e) {
            throw new \RuntimeException(Text::_('PLG_SYSTEM_FGADMINNOTES_ERROR_HISTORY_UNREADABLE'), 400);
        }

        return ['type' => $type, 'id' => $id, 'note' => $plain];
    }

    /**
     * Delete one version (`id`) or all versions (`all=1`) of a note - e.g.
     * to get a pasted secret out of the history as well.
     *
     * @return  array
     *
     * @since   1.13.0
     */
    private function deleteHistory(): array
    {
        [$type, $ownerId] = $this->historyOwner();

        $app   = $this->getApplication();
        $input = $app->getInput();

        $this->checkRateLimit((int) $app->getIdentity()->id);

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->delete($db->quoteName('#__fgadminnotes_revisions'))
            ->where($db->quoteName('user_id') . ' = ' . $ownerId);

        if ($input->post->getInt('all', 0) !== 1) {
            $query->where($db->quoteName('id') . ' = ' . $input->post->getInt('id', 0));
        }

        $db->setQuery($query)->execute();

        return ['type' => $type, 'deleted' => (int) $db->getAffectedRows()];
    }

    /**
     * Build a conflict response for saveNote(): tells the client the row
     * changed under it and hands back the current server state (decrypted)
     * so the UI can offer "load current version" / "overwrite anyway".
     *
     * If the server's current note fails to decrypt, `serverDecryptError` is
     * set instead of a (possibly misleading, empty-looking) `serverNote` -
     * the client must disable "load current version" in that case, since
     * there's nothing valid to load, while "overwrite anyway" remains a
     * legitimate, explicit user choice.
     *
     * @param   string       $type     'shared' or 'private'.
     * @param   object|null  $row      Current row (id, revision, note, encrypted, modified, modified_by), or null if none exists yet.
     * @param   integer      $ownerId  Owner id, needed to decrypt $row->note.
     *
     * @return  array
     *
     * @since   1.0.0
     */
    private function conflictResponse(string $type, ?object $row, int $ownerId = 0): array
    {
        if ($row === null) {
            return [
                'type'               => $type,
                'saved'              => false,
                'conflict'           => true,
                'serverNote'         => '',
                'serverRevision'     => 0,
                'serverModified'     => null,
                'serverModifiedBy'   => null,
                'serverDecryptError' => false,
            ];
        }

        $serverNote         = (string) $row->note;
        $serverDecryptError = false;

        if ((int) $row->encrypted === 1) {
            try {
                $serverNote = $this->decrypt($serverNote, $ownerId);
            } catch (NoteDecryptionException $e) {
                $serverNote         = '';
                $serverDecryptError = true;
            }
        }

        return [
            'type'               => $type,
            'saved'              => false,
            'conflict'           => true,
            'serverNote'         => $serverNote,
            'serverRevision'     => (int) $row->revision,
            'serverModified'     => $this->formatModifiedForClient($row->modified),
            'serverModifiedBy'   => $this->resolveUserName((int) $row->modified_by),
            'serverDecryptError' => $serverDecryptError,
        ];
    }

    /**
     * Resolve a user id to a display name, for the "last modified by ..."
     * info line. Returns null for id 0 (no one has saved this note yet) or
     * if the user record no longer exists (e.g. the account was deleted
     * since - the note itself is still perfectly readable, there's just no
     * name left to show for who last touched it).
     *
     * @param   integer  $userId  The `modified_by` user id from a note row.
     *
     * @return  string|null
     *
     * @since   1.3.4
     */
    private function resolveUserName(int $userId): ?string
    {
        if ($userId <= 0) {
            return null;
        }

        $db = $this->getDatabase();

        $query = $db->getQuery(true)
            ->select($db->quoteName('name'))
            ->from($db->quoteName('#__users'))
            ->where($db->quoteName('id') . ' = :userId')
            ->bind(':userId', $userId, ParameterType::INTEGER);

        $name = $db->setQuery($query)->loadResult();

        return $name !== null ? (string) $name : null;
    }

    /**
     * Format a stored `modified` timestamp for the client. The column is
     * always written as UTC (see attemptSaveNote()'s $now), but a plain
     * "Y-m-d H:i:s" string on its own doesn't say so - JavaScript's Date
     * parser would otherwise guess the browser's local time instead. This
     * marks it explicitly as UTC so the client can format it correctly in
     * whatever timezone the admin is actually in.
     *
     * @param   string|null  $mysqlDateTime  Raw value from the `modified` column, or null.
     *
     * @return  string|null  ISO 8601 UTC string (e.g. "2026-09-03T10:15:00Z"), or null.
     *
     * @since   1.3.4
     */
    private function formatModifiedForClient(?string $mysqlDateTime): ?string
    {
        if ($mysqlDateTime === null) {
            return null;
        }

        return str_replace(' ', 'T', $mysqlDateTime) . 'Z';
    }

    /**
     * Read a note row. If it's encrypted and fails to decrypt (corrupted
     * data, tampering, or the site secret changed since it was saved), this
     * returns `decryptError: true` and `note: null` instead of an empty
     * string - the caller must never treat those the same, or a genuinely
     * undecryptable note could be silently destroyed by the next save.
     *
     * @param   integer  $ownerId  0 for the shared note, user id for a private note.
     *
     * @return  array
     *
     * @since   1.0.0
     */
    private function readNote(int $ownerId): array
    {
        $db = $this->getDatabase();

        $query = $db->getQuery(true)
            ->select($db->quoteName(['note', 'encrypted', 'revision', 'modified', 'modified_by']))
            ->from($db->quoteName('#__fgadminnotes'))
            ->where($db->quoteName('user_id') . ' = :ownerId')
            ->bind(':ownerId', $ownerId, ParameterType::INTEGER);

        $row = $db->setQuery($query)->loadObject();

        if ($row === null) {
            return ['note' => '', 'revision' => 0, 'modified' => null, 'modifiedBy' => null, 'decryptError' => false];
        }

        $note      = (string) $row->note;
        $modified  = $this->formatModifiedForClient($row->modified);
        $modifiedBy = $this->resolveUserName((int) $row->modified_by);

        if ((int) $row->encrypted === 1) {
            try {
                $note = $this->decrypt($note, $ownerId);
            } catch (NoteDecryptionException $e) {
                return [
                    'note'         => null,
                    'revision'     => (int) $row->revision,
                    'modified'     => $modified,
                    'modifiedBy'   => $modifiedBy,
                    'decryptError' => true,
                ];
            }
        }

        return [
            'note'         => $note,
            'revision'     => (int) $row->revision,
            'modified'     => $modified,
            'modifiedBy'   => $modifiedBy,
            'decryptError' => false,
        ];
    }

    /**
     * Build the cipher for the current site secret, or for an explicitly
     * supplied one - the latter only ever by rotateEncryptionKey(), to read
     * a note under its OLD secret.
     *
     * @param   string|null  $secretOverride  Use this secret instead of the site's current one.
     *
     * @return  NoteCipher
     *
     * @since   1.7.0
     */
    private function cipher(?string $secretOverride = null): NoteCipher
    {
        return new NoteCipher($secretOverride ?? $this->currentSecret());
    }

    /**
     * The secret notes are encrypted under right now.
     *
     * Lookup order: the FGADMINNOTES_SECRET constant (e.g. in defines.php),
     * then the FGADMINNOTES_KEY environment variable, then the site's
     * `secret` from configuration.php. The first two let an admin change the
     * Joomla secret (security incident, forced logout of all sessions)
     * without making every note unreadable.
     *
     * @return  string
     *
     * @since   1.7.3
     */
    private function currentSecret(): string
    {
        return match ($this->keySource()) {
            'constant'    => (string) \constant('FGADMINNOTES_SECRET'),
            'environment' => (string) \getenv('FGADMINNOTES_KEY'),
            default       => (string) $this->getApplication()->get('secret'),
        };
    }

    /**
     * Where the current encryption secret comes from: 'constant',
     * 'environment' or 'configuration' (the Joomla site secret). Never
     * returns the secret itself.
     *
     * @return  string
     *
     * @since   1.7.3
     */
    public function keySource(): string
    {
        if (\defined('FGADMINNOTES_SECRET') && \is_string(\constant('FGADMINNOTES_SECRET')) && \constant('FGADMINNOTES_SECRET') !== '') {
            return 'constant';
        }

        $env = \getenv('FGADMINNOTES_KEY');

        if (\is_string($env) && $env !== '') {
            return 'environment';
        }

        return 'configuration';
    }

    /**
     * @param   string       $plain          Plain text note.
     * @param   integer      $ownerId        Owner id used for key derivation.
     * @param   string|null  $secretOverride  See cipher().
     *
     * @return  string
     *
     * @since   1.0.0
     */
    private function encrypt(string $plain, int $ownerId, ?string $secretOverride = null): string
    {
        return $this->cipher($secretOverride)->encrypt($plain, $ownerId);
    }

    /**
     * @param   string       $payload        Stored payload (any supported format).
     * @param   integer      $ownerId        Owner id used for key derivation.
     * @param   string|null  $secretOverride  See cipher().
     *
     * @return  string
     *
     * @throws  NoteDecryptionException
     *
     * @since   1.0.0
     */
    private function decrypt(string $payload, int $ownerId, ?string $secretOverride = null): string
    {
        return $this->cipher($secretOverride)->decrypt($payload, $ownerId);
    }

    /**
     * Whether the plugin should act in the current request.
     *
     * @param   boolean  $checkComponent  Also check the excluded components list.
     *
     * @return  boolean
     *
     * @since   1.0.0
     */
    private function isAllowed(bool $checkComponent = true): bool
    {
        $app = $this->getApplication();

        // This plugin only supports MySQL/MariaDB (see README) - the schema
        // (AUTO_INCREMENT, ENGINE=InnoDB, unsigned int) and install SQL are
        // MySQL-specific and were never ported to PostgreSQL or any other
        // driver. On an unsupported driver, #__fgadminnotes was never
        // created (install.mysql.sql only registers for driver="mysql"), so
        // failing here cleanly (button/modal never render at all) is far
        // better than letting every load/save attempt fail on a confusing
        // "table doesn't exist" SQL error instead.
        if ($this->getDatabase()->getServerType() !== 'mysql') {
            return false;
        }

        if (!$app->isClient('administrator')) {
            return false;
        }

        $user = $app->getIdentity();

        if ($user === null || $user->guest) {
            return false;
        }

        $input  = $app->getInput();
        $option = $input->getCmd('option', '');

        // Never on the login page or inside component-only views (modals/iframes)
        if ($option === 'com_login' || $input->getCmd('tmpl') === 'component') {
            return false;
        }

        if ($checkComponent && $option !== '') {
            $excluded = array_filter(array_map('trim', explode(',', (string) $this->params->get('exclude_components', ''))));

            if (\in_array($option, $excluded, true)) {
                return false;
            }
        }

        // Optional user group restriction
        $allowedGroups = (array) $this->params->get('usergroups', []);
        $allowedGroups = array_filter(array_map('intval', $allowedGroups));

        if ($allowedGroups !== [] && array_intersect($allowedGroups, $user->getAuthorisedGroups()) === []) {
            return false;
        }

        return true;
    }

    /**
     * Whether the given user may EDIT (save over) the shared note, as
     * distinct from merely being allowed to view it.
     *
     * The `usergroups` parameter (checked in isAllowed()) gates access to
     * the whole plugin - anyone it allows can currently read the shared
     * note. This is a deliberately separate check so a site can, for
     * example, let a broader "editors" group read the shared note while
     * only a smaller "admins" group can overwrite it.
     *
     * If `shared_edit_usergroups` is left empty, this inherits the general
     * `usergroups` list - existing sites that haven't configured the new
     * field keep exactly their current behaviour.
     *
     * @param   \Joomla\CMS\User\User|null  $user  The user to check; defaults to the current identity.
     *
     * @return  boolean
     *
     * @since   1.2.4
     */
    private function canEditShared($user = null): bool
    {
        $user ??= $this->getApplication()->getIdentity();

        if ($user === null || $user->guest) {
            return false;
        }

        $editGroups = (array) $this->params->get('shared_edit_usergroups', []);
        $editGroups = array_filter(array_map('intval', $editGroups));

        if ($editGroups === []) {
            // Not configured - inherit the general access list so behaviour
            // is unchanged for anyone who hasn't set this up.
            $editGroups = (array) $this->params->get('usergroups', []);
            $editGroups = array_filter(array_map('intval', $editGroups));
        }

        // An empty list here (both fields left at their defaults) means "no
        // group restriction" for viewing, and that same permissive default
        // carries over to editing.
        if ($editGroups === []) {
            return true;
        }

        return array_intersect($editGroups, $user->getAuthorisedGroups()) !== [];
    }

    /**
     * Markdown formatting toolbar for one editable note. Only rendered when
     * the Markdown option is on; the JS wraps/prefixes the selection (the
     * buttons never do anything server-side). A WAI-ARIA toolbar: one Tab
     * stop, arrow keys move between the buttons.
     *
     * @param   string  $type  'shared' or 'private'.
     *
     * @return  string
     *
     * @since   1.10.0
     */
    private function getFormatToolbarMarkup(string $type): string
    {
        if ((int) $this->params->get('markdown_preview', 1) !== 1) {
            return '';
        }

        $items = [
            'bold'    => ['fa-bold', 'PLG_SYSTEM_FGADMINNOTES_FMT_BOLD'],
            'italic'  => ['fa-italic', 'PLG_SYSTEM_FGADMINNOTES_FMT_ITALIC'],
            'code'    => ['fa-code', 'PLG_SYSTEM_FGADMINNOTES_FMT_CODE'],
            'link'    => ['fa-link', 'PLG_SYSTEM_FGADMINNOTES_FMT_LINK'],
            'heading' => ['fa-heading', 'PLG_SYSTEM_FGADMINNOTES_FMT_HEADING'],
            'ul'      => ['fa-list-ul', 'PLG_SYSTEM_FGADMINNOTES_FMT_UL'],
            'ol'      => ['fa-list-ol', 'PLG_SYSTEM_FGADMINNOTES_FMT_OL'],
            'task'    => ['fa-list-check', 'PLG_SYSTEM_FGADMINNOTES_FMT_TASK'],
            'quote'   => ['fa-quote-right', 'PLG_SYSTEM_FGADMINNOTES_FMT_QUOTE'],
        ];

        $html = '<div class="fgan-format-toolbar" role="toolbar" data-fgan-fmt-toolbar="' . $type . '" '
            . 'aria-controls="fgan-note-' . $type . '" aria-label="' . Text::_('PLG_SYSTEM_FGADMINNOTES_FMT_TOOLBAR', true) . '">';
        $first = true;

        foreach ($items as $kind => [$icon, $label]) {
            $text = Text::_($label, true);
            $html .= '<button type="button" class="btn btn-outline-secondary btn-sm fgan-fmt" data-fgan-fmt="' . $kind . '" '
                . 'tabindex="' . ($first ? '0' : '-1') . '" title="' . $text . '" aria-label="' . $text . '">'
                . '<span class="fa-solid ' . $icon . '" aria-hidden="true"></span></button>';
            $first = false;
        }

        return $html . '</div>';
    }

    /**
     * Size counter for one panel footer. Purely client-side: the JS fills
     * it from the textarea.
     *
     * @param   string  $type  'shared' or 'private'.
     *
     * @return  string
     *
     * @since   1.9.0
     */
    private function getSizeCounterMarkup(string $type): string
    {
        return '<span class="fgan-size" data-fgan-size="' . $type . '"></span>';
    }

    /**
     * The row above a note: formatting toolbar on the left (editable notes
     * only), Preview and "Download .md" on the right. Everything that works
     * with the note's content lives here; the footer keeps only the size
     * counter, the status and the save buttons.
     *
     * @param   string   $type      'shared' or 'private'.
     * @param   boolean  $editable  Whether the formatting toolbar applies.
     *
     * @return  string
     *
     * @since   1.10.2
     */
    private function getEditorBarMarkup(string $type, bool $editable): string
    {
        return '<div class="fgan-editor-bar">'
            . ($editable ? $this->getFormatToolbarMarkup($type) : '')
            . '<div class="fgan-editor-actions">'
            . $this->getPreviewToggleMarkup($type)
            . '<button type="button" class="btn btn-outline-secondary btn-sm fgan-export" data-fgan-export="' . $type . '" disabled>'
            . '<span class="fa-solid fa-download" aria-hidden="true"></span> '
            . Text::_('PLG_SYSTEM_FGADMINNOTES_EXPORT_BUTTON') . '</button>'
            . '</div></div>';
    }

    /**
     * The "Preview" toggle button for a note panel's footer - only rendered
     * at all when the markdown_preview setting is enabled (its absence from
     * the markup is the signal, same pattern as canEditShared()'s Save
     * buttons). Rendering is entirely client-side (see fgadminnotes.js) -
     * the stored note is always the raw source text; nothing here changes
     * what gets saved.
     *
     * @param   string  $type  'shared' or 'private'.
     *
     * @return  string
     *
     * @since   1.4.0
     */
    private function getPreviewToggleMarkup(string $type): string
    {
        if ((int) $this->params->get('markdown_preview', 1) !== 1) {
            return '';
        }

        return '<button type="button" class="btn btn-outline-secondary btn-sm fgan-preview-toggle" '
            . 'data-fgan-preview-toggle="' . $type . '" aria-pressed="false" aria-controls="fgan-note-' . $type . '">'
            . Text::_('PLG_SYSTEM_FGADMINNOTES_PREVIEW_TOGGLE') . '</button>';
    }

    /**
     * The (initially hidden) container the rendered Markdown preview is
     * written into - sits alongside the textarea, JS shows one and hides
     * the other when the toggle button is used. Always rendered (even when
     * the setting is off, in which case it simply never becomes reachable,
     * since the button that would reveal it doesn't exist either) so the
     * markup shape doesn't depend on config in more than one place.
     *
     * @param   string  $type  'shared' or 'private'.
     *
     * @return  string
     *
     * @since   1.4.0
     */
    private function getPreviewContainerMarkup(string $type): string
    {
        return '<div class="fgan-preview" data-fgan-preview="' . $type . '" role="region" '
            . 'aria-label="' . Text::_('PLG_SYSTEM_FGADMINNOTES_PREVIEW_REGION_LABEL', true) . '" hidden></div>';
    }

    /**
     * Hidden banner shown when the stored note fails to decrypt (corrupted
     * data, tampering, or the site secret changed). The field stays
     * read-only and the save buttons stay disabled - controlled entirely
     * from JS - until the user explicitly acknowledges via the button here,
     * so a decrypt failure can never be silently saved over as "empty".
     *
     * @param   string   $type      'shared' or 'private'.
     * @param   boolean  $editable  Whether the current user may edit this field - if false, the
     *                              "unlock editing anyway" button is omitted, since there would be
     *                              nothing for them to save even after acknowledging.
     *
     * @return  string
     *
     * @since   1.2.3
     */
    private function getDecryptErrorMarkup(string $type, bool $editable = true): string
    {
        $ack = $editable
            ? '<button type="button" class="btn btn-warning btn-sm" data-fgan-decrypt-ack="' . $type . '">'
                . Text::_('PLG_SYSTEM_FGADMINNOTES_DECRYPT_ERROR_ACK') . '</button>'
            : '';

        return '<div class="fgan-decrypt-error" data-fgan-decrypt-error="' . $type . '" hidden>'
            . '<p class="fgan-decrypt-error-message">' . Text::_('PLG_SYSTEM_FGADMINNOTES_DECRYPT_ERROR_MESSAGE') . '</p>'
            . $ack
            . '</div>';
    }

    /**
     * Hidden conflict-resolution banner shown when a save is rejected
     * because the row changed under the user (see saveNote()). Contains a
     * read-only preview of the current server text plus two resolution
     * buttons; toggled visible/hidden entirely from JS.
     *
     * @param   string  $type  'shared' or 'private'.
     *
     * @return  string
     *
     * @since   1.2.0
     */
    private function getConflictMarkup(string $type): string
    {
        return '<div class="fgan-conflict" data-fgan-conflict="' . $type . '" hidden>'
            . '<p class="fgan-conflict-message">' . Text::_('PLG_SYSTEM_FGADMINNOTES_CONFLICT_MESSAGE') . '</p>'
            . '<details class="fgan-conflict-preview">'
            . '<summary>' . Text::_('PLG_SYSTEM_FGADMINNOTES_CONFLICT_PREVIEW') . '</summary>'
            . '<textarea class="fgan-textarea fgan-conflict-server" data-fgan-conflict-server="' . $type . '" rows="6" readonly aria-label="' . Text::_('PLG_SYSTEM_FGADMINNOTES_CONFLICT_SERVER_TEXTAREA_LABEL', true) . '"></textarea>'
            . '<p class="fgan-meta" data-fgan-conflict-meta="' . $type . '" hidden></p>'
            . '<p class="fgan-conflict-server-decrypt-error" data-fgan-conflict-server-decrypt-error="' . $type . '" hidden>'
            . Text::_('PLG_SYSTEM_FGADMINNOTES_CONFLICT_SERVER_DECRYPT_ERROR') . '</p>'
            . '</details>'
            . '<div class="fgan-conflict-actions">'
            . '<button type="button" class="btn btn-secondary btn-sm" data-fgan-conflict-resolve="reload" data-fgan-conflict-type="' . $type . '">'
            . Text::_('PLG_SYSTEM_FGADMINNOTES_CONFLICT_RELOAD') . '</button>'
            . '<button type="button" class="btn btn-warning btn-sm" data-fgan-conflict-resolve="overwrite" data-fgan-conflict-type="' . $type . '">'
            . Text::_('PLG_SYSTEM_FGADMINNOTES_CONFLICT_OVERWRITE') . '</button>'
            . '</div></div>';
    }


    /**
     * The collapsible "Previous versions" list of a note; its entries are
     * filled in by the client when it is opened. Empty when history is off.
     *
     * @param   string  $type  'shared' or 'private'.
     *
     * @return  string
     *
     * @since   1.13.0
     */
    private function getHistoryMarkup(string $type): string
    {
        if ($this->getHistoryLimit() < 1) {
            return '';
        }

        return '<details class="fgan-history" data-fgan-history="' . $type . '">'
            . '<summary>' . Text::_('PLG_SYSTEM_FGADMINNOTES_HISTORY_SUMMARY') . '</summary>'
            . '<div class="fgan-history-body">'
            . '<p class="fgan-history-info" data-fgan-history-info role="status" aria-live="polite"></p>'
            . '<ul class="fgan-history-list" data-fgan-history-list></ul>'
            . '<button type="button" class="btn btn-outline-danger btn-sm fgan-history-clear" data-fgan-history-clear="' . $type . '" hidden>'
            . Text::_('PLG_SYSTEM_FGADMINNOTES_HISTORY_DELETE_ALL') . '</button>'
            . '</div></details>';
    }

    /**
     * The "key rotation" maintenance panel - only rendered for a Super
     * User, since it touches every encrypted row using a secret typed
     * directly into the request. Collapsed by default (a <details>
     * element) so it doesn't clutter the everyday note-taking UI for the
     * common case where nobody needs it.
     *
     * @return  string
     *
     * @since   1.6.0
     */
    private function getKeyRotationMarkup(): string
    {
        $user = $this->getApplication()->getIdentity();

        if ($user === null || !$user->authorise('core.admin')) {
            return '';
        }

        return '<details class="fgan-rotate">'
            . '<summary>' . Text::_('PLG_SYSTEM_FGADMINNOTES_ROTATE_SUMMARY') . '</summary>'
            . '<p class="fgan-rotate-intro">' . Text::_('PLG_SYSTEM_FGADMINNOTES_ROTATE_INTRO') . '</p>'
            . '<label for="fgan-rotate-secret">' . Text::_('PLG_SYSTEM_FGADMINNOTES_ROTATE_OLD_SECRET_LABEL') . '</label>'
            . '<input type="password" id="fgan-rotate-secret" data-fgan-rotate-secret autocomplete="new-password" data-1p-ignore data-lpignore="true" data-bwignore="true" data-form-type="other" spellcheck="false">'
            . '<div class="fgan-rotate-actions">'
            . '<button type="button" class="btn btn-warning btn-sm" data-fgan-rotate-trigger>'
            . Text::_('PLG_SYSTEM_FGADMINNOTES_ROTATE_BUTTON') . '</button>'
            . '</div>'
            . '<p class="fgan-rotate-result" data-fgan-rotate-result role="status" aria-live="polite" hidden></p>'
            . '</details>';
    }

    /**
     * Build the trigger button and modal markup.
     *
     * @return  string
     *
     * @since   1.0.0
     */
    private function getMarkup(): string
    {
        $style = (string) $this->params->get('button_style', 'full');
        $label = trim((string) $this->params->get('button_label', ''));

        if ($label === '') {
            $label = Text::_('PLG_SYSTEM_FGADMINNOTES_BUTTON_DEFAULT_LABEL');
        }

        $labelHtml = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');

        // Icon CSS class - Joomla IcoMoon (icon-*) or Font Awesome (fa-solid fa-*)
        $iconClass = trim((string) $this->params->get('button_icon', 'icon-pencil-alt'));

        if ($iconClass === '') {
            $iconClass = 'icon-pencil-alt';
        }

        // Allow only sane CSS class characters
        $iconClass = preg_replace('/[^a-zA-Z0-9_\- ]/', '', $iconClass);
        $iconHtml  = htmlspecialchars($iconClass, ENT_QUOTES, 'UTF-8');

        // Native Atum header item structure: header-item-icon + header-item-text
        $iconPart = '<div class="header-item-icon fgan-btn-icon">'
            . '<span class="' . $iconHtml . '" aria-hidden="true"></span></div>';
        $textPart = '<div class="header-item-text fgan-btn-text">' . $labelHtml . '</div>';

        switch ($style) {
            case 'icon':
                $buttonInner = $iconPart . '<span class="visually-hidden">' . $labelHtml . '</span>';
                break;

            case 'text':
                $buttonInner = $textPart;
                break;

            case 'full':
            default:
                $buttonInner = $iconPart . $textPart;
                break;
        }

        $showShared    = (int) $this->params->get('show_shared', 1) === 1;
        $showPrivate   = (int) $this->params->get('show_private', 1) === 1;
        $canEditShared = $this->canEditShared();

        $tabs   = '';
        $panels = '';

        if ($showShared) {
            $tabs .= '<button type="button" id="fgan-tab-shared" class="fgan-tab active" data-fgan-tab="shared" '
                . 'role="tab" aria-selected="true" aria-controls="fgan-panel-shared" tabindex="0">'
                . Text::_('PLG_SYSTEM_FGADMINNOTES_TAB_SHARED') . '</button>';

            if ($canEditShared) {
                $footer = '<div class="fgan-panel-footer">'
                    . $this->getSizeCounterMarkup('shared')
                    . '<span class="fgan-status" data-fgan-status="shared" role="status" aria-live="polite"></span>'
                    . '<button type="button" class="btn btn-secondary btn-sm" data-fgan-save="shared">'
                    . Text::_('JTOOLBAR_APPLY') . '</button>'
                    . '<button type="button" class="btn btn-primary btn-sm" data-fgan-save="shared" data-fgan-close-after="1">'
                    . Text::_('JTOOLBAR_SAVE') . '</button>'
                    . '</div>';
                $textareaAttrs = '';
            } else {
                // View-only: no Save controls at all (their absence is the
                // real UX signal), textarea stays permanently read-only, and
                // a short notice explains why. The server enforces this
                // independently in saveNote() regardless of what's rendered
                // here - this is a UX nicety, not the security boundary.
                // The Preview toggle still applies here - it's arguably most
                // useful for a read-only viewer, letting them see the
                // formatted note instead of raw Markdown syntax.
                $footer = '<div class="fgan-panel-footer fgan-panel-footer-view-only">'
                    . $this->getSizeCounterMarkup('shared')
                    . '<span class="fgan-status" data-fgan-status="shared" role="status" aria-live="polite"></span>'
                    . '<p class="fgan-view-only-notice">' . Text::_('PLG_SYSTEM_FGADMINNOTES_SHARED_VIEW_ONLY') . '</p>'
                    . '</div>';
                $textareaAttrs = ' readonly data-fgan-view-only="1"';
            }

            $panels .= '<div class="fgan-panel active" data-fgan-panel="shared" '
                . 'id="fgan-panel-shared" role="tabpanel" aria-labelledby="fgan-tab-shared" tabindex="0">'
                . $this->getDecryptErrorMarkup('shared', $canEditShared)
                . $this->getConflictMarkup('shared')
                . '<label for="fgan-note-shared" class="visually-hidden">' . Text::_('PLG_SYSTEM_FGADMINNOTES_TAB_SHARED') . '</label>'
                . $this->getEditorBarMarkup('shared', $canEditShared)
                . '<textarea id="fgan-note-shared" class="fgan-textarea" data-fgan-note="shared" rows="10" placeholder="'
                . Text::_('PLG_SYSTEM_FGADMINNOTES_PLACEHOLDER_SHARED', true) . '"' . $textareaAttrs . '></textarea>'
                . $this->getPreviewContainerMarkup('shared')
                . '<p class="fgan-meta" data-fgan-meta="shared" hidden></p>'
                . $footer
                . ($canEditShared ? $this->getHistoryMarkup('shared') : '')
                . '</div>';
        }

        if ($showPrivate) {
            $active       = $showShared ? '' : ' active';
            $selected     = $showShared ? 'false' : 'true';
            $tabIndexAttr = $showShared ? '-1' : '0';

            $tabs .= '<button type="button" id="fgan-tab-private" class="fgan-tab' . $active . '" data-fgan-tab="private" '
                . 'role="tab" aria-selected="' . $selected . '" aria-controls="fgan-panel-private" tabindex="' . $tabIndexAttr . '">'
                . Text::_('PLG_SYSTEM_FGADMINNOTES_TAB_PRIVATE') . '</button>';
            $panels .= '<div class="fgan-panel' . $active . '" data-fgan-panel="private" '
                . 'id="fgan-panel-private" role="tabpanel" aria-labelledby="fgan-tab-private" tabindex="0">'
                . $this->getDecryptErrorMarkup('private')
                . $this->getConflictMarkup('private')
                . '<label for="fgan-note-private" class="visually-hidden">' . Text::_('PLG_SYSTEM_FGADMINNOTES_TAB_PRIVATE') . '</label>'
                . $this->getEditorBarMarkup('private', true)
                . '<textarea id="fgan-note-private" class="fgan-textarea" data-fgan-note="private" rows="10" placeholder="'
                . Text::_('PLG_SYSTEM_FGADMINNOTES_PLACEHOLDER_PRIVATE', true) . '"></textarea>'
                . $this->getPreviewContainerMarkup('private')
                . '<p class="fgan-meta" data-fgan-meta="private" hidden></p>'
                . '<div class="fgan-panel-footer">'
                . $this->getSizeCounterMarkup('private')
                . '<span class="fgan-status" data-fgan-status="private" role="status" aria-live="polite"></span>'
                . '<button type="button" class="btn btn-secondary btn-sm" data-fgan-save="private">'
                . Text::_('JTOOLBAR_APPLY') . '</button>'
                . '<button type="button" class="btn btn-primary btn-sm" data-fgan-save="private" data-fgan-close-after="1">'
                . Text::_('JTOOLBAR_SAVE') . '</button>'
                . '</div>'
                . $this->getHistoryMarkup('private')
                . '</div>';
        }

        if ($tabs === '') {
            return '';
        }

        return '
<button type="button" id="fgan-trigger" class="fgan-trigger fgan-style-' . htmlspecialchars($style, ENT_QUOTES, 'UTF-8') . '"
        aria-haspopup="dialog" aria-controls="fgan-modal" aria-expanded="false" title="' . $labelHtml . '">' . $buttonInner
            . '<span class="fgan-dot" aria-hidden="true" hidden></span>'
            . '<span class="fgan-dot-text visually-hidden" hidden>' . Text::_('PLG_SYSTEM_FGADMINNOTES_DOT_TEXT') . '</span></button>
<div id="fgan-overlay" class="fgan-overlay" hidden></div>
<div id="fgan-modal" class="fgan-modal" role="dialog" aria-modal="true" aria-labelledby="fgan-modal-title" hidden>
    <div class="fgan-modal-header">
        <h2 id="fgan-modal-title">' . $labelHtml . '</h2>
        <button type="button" class="fgan-close" data-fgan-close aria-label="' . Text::_('JLIB_HTML_BEHAVIOR_CLOSE', true) . '">&times;</button>
    </div>
    <div class="fgan-tabs" role="tablist">' . $tabs . '</div>
    <div class="fgan-body">' . $panels . '</div>' . $this->getKeyRotationMarkup() . '
</div>';
    }
}
