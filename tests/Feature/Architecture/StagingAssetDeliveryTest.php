<?php

/*
 * How the staging vhost delivers the built front end: compressed, and cached
 * for good where Vite fingerprints the file. Out of the box nginx compresses
 * HTML only, which sent the stylesheet and Livewire's script at full size.
 */

it('compresses the stylesheet, scripts and other text it serves', function () {
    $server = stagingPublicServerBlock();

    expect($server)->toMatch('/^\s*gzip on;$/m')
        ->and(preg_match('/^\s*gzip_types ([^;]+);$/m', $server, $types))->toBe(1);

    expect(explode(' ', $types[1]))->toContain('text/css', 'application/javascript', 'image/svg+xml', 'application/json');
});

it('lets a browser keep every fingerprinted build file for good', function () {
    expect(nginxLocationBody(stagingPublicServerBlock(), '/build/assets/'))
        ->toContain('add_header Cache-Control "public, max-age=31536000, immutable";')
        // A missing build file is a 404, never a page the application renders.
        ->toContain('try_files $uri =404;');
});

it('lets a browser keep post media for a week, and never hands a file under it to PHP', function () {
    expect(preg_match('#^    location \^~ /storage/media/ \{\n(.*?)^    \}#ms', stagingPublicServerBlock(), $location))->toBe(1);

    // Not immutable: a forced variant regeneration rewrites a path in place.
    expect($location[1])
        ->toContain('add_header Cache-Control "public, max-age=604800";')
        ->not->toContain('immutable')
        ->toContain('try_files $uri =404;')
        ->not->toContain('fastcgi_pass')
        // ^~ keeps the server's dotfile rule away, so it is restated inside.
        ->toContain("        location ~ /\\. {\n            deny all;\n        }");
});

it('serves AVIF post media as image/avif, which the host\'s mime.types lacks, with the week\'s cache and behind the dotfile rule', function () {
    $media = nginxLocationBody(stagingPublicServerBlock(), '^~ /storage/media/');

    expect(preg_match('/^        location ~ \\\\\.avif\$ \{\n(.*?)^        \}/ms', $media, $avif))->toBe(1);

    // An empty types block leaves default_type to every file it serves.
    expect($avif[1])
        ->toContain("            types { }\n            default_type image/avif;\n")
        ->toContain('try_files $uri =404;')
        // A level with an add_header of its own inherits none from the one
        // above; with none, the week's Cache-Control reaches AVIF files too.
        ->not->toContain('add_header');

    // The first nested location that matches wins: a hidden .avif must meet
    // the dotfile rule first.
    expect(strpos($media, "        location ~ /\\. {\n"))->toBeLessThan(strpos($media, "        location ~ \\.avif\$ {\n"));
});

it('takes the largest video upload, with room for the multipart envelope, at the upload endpoint alone', function () {
    // Every other request keeps the smaller limit, on both servers.
    expect(substr_count(stagingVhost(), "    client_max_body_size 64m;\n"))->toBe(2);

    expect(preg_match('#^    location ~ \^/livewire\(-\[0-9a-f\]\+\)\?/upload-file\$ \{\n(.*?)^    \}#ms', stagingPublicServerBlock(), $upload))->toBe(1);

    // The limit that counts is the one of the location that reads the body,
    // so the endpoint is handed to the front controller right there.
    expect($upload[1])
        ->toContain("        client_max_body_size 96m;\n")
        ->toContain('fastcgi_pass unix:/run/php/rateguru-staging.sock;')
        ->toContain('fastcgi_param SCRIPT_FILENAME $realpath_root/index.php;')
        ->toContain('fastcgi_param HTTPS on;');

    // It holds a browser's largest video (which itself fits one request through Cloudflare's proxy) and its
    // envelope, with a megabyte to spare and no more.
    preg_match('/client_max_body_size (\d+)m;/', $upload[1], $limit);
    expect((int) ($limit[1] ?? 0) * 1024 * 1024)
        ->toBeGreaterThan((int) config('uploads.videos.max_upload_kilobytes') * 1024 + 64 * 1024)
        ->toBeLessThanOrEqual(((int) config('uploads.videos.max_upload_kilobytes') + 1024) * 1024);

    // The URL Livewire really serves uploads at matches it.
    expect(preg_match('#^/livewire(-[0-9a-f]+)?/upload-file$#', parse_url(route('livewire.upload-file'), PHP_URL_PATH)))->toBe(1);

    $pool = File::get(base_path('infrastructure/config/php-fpm/rateguru-staging.conf'));

    expect($pool)
        ->toContain("php_admin_value[upload_max_filesize] = 128M\n")
        ->toContain("php_admin_value[post_max_size] = 128M\n");

    expect(128 * 1024)->toBeGreaterThan((int) config('uploads.videos.max_upload_kilobytes'));
});

it('answers over HTTP/3 on its public server with a plain QUIC listener, and says so on every answer', function () {
    // The socket's options are the host's one QUIC listener's; every level with a header of its own says Alt-Svc.
    expect(nginxHttp3Problems(stagingPublicServerBlock()))->toBe([]);

    // Its internal endpoint and the redirect on port 80 stay as they were.
    expect(preg_match_all('/^server \{\n.*?^\}/ms', stagingVhost(), $servers))->toBe(3);
    foreach ($servers[0] as $server) {
        if ($server !== stagingPublicServerBlock()) {
            expect($server)->not->toContain('quic')->not->toContain('Alt-Svc');
        }
    }
});
