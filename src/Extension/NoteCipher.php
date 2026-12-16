<?php

/**
 * @package     FG.Plugin
 * @subpackage  System.Fgadminnotes
 *
 * @copyright   (C) 2026 Fero
 * @license     GNU General Public License version 3 or later
 */

namespace FG\Plugin\System\Fgadminnotes\Extension;

/**
 * Note encryption, extracted from the plugin class in 1.7.0.
 *
 * Deliberately has NO dependency on Joomla (no CMSPlugin, no Factory, no
 * application object): the site secret is handed in through the
 * constructor, so every payload version can be unit-tested with plain
 * PHPUnit (see tests/NoteCipherTest.php). The byte formats are unchanged
 * from 1.6.x - notes encrypted by any earlier version still decrypt, and
 * notes encrypted here are readable by earlier 1.x versions.
 *
 * @since  1.7.0
 */
final class NoteCipher
{
    /**
     * Owner id of the shared note (gets a global master key instead of a
     * per-user one). Must match the plugin's SHARED_USER_ID.
     *
     * @since  1.7.0
     */
    public const SHARED_OWNER_ID = 0;

    /**
     * Prefix marking a note payload as being in the versioned format
     * introduced in 1.2.8. Never appears in a bare-base64 legacy payload -
     * base64's alphabet doesn't include ':', so there's no ambiguity.
     *
     * @since  1.3.7
     */
    private const PAYLOAD_PREFIX = 'fgan:';

    /**
     * The prefix used by encrypt() before the 1.3.7 rebrand-consistency fix
     * (it predates the plugin's own qan- -> fgan- rename in 1.3.1, which
     * deliberately left this crypto-internal tag untouched at the time).
     * Still recognised here on read, so any note already encrypted under it
     * keeps decrypting correctly - encrypt() never writes this prefix again;
     * the next save of such a note transparently upgrades it to the current
     * PAYLOAD_PREFIX.
     *
     * @since  1.3.7
     */
    private const LEGACY_PAYLOAD_PREFIX = 'qan:';

    /**
     * Current payload version this plugin writes. A future format change
     * (e.g. a switch to AES-256-GCM) bumps this to 'v2' and adds a
     * corresponding decryptV2() - decrypt() keeps dispatching older
     * versions (including the pre-1.2.8, unprefixed legacy format) to
     * their own routine, so previously-saved notes never look "corrupted"
     * just because the format moved on.
     *
     * @since  1.2.8
     */
    private const PAYLOAD_VERSION = 'v1';

    /**
     * @param   string  $secret  Site secret the per-owner keys are derived from. An empty
     *                           secret is accepted here but every encrypt()/decrypt() call
     *                           then throws (same behaviour as before the extraction).
     *
     * @since   1.7.0
     */
    public function __construct(private readonly string $secret)
    {
    }

    /**
     * Encrypt a note: AES-256-CBC + HMAC-SHA256 (encrypt-then-MAC), with
     * separate subkeys for encryption and authentication (derived from one
     * master key via HMAC, so a compromise of one purpose's key doesn't
     * directly hand over the other) and a version tag on the payload
     * itself so a future format change is unambiguous to detect on read.
     *
     * Payload layout: "fgan:v1:" + base64( IV[16] . HMAC[32] . ciphertext ).
     *
     * @param   string       $plain          Plain text note.
     * @param   integer      $ownerId        Owner id used for key derivation.
     *
     * @return  string
     *
     * @since   1.0.0
     */
    public function encrypt(string $plain, int $ownerId): string
    {
        $masterKey = $this->deriveKey($ownerId);
        $encKey    = hash_hmac('sha256', 'encryption', $masterKey, true);
        $macKey    = hash_hmac('sha256', 'authentication', $masterKey, true);

        $iv     = random_bytes(16);
        $cipher = openssl_encrypt($plain, 'aes-256-cbc', $encKey, OPENSSL_RAW_DATA, $iv);

        if ($cipher === false) {
            throw new \RuntimeException('Encryption failed', 500);
        }

        $mac = hash_hmac('sha256', $iv . $cipher, $macKey, true);

        return self::PAYLOAD_PREFIX . self::PAYLOAD_VERSION . ':' . base64_encode($iv . $mac . $cipher);
    }

    /**
     * Decrypt a note, dispatching by the payload's version tag.
     *
     * A payload without a recognised "fgan:vN:" (or the older "qan:vN:",
     * see LEGACY_PAYLOAD_PREFIX) prefix is treated as the pre-1.2.8 legacy
     * format (bare base64, one key reused for both AES and HMAC) so notes
     * saved by older versions of this plugin keep working - the next save
     * transparently re-encrypts them in the current versioned format.
     *
     * @param   string       $payload        Payload created by encrypt() (current or legacy format).
     * @param   integer      $ownerId        Owner id used for key derivation.
     *
     * @return  string
     *
     * @throws  NoteDecryptionException  If the payload is malformed, of an
     *                                   unrecognised version, the HMAC
     *                                   doesn't authenticate (wrong key /
     *                                   site secret changed / tampered
     *                                   data), or the cipher itself fails
     *                                   to decode. Callers must NOT treat
     *                                   this the same as an empty note -
     *                                   doing so risks the user unknowingly
     *                                   saving an empty string over
     *                                   still-undecryptable data.
     *
     * @since   1.0.0
     */
    public function decrypt(string $payload, int $ownerId): string
    {
        if (str_starts_with($payload, self::PAYLOAD_PREFIX)) {
            $prefix = self::PAYLOAD_PREFIX;
        } elseif (str_starts_with($payload, self::LEGACY_PAYLOAD_PREFIX)) {
            $prefix = self::LEGACY_PAYLOAD_PREFIX;
        } else {
            return $this->decryptLegacyV0($payload, $ownerId);
        }

        $rest   = substr($payload, \strlen($prefix));
        $sepPos = strpos($rest, ':');

        if ($sepPos === false) {
            throw new NoteDecryptionException('Malformed versioned payload (missing version separator).');
        }

        $version = substr($rest, 0, $sepPos);
        $encoded = substr($rest, $sepPos + 1);

        switch ($version) {
            case 'v1':
                return $this->decryptV1($encoded, $ownerId);

            default:
                throw new NoteDecryptionException(sprintf('Unknown note payload version "%s".', $version));
        }
    }

