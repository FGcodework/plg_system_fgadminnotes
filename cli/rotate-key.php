#!/usr/bin/env php
<?php

/**
 * @package     FG.Plugin
 * @subpackage  System.Fgadminnotes
 *
 * @copyright   (C) 2026 Fero
 * @license     GNU General Public License version 2 or later
 */

/**
 * Standalone CLI key-rotation utility for plg_system_fgadminnotes.
 *
 * Run this AFTER the site's `secret` in configuration.php has been changed
 * (or right before changing it, if you'd rather rotate first), if existing
 * encrypted notes need to stay readable. It bootstraps Joomla the same way
 * Joomla's own cli/joomla.php does, then re-encrypts every note under the
 * CURRENT secret, reading each one first with the OLD secret you supply -
 * see rotateEncryptionKey() in Fgadminnotes.php for exactly how that works
 * and what "dual-key" means here.
 *
 * Usage (run from anywhere; the Joomla root is located automatically from
 * this script's own path, four levels up):
 *
 *   php plugins/system/fgadminnotes/cli/rotate-key.php
 *       -> prompts for the old secret interactively, with input hidden
 *          where the terminal supports it (recommended - avoids the value
 *          ever landing in shell history or a process listing).
 *
 *   php plugins/system/fgadminnotes/cli/rotate-key.php --old-secret="..."
 *       -> non-interactive, for scripted use. Less safe: the value can end
 *          up in your shell history and is briefly visible to anyone who
 *          runs `ps aux` on the server while this is executing.
 *
 * The old secret is used only for the duration of this one run. It is
 * never written to disk, logged, or stored anywhere by this script or by
 * rotateEncryptionKey() itself.
 */

// We are a valid entry point.
const _JEXEC = 1;

const ROTATE_MINIMUM_PHP = '8.3.0';

if (\version_compare(PHP_VERSION, ROTATE_MINIMUM_PHP, '<')) {
    fwrite(STDERR, 'This script needs PHP ' . ROTATE_MINIMUM_PHP . ' or newer at the command line; ');
    fwrite(STDERR, 'the CLI PHP running this is version ' . PHP_VERSION . '.' . PHP_EOL);
    exit(1);
}

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, 'This script must be run from the command line (got SAPI: ' . PHP_SAPI . ').' . PHP_EOL);
    exit(1);
}

// This file lives at <joomla-root>/plugins/system/fgadminnotes/cli/rotate-key.php,
// so the Joomla root is four directories up from here.
$jRoot = \dirname(__DIR__, 4);

if (\file_exists($jRoot . '/defines.php')) {
    require_once $jRoot . '/defines.php';
}

if (!\defined('_JDEFINES')) {
    \define('JPATH_BASE', $jRoot);

    if (!\is_file(JPATH_BASE . '/includes/defines.php')) {
        fwrite(STDERR, 'Could not locate the Joomla installation from this script\'s own path.' . PHP_EOL);
        fwrite(STDERR, 'Expected to find it at: ' . $jRoot . PHP_EOL);
        fwrite(STDERR, 'This script must stay at <joomla-root>/plugins/system/fgadminnotes/cli/rotate-key.php.' . PHP_EOL);
        exit(1);
    }

    require_once JPATH_BASE . '/includes/defines.php';
}

require_once JPATH_BASE . '/includes/framework.php';

// Boot the DI container, exactly as cli/joomla.php does, so
// Factory::getApplication() (which the plugin's own deriveKey() calls to
// read the CURRENT site secret) resolves correctly in this bare CLI
// context - without this, it would have no "current application" bound at
// all, since this script isn't going through a normal web entry point.
$container = \Joomla\CMS\Factory::getContainer();

$container->alias('session', 'session.cli')
    ->alias('JSession', 'session.cli')
    ->alias(\Joomla\CMS\Session\Session::class, 'session.cli')
    ->alias(\Joomla\Session\Session::class, 'session.cli')
    ->alias(\Joomla\Session\SessionInterface::class, 'session.cli');

$app                               = $container->get(\Joomla\Console\Application::class);
\Joomla\CMS\Factory::$application  = $app;

// Deliberately NOT calling $app->execute() - that would hand control to
// Joomla's own console command dispatcher, which is not what this script
// wants. We only needed a working Application instance bound as "current".

// The plugin's namespace (FG\Plugin\System\Fgadminnotes) is normally
// autoloadable via Joomla's extension namespace map, which a full
// ConsoleApplication::execute() call would have built - since we skip
// that, load the two class files directly instead.
require_once \dirname(__DIR__) . '/src/Extension/NoteDecryptionException.php';
require_once \dirname(__DIR__) . '/src/Extension/NoteCipher.php';
require_once \dirname(__DIR__) . '/src/Extension/Fgadminnotes.php';

use FG\Plugin\System\Fgadminnotes\Extension\Fgadminnotes;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\Dispatcher;

$pluginConfig = PluginHelper::getPlugin('system', 'fgadminnotes');

