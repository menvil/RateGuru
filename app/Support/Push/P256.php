<?php

namespace App\Support\Push;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use SensitiveParameter;

/**
 * Keys on the NIST P-256 curve, the only one web push uses, between the
 * forms the parties speak: a browser hands over its public key as the raw
 * uncompressed point (65 bytes, 0x04‖x‖y), VAPID publishes the server's the
 * same way, and openssl takes PEM. Turning a raw point into a key is also
 * its check: openssl refuses a point that is not on the curve.
 *
 * Coordinates and the private scalar come out of openssl as big-endian
 * numbers without leading zeros; each is padded back to its 32 bytes, or
 * about one key in 256 would come out a byte short.
 */
final class P256
{
    public const int POINT_BYTES = 65;

    public const int SCALAR_BYTES = 32;

    /** The DER of a SubjectPublicKeyInfo for a P-256 key, up to the point itself. */
    private const string SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /**
     * A key pair made afresh: the private key as PEM, the public key as its raw point.
     *
     * @return array{private_pem: string, public_raw: string}
     */
    public static function generate(): array
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);

        if ($key === false || ! openssl_pkey_export($key, $pem)) {
            throw new InvalidArgumentException('openssl could not make a P-256 key.');
        }

        return ['private_pem' => (string) $pem, 'public_raw' => self::rawPublicKey($key)];
    }

    /** The public key a raw point stands for; refused when it is not a point on the curve. */
    public static function publicKey(string $point): OpenSSLAsymmetricKey
    {
        if (strlen($point) !== self::POINT_BYTES || $point[0] !== "\x04") {
            throw new InvalidArgumentException('A P-256 public key is a 65-byte uncompressed point.');
        }

        $pem = "-----BEGIN PUBLIC KEY-----\n"
            .chunk_split(base64_encode((string) hex2bin(self::SPKI_PREFIX).$point), 64, "\n")
            ."-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);

        if ($key === false) {
            throw new InvalidArgumentException('The point is not on the P-256 curve.');
        }

        return $key;
    }

    public static function isPublicKey(string $point): bool
    {
        try {
            self::publicKey($point);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public static function privateKey(#[SensitiveParameter] string $pem): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_get_private($pem);

        if ($key === false || (openssl_pkey_get_details($key)['ec']['curve_name'] ?? null) !== 'prime256v1') {
            throw new InvalidArgumentException('Not a P-256 private key.');
        }

        return $key;
    }

    /**
     * A private key from its raw scalar and point, as a SEC1 "EC PRIVATE KEY"
     * PEM: how a key given as bytes — a test vector's — reaches openssl.
     */
    public static function privateKeyPem(#[SensitiveParameter] string $scalar, string $point): string
    {
        if (strlen($scalar) !== self::SCALAR_BYTES || strlen($point) !== self::POINT_BYTES) {
            throw new InvalidArgumentException('A P-256 private key is a 32-byte scalar with its 65-byte point.');
        }

        // ECPrivateKey ::= SEQUENCE { version 1, privateKey OCTET STRING, [0] prime256v1, [1] BIT STRING point }
        $der = "\x30\x77\x02\x01\x01\x04\x20".$scalar
            ."\xa0\x0a\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07"
            ."\xa1\x44\x03\x42\x00".$point;

        return "-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END EC PRIVATE KEY-----\n";
    }

    /** The raw uncompressed point of a key, public or private. */
    public static function rawPublicKey(OpenSSLAsymmetricKey $key): string
    {
        $ec = openssl_pkey_get_details($key)['ec'] ?? null;

        if (! is_array($ec) || ! isset($ec['x'], $ec['y'])) {
            throw new InvalidArgumentException('Not an elliptic-curve key.');
        }

        return "\x04".self::padded((string) $ec['x']).self::padded((string) $ec['y']);
    }

    /** What both sides of an exchange arrive at: the shared secret of one's private key and the other's public key. */
    public static function sharedSecret(OpenSSLAsymmetricKey $private, OpenSSLAsymmetricKey $public): string
    {
        // Two arguments: the length one is deprecated, and P-256 always gives 32 bytes.
        $secret = openssl_pkey_derive($public, $private);

        if ($secret === false || strlen($secret) !== self::SCALAR_BYTES) {
            throw new InvalidArgumentException('openssl could not derive the shared secret.');
        }

        return $secret;
    }

    private static function padded(string $number): string
    {
        return str_pad($number, self::SCALAR_BYTES, "\x00", STR_PAD_LEFT);
    }
}