    /**
     * Structural check on a decoded payload, done before any key derivation
     * or HMAC work: IV(16) + MAC(32) + ciphertext, where AES-256-CBC with
     * PKCS#7 padding always produces at least one 16-byte block (even for an
     * empty note) and always a multiple of 16. Both the current and the
     * legacy layout share this shape.
     *
     * @param   string  $raw  Base64-decoded payload.
     *
     * @return  boolean
     *
     * @since   1.7.2
     */
    private static function hasValidLength(string $raw): bool
    {
        $length = \strlen($raw);

        return $length >= 64 && ($length - 48) % 16 === 0;
    }

    /**
     * Decrypt the current (v1) payload format: separate encryption/
     * authentication subkeys, as written by encrypt().
     *
     * @param   string       $encoded         The base64 portion after the "fgan:v1:" (or legacy "qan:v1:") prefix.
     * @param   integer      $ownerId         Owner id used for key derivation.
     *
     * @return  string
     *
     * @throws  NoteDecryptionException
     *
     * @since   1.2.8
     */
    private function decryptV1(string $encoded, int $ownerId): string
    {
        $raw = base64_decode($encoded, true);

        if ($raw === false || !self::hasValidLength($raw)) {
            throw new NoteDecryptionException('Note payload is malformed or truncated.');
        }

        $masterKey = $this->deriveKey($ownerId);
        $encKey    = hash_hmac('sha256', 'encryption', $masterKey, true);
        $macKey    = hash_hmac('sha256', 'authentication', $masterKey, true);

        $iv     = substr($raw, 0, 16);
        $mac    = substr($raw, 16, 32);
        $cipher = substr($raw, 48);

        if (!hash_equals(hash_hmac('sha256', $iv . $cipher, $macKey, true), $mac)) {
            throw new NoteDecryptionException('Note HMAC does not authenticate (wrong key or tampered data).');
        }

        $plain = openssl_decrypt($cipher, 'aes-256-cbc', $encKey, OPENSSL_RAW_DATA, $iv);

        if ($plain === false) {
            throw new NoteDecryptionException('openssl_decrypt() failed.');
        }

        return $plain;
    }

    /**
     * Decrypt the pre-1.2.8 legacy payload format: no version prefix, and
     * the SAME key reused for both AES and HMAC. Read-only compatibility
     * shim - encrypt() never writes this format again; the next save of
     * a note read via this path silently upgrades it to v1.
     *
     * @param   string       $payload         Bare base64 payload (no "fgan:vN:"/"qan:vN:" prefix).
     * @param   integer      $ownerId         Owner id used for key derivation.
     *
     * @return  string
     *
     * @throws  NoteDecryptionException
     *
     * @since   1.2.8
     */
    private function decryptLegacyV0(string $payload, int $ownerId): string
    {
        $raw = base64_decode($payload, true);

        if ($raw === false || !self::hasValidLength($raw)) {
            throw new NoteDecryptionException('Note payload is malformed or truncated.');
        }

        $key    = $this->deriveKey($ownerId);
        $iv     = substr($raw, 0, 16);
        $mac    = substr($raw, 16, 32);
        $cipher = substr($raw, 48);

        if (!hash_equals(hash_hmac('sha256', $iv . $cipher, $key, true), $mac)) {
            throw new NoteDecryptionException('Note HMAC does not authenticate (wrong key or tampered data).');
        }

        $plain = openssl_decrypt($cipher, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);

        if ($plain === false) {
            throw new NoteDecryptionException('openssl_decrypt() failed.');
        }

        return $plain;
    }

    /**
     * Derive the per-owner MASTER key from the Joomla site secret.
     * Private notes get a per-user master key, the shared note a global
     * one. This key is never used directly for AES or HMAC - encrypt()/
     * decryptV1() derive two separate subkeys from it (one per purpose) via
     * a further HMAC step, so encryption and authentication never share a
     * key. decryptLegacyV0() is the one exception: it reuses this master
     * key directly for both, matching the pre-1.2.8 format it reads.
     *
     * @param   integer      $ownerId         Owner id (0 = shared).
     *
     * @return  string
     *
     * @since   1.0.0
     */
    private function deriveKey(int $ownerId): string
    {
        $secret = $this->secret;

        if ($secret === '') {
            throw new \RuntimeException('Missing site secret', 500);
        }

        $context = $ownerId === self::SHARED_OWNER_ID
            ? 'fgadminnotes-shared'
            : 'fgadminnotes-user-' . $ownerId;

        return hash_hmac('sha256', $context, $secret, true);
    }
}
