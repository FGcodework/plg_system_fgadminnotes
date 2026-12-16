<?php

/**
 * Unit tests for NoteCipher - run with:  phpunit   (from the plugin folder)
 * No Joomla installation is needed.
 */

namespace FG\Plugin\System\Fgadminnotes\Tests;

use FG\Plugin\System\Fgadminnotes\Extension\NoteCipher;
use FG\Plugin\System\Fgadminnotes\Extension\NoteDecryptionException;
use PHPUnit\Framework\TestCase;

final class NoteCipherTest extends TestCase
{
    private const SECRET = 'site-secret-ABC';

    /**
     * Payloads captured from the real v1.6.2 plugin ("fgan:v1") and built to
     * the documented layouts ("qan:v1", unprefixed pre-1.2.8 "legacy-v0").
     * If a refactoring ever stops these decrypting, existing notes on real
     * sites would become unreadable - so this is the most important test.
     *
     * @return array<string, array{string, string, int, string}>
     */
    public static function goldenPayloads(): array
    {
        $rows = json_decode((string) file_get_contents(__DIR__ . '/fixtures/golden-payloads.json'), true, 512, JSON_THROW_ON_ERROR);
        $out  = [];

        foreach ($rows as $i => $row) {
            $out[sprintf('#%02d %s owner=%d plain=%dB', $i, $row['format'], $row['owner'], \strlen($row['plain']))]
                = [$row['payload'], $row['secret'], $row['owner'], $row['plain']];
        }

        return $out;
    }

    /**
     * @dataProvider goldenPayloads
     */
    public function testDecryptsPayloadsOfEveryHistoricalFormat(string $payload, string $secret, int $owner, string $expected): void
    {
        self::assertSame($expected, (new NoteCipher($secret))->decrypt($payload, $owner));
    }

    public function testFixturesCoverAllThreeFormats(): void
    {
        $formats = array_unique(array_column(
            json_decode((string) file_get_contents(__DIR__ . '/fixtures/golden-payloads.json'), true),
            'format'
        ));
        sort($formats);

        self::assertSame(['fgan:v1', 'legacy-v0', 'qan:v1'], $formats);
    }

    public function testRoundTripSharedAndPrivateWithUnicode(): void
    {
        $cipher = new NoteCipher(self::SECRET);
        $text   = "Ľščťž ýáíé — emoji 🙂\n**md** `code_x`";

        foreach ([NoteCipher::SHARED_OWNER_ID, 1, 4242] as $owner) {
            self::assertSame($text, $cipher->decrypt($cipher->encrypt($text, $owner), $owner));
        }
    }

    public function testEmptyStringRoundTrips(): void
    {
        $cipher = new NoteCipher(self::SECRET);

        self::assertSame('', $cipher->decrypt($cipher->encrypt('', 3), 3));
    }

    public function testWritesCurrentFormatWithRandomIv(): void
    {
        $cipher = new NoteCipher(self::SECRET);
        $a      = $cipher->encrypt('same text', 1);
        $b      = $cipher->encrypt('same text', 1);

        self::assertStringStartsWith('fgan:v1:', $a);
        self::assertNotSame($a, $b, 'a fresh IV must be used for every encryption');
        // IV(16) + MAC(32) + at least one AES block(16)
        self::assertGreaterThanOrEqual(64, \strlen((string) base64_decode(substr($a, 8), true)));
    }

    public function testSmallestValidPayloadIsExactly64BytesAndStillDecrypts(): void
    {
        $cipher  = new NoteCipher(self::SECRET);
        $payload = $cipher->encrypt('', 1);

        // IV 16 + MAC 32 + one padding block 16: the lower bound hasValidLength() enforces.
        self::assertSame(64, \strlen((string) base64_decode(substr($payload, 8), true)));
        self::assertSame('', $cipher->decrypt($payload, 1));
    }

    public function testWrongSecretFails(): void
    {
        $payload = (new NoteCipher(self::SECRET))->encrypt('x', 1);

        $this->expectException(NoteDecryptionException::class);
        (new NoteCipher('another-secret'))->decrypt($payload, 1);
    }

    public function testWrongOwnerFails(): void
    {
        $cipher  = new NoteCipher(self::SECRET);
        $payload = $cipher->encrypt('x', 1);

        $this->expectException(NoteDecryptionException::class);
        $cipher->decrypt($payload, 2);
    }

    public function testSharedAndPrivateKeysAreIsolated(): void
    {
        $cipher  = new NoteCipher(self::SECRET);
        $payload = $cipher->encrypt('x', NoteCipher::SHARED_OWNER_ID);

        $this->expectException(NoteDecryptionException::class);
        $cipher->decrypt($payload, 1);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function tamperPositions(): array
    {
        return ['IV' => [0], 'MAC' => [20], 'ciphertext' => [50]];
    }

    /**
     * @dataProvider tamperPositions
     */
    public function testAnyFlippedByteIsDetected(int $position): void
    {
        $cipher  = new NoteCipher(self::SECRET);
        $payload = $cipher->encrypt('some note', 1);
        $raw     = (string) base64_decode(substr($payload, 8), true);
        $raw[$position] = \chr(\ord($raw[$position]) ^ 0x01);

        $this->expectException(NoteDecryptionException::class);
        $cipher->decrypt('fgan:v1:' . base64_encode($raw), 1);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedPayloads(): array
    {
        return [
            'not base64 at all'      => ['fgan:v1:%%%not-base64%%%'],
            'truncated (<48 bytes)'  => ['fgan:v1:' . base64_encode(str_repeat('a', 40))],
            'unknown version'        => ['fgan:v9:' . base64_encode(str_repeat('a', 64))],
            'missing version colon'  => ['fgan:v1'],
            'empty payload'          => [''],
            'legacy, truncated'      => [base64_encode('short')],
            'legacy, not base64'     => ['%%%'],
            'qan prefix, truncated'  => ['qan:v1:' . base64_encode('short')],
            // 48 bytes = IV + MAC with no ciphertext block at all
            'v1, header only (48 B)'            => ['fgan:v1:' . base64_encode(str_repeat('a', 48))],
            'v1, ciphertext not multiple of 16' => ['fgan:v1:' . base64_encode(str_repeat('a', 65))],
            'v1, 79 bytes'                      => ['fgan:v1:' . base64_encode(str_repeat('a', 79))],
            'qan:v1, header only (48 B)'        => ['qan:v1:' . base64_encode(str_repeat('a', 48))],
            'legacy, header only (48 B)'        => [base64_encode(str_repeat('a', 48))],
            'legacy, not multiple of 16'        => [base64_encode(str_repeat('a', 70))],
        ];
    }

    /**
     * @dataProvider malformedPayloads
     */
    public function testMalformedPayloadThrowsInsteadOfReturningEmpty(string $payload): void
    {
        $this->expectException(NoteDecryptionException::class);
        (new NoteCipher(self::SECRET))->decrypt($payload, 1);
    }

    public function testEmptySecretIsRefusedForBothDirections(): void
    {
        $cipher = new NoteCipher('');

        try {
            $cipher->encrypt('x', 1);
            self::fail('encrypt() must refuse an empty secret');
        } catch (\RuntimeException $e) {
            self::assertSame(500, $e->getCode());
        }

        $this->expectException(\RuntimeException::class);
        $cipher->decrypt((new NoteCipher(self::SECRET))->encrypt('x', 1), 1);
    }
}
