<?php

namespace App\Support\Assets;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/**
 * Whether an address serves this release's scripts, styles and fonts: asked
 * for one of each, it must give that very file, and let a page of the site
 * use it. Every page moves to the address the moment it is saved, so a wrong
 * one would leave the whole site without its looks and its scripts.
 */
final class StaticAddressProbe
{
    /** What a browser takes each kind for: it runs no script and applies no style that says it is something else. */
    private const array KINDS = ['js' => ['text/javascript', 'application/javascript'], 'css' => ['text/css'], 'woff2' => ['font/woff2', 'application/font-woff2', 'application/octet-stream']];

    /** What is wrong with the address, for the administrator who typed it; null when it serves the files. */
    public function problem(string $address): ?string
    {
        foreach (self::KINDS as $kind => $types) {
            $path = $this->oneOf($kind);

            if ($path === null) {
                return 'There is nothing to compare the address with: this release has no built files.';
            }

            try {
                $response = Http::connectTimeout(5)->timeout(20)->withoutRedirecting()->withHeaders(['Origin' => (string) config('app.url')])->get("{$address}/{$path}");
            } catch (ConnectionException) {
                return 'Nothing answers at this address over HTTPS. Check its DNS record and its certificate.';
            }

            $type = strtolower(trim(explode(';', $response->header('Content-Type'))[0]));

            $problem = match (true) {
                ! $response->ok() => "The address answers, but not with this site’s files: HTTP {$response->status()} for {$path}.",
                $response->body() !== File::get(public_path($path)) => "The address gives another file for {$path} than the one this site has.",
                ! in_array($type, $types, true) => "The address gives {$path} as {$type}, which a browser would not use.",
                $response->header('Access-Control-Allow-Origin') !== '*' => 'The address does not let the site’s pages use its files: it has to send Access-Control-Allow-Origin: *.',
                default => null,
            };

            if ($problem !== null) {
                return $problem;
            }
        }

        return null;
    }

    private function oneOf(string $kind): ?string
    {
        $file = File::glob(public_path("build/assets/*.{$kind}"))[0] ?? null;

        return $file === null ? null : 'build/assets/'.basename($file);
    }
}
