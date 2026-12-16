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

/**
 * Thrown when a stored note's ciphertext cannot be authenticated/decrypted -
 * e.g. the site `secret` in configuration.php changed, the payload is
 * corrupted, or the database content was tampered with.
 *
 * This is deliberately NOT the same thing as an empty note: readNote() and
 * conflictResponse() catch it and report a distinct "decryptError" state to
 * the client instead of silently returning an empty string, so the UI can
 * refuse to let the field be saved over (which would permanently destroy the
 * undecryptable ciphertext).
 *
 * @since  1.2.3
 */
final class NoteDecryptionException extends \RuntimeException
{
}
