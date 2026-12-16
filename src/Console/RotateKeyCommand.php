<?php

/**
 * @package     FG.Plugin
 * @subpackage  System.Fgadminnotes
 *
 * @copyright   (C) 2026 Fero
 * @license     GNU General Public License version 2 or later
 */

namespace FG\Plugin\System\Fgadminnotes\Console;

use FG\Plugin\System\Fgadminnotes\Extension\Fgadminnotes;
use Joomla\Console\Command\AbstractCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * `php cli/joomla.php fgadminnotes:rotate-key`
 *
 * Re-encrypts every note under the CURRENT encryption key, reading each one
 * first with the OLD secret you supply. Run it after the key changed (the
 * Joomla `secret`, or FGADMINNOTES_SECRET / FGADMINNOTES_KEY). The old secret
 * is used for this one run only and is never stored.
 *
 * Exit codes: 0 success, 1 failure (whole run rolled back), 2 nothing could be
 * decrypted with the supplied old secret.
 *
 * @since  1.8.0
 */
class RotateKeyCommand extends AbstractCommand
{
    /**
     * @var    string
     * @since  1.8.0
     */
    protected static $defaultName = 'fgadminnotes:rotate-key';

    /**
     * @param   Fgadminnotes  $plugin  The plugin instance (it owns the database and the key lookup).
     *
     * @since   1.8.0
     */
    public function __construct(private readonly Fgadminnotes $plugin)
    {
        parent::__construct();
    }

    /**
     * @return  void
     *
     * @since   1.8.0
     */
    protected function configure(): void
    {
        $this->setDescription('Re-encrypt FG Admin Notes under the current key, reading them with the OLD secret');
        $this->setHelp(
            "Re-encrypts every note under the CURRENT key, reading each one first with the OLD secret.\n"
            . "The old secret is asked for with hidden input. It can also be piped on stdin, or passed with\n"
            . "--old-secret (which may end up in your shell history).\n\n"
            . "Exit codes: 0 success, 1 failure (rolled back), 2 nothing could be decrypted with the old secret."
        );
        $this->addOption('old-secret', null, InputOption::VALUE_REQUIRED, 'The secret the notes are currently encrypted under');
    }

    /**
     * @param   InputInterface   $input   Input.
     * @param   OutputInterface  $output  Output.
     *
     * @return  integer
     *
     * @since   1.8.0
     */
    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $io        = new SymfonyStyle($input, $output);
        $oldSecret = $input->getOption('old-secret');

        if ($oldSecret !== null) {
            $io->warning('--old-secret was passed on the command line - it may be visible in process lists and shell history.');
        } elseif ($input->isInteractive()) {
            $oldSecret = $this->promptHidden($io);
        } else {
            $oldSecret = \trim((string) \fgets(\STDIN));
        }

        $oldSecret = (string) $oldSecret;

        if ($oldSecret === '') {
            $io->error('No old secret given - nothing to do.');

            return 1;
        }

        $io->writeln('Re-encrypting under the key from: ' . [
            'constant'      => 'the FGADMINNOTES_SECRET constant',
            'environment'   => 'the FGADMINNOTES_KEY environment variable',
            'configuration' => 'the site secret in configuration.php',
        ][$this->plugin->keySource()]);
        $io->writeln('(This must be the same key source the web back-end uses - see the README.)');

        $result = $this->plugin->rotateEncryptionKey($oldSecret);

        // Nothing in this command or in rotateEncryptionKey() persists it.
        unset($oldSecret);

        $io->newLine();
        $io->writeln('Migrated: ' . $result['migrated']);
        $io->writeln('Skipped:  ' . $result['skipped'] . ' (already on the current key, wrong old secret given, or corrupted)');
        $io->writeln('Versions: ' . $result['versionsMigrated'] . ' migrated, ' . $result['versionsSkipped'] . ' skipped (previous versions of the notes)');
        $io->writeln('Failed:   ' . $result['failed']);

        if ($result['notes']) {
            $io->newLine();
            $io->writeln('Details:');

            foreach ($result['notes'] as $note) {
                $io->writeln('  - ' . $note);
            }
        }

        if ($result['failed'] > 0) {
            $io->error('The run failed and was rolled back; no note was changed.');

            return 1;
        }

        if (($result['migrated'] + $result['versionsMigrated']) === 0 && ($result['skipped'] + $result['versionsSkipped']) > 0) {
            $io->error('No row could be decrypted with the supplied old secret - is it the right one?');

            return 2;
        }

        $io->success('Done.');

        return 0;
    }

    /**
     * Ask for the old secret without echoing it.
     *
     * On a Unix-like TTY the hidden read is done by a child shell whose `trap`
     * restores the terminal echo on EXIT/INT/TERM/HUP. Doing `stty -echo` /
     * `stty echo` from PHP itself is not enough: Ctrl+C kills PHP without
     * running shutdown functions (and a pcntl handler is not served while PHP
     * sits in a blocking read), which would leave the user's terminal with echo
     * off - and pcntl is often unavailable on shared hosting anyway. The secret
     * travels through the child's stdout, never its argv. On Windows the
     * Symfony helper (bundled hiddeninput.exe) is used; anywhere else the input
     * is read visibly, with a notice.
     *
     * @param   SymfonyStyle  $io  Console style.
     *
     * @return  string
     *
     * @since   1.8.0
     */
    private function promptHidden(SymfonyStyle $io): string
    {
        $shellExecUsable = \function_exists('shell_exec')
            && !\in_array('shell_exec', \array_map('trim', \explode(',', (string) \ini_get('disable_functions'))), true);

        if (\PHP_OS_FAMILY === 'Windows') {
            return (string) $io->askHidden('Old secret (input hidden)');
        }

        if ($shellExecUsable && \function_exists('stream_isatty') && @\stream_isatty(\STDIN)) {
            $io->write('Old secret (input hidden): ');

            $secret = \trim((string) \shell_exec(
                'sh -c ' . \escapeshellarg('trap "stty echo" EXIT INT TERM HUP; stty -echo; IFS= read -r s; printf "%s" "$s"')
            ));

            $io->newLine();

            return $secret;
        }

        $io->warning('Cannot hide the input in this environment (no TTY or shell_exec disabled) - it will be visible.');
        $io->write('Old secret: ');

        return \trim((string) \fgets(\STDIN));
    }
}
