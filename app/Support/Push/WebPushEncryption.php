<?php

namespace App\Support\Push;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use SensitiveParameter;

/**
 * The body of a push message, encrypted for one browser as RFC 8291 says
 * (Message Encryption for Web Push), in the aes128gcm content coding of
 * RFC 8188: only the browser that made the subscription can read it, and
 * the push service that carries it sees ciphertext.
 *
 * For each message the server makes a key pair of its own, agrees a secret
 * with the browser's public key, mixes in the subscription's authentication
 * secret, and derives the key and nonce that seal the text as a single
 * record. The body is the header — salt, record size, the server's public
 * key — and that record.
 *
 * Pure apart from the randomness of the key pair and salt, which a test
 * passes in to check the RFC's own example byte for byte.
 */
final class WebPushEncryption
{
    /** The record size the header announces; one record holds the whole message. */
    public const int RECORD_SIZE = 4096;

    /**
     * The longest text a push may carry: RFC 8291 §4 has push services take a
     * body of 4096 bytes, of which the header takes 86 (salt 16, record size 4,
     * key length 1, key 65), the tag 16 and the padding delimiter 1.
     */
    public const int MAX_PLAINTEXT = 4096 - 86 - 16 - 1;

    public const int AUTH_SECRET_BYTES = 16;

    private const int SALT_BYTES = 16;

    /**
     * @param  string  $plaintext  what the service worker reads
     * @param  string  $browserKey  the subscription's p256dh, as its raw point
     * @param  string  $authSecret  the subscription's auth secret, 16 bytes
     * @param  OpenSSLAsymmetricKey|null  $serverKey  the server's one-off key pair; made afresh when none is given
     * @param  string|null  $salt  16 random bytes; made afresh when none is given
     */
    public static function encrypt(string $plaintext, string $browserKey, #[SensitiveParameter] string $authSecret, ?OpenSSLAsymmetricKey $serverKey = null, ?string $salt = null): string
    {
        if (strlen($plaintext) > self::MAX_PLAINTEXT) {
            throw new InvalidArgumentException('A push message holds at most '.self::MAX_PLAINTEXT.' bytes.');
        }

        if (strlen($authSecret) !== self::AUTH_SECRET_BYTES) {
            throw new InvalidArgumentException('A subscription\'s auth secret is 16 bytes.');
        }

        $salt ??= random_bytes(self::SALT_BYTES);

        if (strlen($salt) !== self::SALT_BYTES) {
            throw new InvalidArgumentException('The salt is 16 bytes.');
        }

        $serverKey ??= P256::privateKey(P256::generate()['private_pem']);
        $serverPublic = P256::rawPublicKey($serverKey);
        $shared = P256::sharedSecret($serverKey, P256::publicKey($browserKey));

        // RFC 8291 §3.4: the input keying material, then RFC 8188 §2.2–2.3: the content key and nonce from it and the salt.
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\x00".$browserKey.$serverPublic, $authSecret);
        $key = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt);

        // The last (and only) record ends with the delimiter 0x02 and no further padding.
        $tag = '';
        $sealed = openssl_encrypt($plaintext."\x02", 'aes-128-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);

        if ($sealed === false) {
            throw new InvalidArgumentException('openssl could not seal the message.');
        }

        return $salt.pack('N', self::RECORD_SIZE).chr(strlen($serverPublic)).$serverPublic.$sealed.$tag;
    }
}
