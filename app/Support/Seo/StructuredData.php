<?php

namespace App\Support\Seo;

/**
 * What every page's schema.org JSON-LD is written with: encoded so nothing in
 * a name or a title can close the script it is printed in — `<` and `&` come
 * out as `<` and `&` — and with its slashes and letters as they are.
 */
final class StructuredData
{
    /** @param  array<int|string, mixed>  $data */
    public static function encode(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
    }

    /**
     * How many times something was done on a page: votes, comments, follows.
     *
     * @return array{'@type': string, interactionType: string, userInteractionCount: int}
     */
    public static function counter(string $action, int $count): array
    {
        return [
            '@type' => 'InteractionCounter',
            'interactionType' => 'https://schema.org/'.$action,
            'userInteractionCount' => max(0, $count),
        ];
    }
}
