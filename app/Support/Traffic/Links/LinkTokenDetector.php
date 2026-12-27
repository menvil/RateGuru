<?php

namespace App\Support\Traffic\Links;

/**
 * Tells a network's placeholder from a real value. Networks write their
 * tokens as {click_id}, {{ctoken}}, [IMPRESSIONID], ##SUB_ID## or ${SUBID}; a
 * link pasted from a campaign's settings still holds them, and a click whose
 * network failed to fill one in arrives with it as it is — which must count as
 * no value, or every such click would share one id. Several joined by a dot, a
 * dash, a colon or an underscore are one too ({pubfeed}.{subid}): some
 * networks name a place by two of their IDs together.
 */
final class LinkTokenDetector
{
    private const string TOKEN = '(?:\{[^{}]*\}|\{\{[^{}]*\}\}|\[[^\[\]]*\]|##[^#]+##|\$\{[^{}]*\})';

    private const string PATTERN = '/^'.self::TOKEN.'(?:[._:-]'.self::TOKEN.')*$/';

    public static function isToken(string $value): bool
    {
        $value = trim($value);

        return $value !== '' && (preg_match(self::PATTERN, $value) === 1 || preg_match(self::PATTERN, rawurldecode($value)) === 1);
    }
}
