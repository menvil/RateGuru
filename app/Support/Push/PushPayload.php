<?php

namespace App\Support\Push;

/**
 * What the service worker reads out of a push (public/sw.js): the title
 * and text to show, in which language and direction, the tag that lets a
 * newer push of the same kind replace an older one still on the screen, the
 * address opening it leads through, and the address that tells the site it
 * was shown. JSON, kept well inside one encrypted record: a text too long
 * for it is cut, never the addresses.
 */
final class PushPayload
{
    /** Room left in the record for the header the browser decrypts with; well under WebPushEncryption::MAX_PLAINTEXT. */
    public const int MAX_BYTES = 3800;

    public static function json(string $title, string $body, string $lang, string $dir, string $tag, string $open, string $shown): string
    {
        $payload = ['title' => $title, 'body' => $body, 'lang' => $lang, 'dir' => $dir === 'rtl' ? 'rtl' : 'ltr', 'tag' => $tag, 'open' => $open, 'shown' => $shown];
        $json = self::encode($payload);

        while (strlen($json) > self::MAX_BYTES && $payload['body'] !== '') {
            $payload['body'] = mb_substr($payload['body'], 0, max(0, mb_strlen($payload['body']) - 40));
            $json = self::encode($payload);
        }

        while (strlen($json) > self::MAX_BYTES && $payload['title'] !== '') {
            $payload['title'] = mb_substr($payload['title'], 0, max(0, mb_strlen($payload['title']) - 20));
            $json = self::encode($payload);
        }

        return $json;
    }

    /** @param  array<string, string>  $payload */
    private static function encode(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