if (!$pluginConfig) {
    fwrite(STDERR, "The 'System - FG Admin Notes' plugin does not appear to be installed." . PHP_EOL);
    exit(1);
}

$plugin = new Fgadminnotes(new Dispatcher(), (array) $pluginConfig);
$plugin->setApplication($app);
$plugin->setDatabase($container->get(DatabaseInterface::class));
$plugin->setCacheControllerFactory($container->get(CacheControllerFactoryInterface::class));

// --- Parse --old-secret=... if given; otherwise prompt interactively ---

$oldSecret = null;

foreach ($argv as $arg) {
    if (\str_starts_with($arg, '--old-secret=')) {
        $oldSecret = \substr($arg, \strlen('--old-secret='));
    }

    if ($arg === '--help' || $arg === '-h') {
        echo 'Usage: php ' . $argv[0] . ' [--old-secret="..."]' . PHP_EOL;
        echo 'Re-encrypts every fgadminnotes row under the CURRENT site secret,' . PHP_EOL;
        echo 'reading each one first with the OLD secret (prompted for if not' . PHP_EOL;
        echo 'given via --old-secret).' . PHP_EOL;
        exit(0);
    }
}

if ($oldSecret === null) {
    echo 'Old site secret (input hidden if your terminal supports it): ';

    // A `stty`-based hidden prompt only works on a real Unix-like TTY;
    // silently fall back to a plain (visible) prompt anywhere it doesn't
    // (Windows, a non-interactive shell, etc.) rather than failing outright.
    // shell_exec may be listed in disable_functions, and STDIN may not be a
    // terminal (pipe, cron, CI) - check both before touching stty.
    $sttyAvailable = \function_exists('shell_exec')
        && !\in_array('shell_exec', \array_map('trim', \explode(',', (string) \ini_get('disable_functions'))), true)
        && \function_exists('stream_isatty')
        && @\stream_isatty(STDIN)
        && PHP_OS_FAMILY !== 'Windows';

    if ($sttyAvailable) {
        // The hidden read is done by a child shell whose `trap` restores the
        // terminal echo on EXIT/INT/TERM/HUP. Doing `stty -echo` ... `stty echo`
        // from PHP itself is not enough: Ctrl+C kills PHP without running
        // shutdown functions (and a pcntl handler is not served while PHP sits
        // in a blocking read), leaving the user's terminal with echo off.
        // The secret travels through the child's stdout, never its argv.
        $oldSecret = \trim((string) \shell_exec(
            'sh -c ' . \escapeshellarg('trap "stty echo" EXIT INT TERM HUP; stty -echo; IFS= read -r s; printf "%s" "$s"')
        ));
        echo PHP_EOL;
    } else {
        $oldSecret = \trim((string) \fgets(STDIN));
    }
} else {
    fwrite(STDERR, 'Warning: --old-secret was passed as a command-line argument - it may be ');
    fwrite(STDERR, 'visible in this shell\'s history and briefly to other processes on this ');
    fwrite(STDERR, 'server. Prefer running without it (you\'ll be prompted) when possible.' . PHP_EOL);
}

if ($oldSecret === '') {
    fwrite(STDERR, 'No old secret given - nothing to do.' . PHP_EOL);
    exit(1);
}

echo 'Re-encrypting notes...' . PHP_EOL;

echo 'Re-encrypting under the key from: ' . [
    'constant'      => 'the FGADMINNOTES_SECRET constant',
    'environment'   => 'the FGADMINNOTES_KEY environment variable',
    'configuration' => "the site secret in configuration.php",
][$plugin->keySource()] . PHP_EOL
    . '(This must be the same key source the web back-end uses - see the README.)' . PHP_EOL;

$result = $plugin->rotateEncryptionKey($oldSecret);

// The secret has done its job - let it go out of scope; nothing in this
// script or in rotateEncryptionKey() ever persists it anywhere.
unset($oldSecret);

echo PHP_EOL;
echo 'Migrated: ' . $result['migrated'] . PHP_EOL;
echo 'Skipped:  ' . $result['skipped'] . ' (already on the current secret, wrong old secret given, or corrupted)' . PHP_EOL;
echo 'Failed:   ' . $result['failed'] . PHP_EOL;

if ($result['notes']) {
    echo PHP_EOL . 'Details:' . PHP_EOL;

    foreach ($result['notes'] as $note) {
        echo '  - ' . $note . PHP_EOL;
    }
}

// Exit codes for deployment scripts: 0 = ok, 1 = failure (incl. rolled back),
// 2 = nothing could be migrated although encrypted rows exist (typically a
// wrong old secret) - must not look like success.
if ($result['failed'] > 0) {
    exit(1);
}

if ($result['migrated'] === 0 && $result['skipped'] > 0) {
    fwrite(STDERR, 'No row could be decrypted with the supplied old secret - is it the right one?' . PHP_EOL);
    exit(2);
}

exit(0);
