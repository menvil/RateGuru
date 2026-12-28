<?php

use Illuminate\Support\Facades\File;

/*
 * The visitor's address, read in one place. Behind a proxy Nginx replaces the
 * address of a request that came through it with the visitor's own, believing
 * the proxy's header only from the proxy's own addresses
 * (install-trusted-proxies). Everything the application reads follows from
 * that, through Laravel's $request->ip(): a header or REMOTE_ADDR read by hand
 * would see the proxy, or believe a header any visitor can send.
 */

/**
 * Where PHP SOURCE reads a forwarded-address header or REMOTE_ADDR itself:
 * the matching words of its code, comments left out.
 *
 * @return list<string>
 */
function visitorAddressReads(string $source): array
{
    $code = '';
    foreach (token_get_all($source) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $code .= is_array($token) ? $token[1] : $token;
    }

    // The standard Forwarded header too, named alone between quotes: X-Forwarded-For names it already.
    preg_match_all('/REMOTE_ADDR|HTTP_X_FORWARDED_FOR|HTTP_FORWARDED|HTTP_X_REAL_IP|HTTP_CF_CONNECTING_IP|HTTP_TRUE_CLIENT_IP|X-Forwarded-For|X-Real-IP|CF-Connecting-IP|True-Client-IP|(?<=[\'"])Forwarded(?=[\'"])/i', $code, $reads);

    return $reads[0];
}

it('never reads a forwarded-address header or REMOTE_ADDR itself, in the application, its routes or its bootstrap', function () {
    $found = [];
    foreach (['app', 'routes', 'bootstrap'] as $directory) {
        foreach (File::allFiles(base_path($directory)) as $file) {
            if ($file->getExtension() !== 'php' || str_starts_with($file->getRelativePathname(), 'cache/')) {
                continue;
            }
            foreach (visitorAddressReads($file->getContents()) as $read) {
                $found[] = "{$directory}/{$file->getRelativePathname()}: {$read}";
            }
        }
    }

    expect($found)->toBe([]);
});

it('tells a read of a header or of REMOTE_ADDR by hand, and lets a comment name them', function () {
    expect(visitorAddressReads('<?php $ip = $request->header(\'CF-Connecting-IP\');'))->toBe(['CF-Connecting-IP'])
        ->and(visitorAddressReads('<?php $ip = $_SERVER["REMOTE_ADDR"] ?? null;'))->toBe(['REMOTE_ADDR'])
        ->and(visitorAddressReads('<?php $ip = request()->server(\'HTTP_X_FORWARDED_FOR\');'))->toBe(['HTTP_X_FORWARDED_FOR'])
        ->and(visitorAddressReads("<?php \$ip = \$request->headers->get('x-real-ip');"))->toBe(['x-real-ip'])
        ->and(visitorAddressReads("<?php \$by = \$request->header('Forwarded');"))->toBe(['Forwarded'])
        ->and(visitorAddressReads("<?php \$by = \$request->headers->get(\"forwarded\");"))->toBe(['forwarded'])
        ->and(visitorAddressReads("<?php \$by = request()->server('HTTP_FORWARDED');"))->toBe(['HTTP_FORWARDED'])
        ->and(visitorAddressReads("<?php \$by = \$_SERVER['HTTP_FORWARDED'] ?? null;"))->toBe(['HTTP_FORWARDED'])
        // A word in a string that only begins the same is not the header.
        ->and(visitorAddressReads("<?php \$label = 'Forwarded to the moderators';"))->toBe([])
        ->and(visitorAddressReads("<?php\n// Nginx reads CF-Connecting-IP, never this code.\n/** Not REMOTE_ADDR, nor 'Forwarded'. */\n\$ip = \$request->ip();"))->toBe([]);
});

it('keeps the header names Nightwatch redacts as a list of names, outside what is scanned', function () {
    // config/ holds only the names of headers to leave out of what is reported, never a read.
    expect(File::get(base_path('config/nightwatch.php')))->toContain("'CF-Connecting-IP'");
});
