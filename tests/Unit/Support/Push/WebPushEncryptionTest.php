<?php

use App\Support\Push\Base64Url;
use App\Support\Push\P256;
use App\Support\Push\VapidToken;
use App\Support\Push\WebPushEncryption;
use Carbon\CarbonImmutable;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/*
 * A push message sealed for one browser, as RFC 8291 says, and the VAPID
 * token that tells the push service it comes from this site. The RFC's own
 * example (Appendix A) fixes every key and the salt, so the body must come
 * out byte for byte; a key pair made afresh must make a body the browser's
 * side can open.
 */

function rfc8291(): array
{
    return [
        'plaintext' => 'When I grow up, I want to be a watermelon',
        'as_private' => Base64Url::decode('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw'),
        'as_public' => Base64Url::decode('BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8'),
        'ua_private' => Base64Url::decode('q1dXpw3UpT5VOmu_cf_v6ih07Aems3njxI-JWgLcM94'),
        'ua_public' => Base64Url::decode('BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4'),
        'salt' => Base64Url::decode('DGv6ra1nlYgDCS1FRnbzlw'),
        'auth' => Base64Url::decode('BTBZMqHH6r4Tts7J_aSIgg'),
        'body' => 'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN',
    ];
}

/** What the browser does with a body: the inverse of WebPushEncryption::encrypt, from the browser's own keys; null when they can't open it. */
function openPushBody(string $body, string $uaPrivatePem, string $uaPublic, string $auth): ?string
{
    $salt = substr($body, 0, 16);
    $idLength = ord($body[20]);
    $serverPublic = substr($body, 21, $idLength);
    $record = substr($body, 21 + $idLength);

    $shared = P256::sharedSecret(P256::privateKey($uaPrivatePem), P256::publicKey($serverPublic));
    $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\x00".$uaPublic.$serverPublic, $auth);
    $key = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt);
    $plain = openssl_decrypt(substr($record, 0, -16), 'aes-128-gcm', $key, OPENSSL_RAW_DATA, $nonce, substr($record, -16));

    return is_string($plain) && str_ends_with($plain, "\x02") ? substr($plain, 0, -1) : null;
}

it('seals the RFC 8291 example byte for byte', function () {
    $vector = rfc8291();
    $serverKey = P256::privateKey(P256::privateKeyPem($vector['as_private'], $vector['as_public']));

    $body = WebPushEncryption::encrypt($vector['plaintext'], $vector['ua_public'], $vector['auth'], $serverKey, $vector['salt']);

    expect(Base64Url::encode($body))->toBe($vector['body']);
});

it('seals a message with a key pair of its own that only the subscribing browser can open', function () {
    $browser = P256::generate();
    $auth = random_bytes(16);
    $text = json_encode(['title' => 'Mia is waiting for a rematch', 'body' => 'Last time it was 5 : 7.'], JSON_THROW_ON_ERROR);

    $first = WebPushEncryption::encrypt($text, $browser['public_raw'], $auth);
    $second = WebPushEncryption::encrypt($text, $browser['public_raw'], $auth);

    expect(openPushBody($first, $browser['private_pem'], $browser['public_raw'], $auth))->toBe($text)
        ->and($second)->not->toBe($first)
        ->and(openPushBody($first, P256::generate()['private_pem'], $browser['public_raw'], $auth))->toBeNull();
});

it('refuses a browser key off the curve, a short auth secret and a message past one record', function () {
    $browser = P256::generate();
    $offCurve = "\x04".str_repeat("\x01", 64);

    expect(fn () => WebPushEncryption::encrypt('hi', $offCurve, random_bytes(16)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => WebPushEncryption::encrypt('hi', $browser['public_raw'], random_bytes(15)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => WebPushEncryption::encrypt(str_repeat('a', WebPushEncryption::MAX_PLAINTEXT + 1), $browser['public_raw'], random_bytes(16)))->toThrow(InvalidArgumentException::class)
        ->and(strlen(WebPushEncryption::encrypt(str_repeat('a', WebPushEncryption::MAX_PLAINTEXT), $browser['public_raw'], random_bytes(16))))->toBe(16 + 4 + 1 + 65 + WebPushEncryption::RECORD_SIZE);
});

it('knows a public key on the curve from one that is not, and pads every coordinate to 32 bytes', function () {
    foreach (range(1, 40) as $ignored) {
        $pair = P256::generate();

        expect(strlen($pair['public_raw']))->toBe(65)
            ->and(P256::isPublicKey($pair['public_raw']))->toBeTrue()
            ->and(P256::rawPublicKey(P256::privateKey($pair['private_pem'])))->toBe($pair['public_raw']);
    }

    expect(P256::isPublicKey("\x04".str_repeat("\x01", 64)))->toBeFalse()
        ->and(P256::isPublicKey(str_repeat("\x04", 64)))->toBeFalse()
        ->and(P256::isPublicKey(''))->toBeFalse();
});

it('signs a VAPID token for the push service\'s origin that the public key verifies', function () {
    $pair = P256::generate();
    $now = CarbonImmutable::parse('2026-12-10 18:00:00', 'UTC');

    $header = VapidToken::header('https://fcm.googleapis.com/fcm/send/abc:def', 'mailto:admin@example.test', $pair['private_pem'], $pair['public_raw'], $now);

    expect($header)->toStartWith('vapid t=')->toEndWith(', k='.Base64Url::encode($pair['public_raw']));

    $token = substr($header, strlen('vapid t='), strpos($header, ',') - strlen('vapid t='));
    [$head, , $signature] = explode('.', $token);

    expect(json_decode((string) Base64Url::decode($head), true))->toMatchArray(['alg' => 'ES256', 'typ' => 'JWT'])
        ->and(strlen((string) Base64Url::decode($signature)))->toBe(64);

    JWT::$timestamp = $now->getTimestamp();
    $claims = (array) JWT::decode($token, new Key(openssl_pkey_get_details(P256::privateKey($pair['private_pem']))['key'], 'ES256'));
    JWT::$timestamp = null;

    expect($claims)->toBe([
        'aud' => 'https://fcm.googleapis.com',
        'exp' => $now->getTimestamp() + 12 * 3600,
        'sub' => 'mailto:admin@example.test',
    ]);
});

it('refuses a subject that is no mailto: or https: address, and an endpoint that is not https', function () {
    $pair = P256::generate();
    $now = CarbonImmutable::now();

    expect(fn () => VapidToken::token('https://fcm.googleapis.com/x', 'admin@example.test', $pair['private_pem'], $now))->toThrow(InvalidArgumentException::class)
        ->and(fn () => VapidToken::token('http://fcm.googleapis.com/x', 'mailto:a@example.test', $pair['private_pem'], $now))->toThrow(InvalidArgumentException::class)
        ->and(VapidToken::origin('https://WNS2-PAR02P.notify.windows.com/w/?token=x'))->toBe('https://wns2-par02p.notify.windows.com');
});

it('reads URL-safe Base64 strictly', function () {
    expect(strlen((string) Base64Url::decode('BTBZMqHH6r4Tts7J_aSIgg')))->toBe(16)
        ->and(Base64Url::decode('BTBZMqHH6r4Tts7J_aSIgg=='))->toBe(Base64Url::decode('BTBZMqHH6r4Tts7J_aSIgg'))
        ->and(Base64Url::decode('not base64!'))->toBeNull()
        ->and(Base64Url::decode('abcde'))->toBeNull()
        ->and(Base64Url::decode(''))->toBeNull()
        ->and(Base64Url::encode("\xfb\xff"))->toBe('-_8');
});
