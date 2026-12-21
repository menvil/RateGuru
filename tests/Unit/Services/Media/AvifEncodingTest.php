<?php

use App\Services\Media\AvifEncoding;

/*
 * A libavif built without an AV1 encoder passes GD's build checks and then
 * fails every encode, so whether AVIF is written is settled by encoding a
 * 1x1 picture: anything short of bytes written without complaint is no.
 */

it('takes an encode that writes bytes without complaint as working', function () {
    expect(AvifEncoding::encodes(function (GdImage $image): bool {
        echo 'avif';

        return true;
    }))->toBeTrue();
});

it('takes an encode that fails, warns, throws or writes nothing as not working', function (Closure $encode) {
    expect(AvifEncoding::encodes($encode))->toBeFalse();
})->with([
    'returns false' => [fn (GdImage $image): bool => false],
    // GD reports a libavif without an encoder as a warning, then returns false — or, in some builds, true.
    'warns' => [function (GdImage $image): bool {
        trigger_error('gd-avif error: could not encode image: No codec available', E_USER_WARNING);
        echo 'x';

        return true;
    }],
    'throws' => [fn (GdImage $image): bool => throw new RuntimeException('no encoder')],
    'writes nothing' => [fn (GdImage $image): bool => true],
]);

it('leaves no output buffer and no error handler behind', function () {
    $levels = ob_get_level();
    $handler = set_error_handler(null);
    restore_error_handler();

    AvifEncoding::encodes(fn (GdImage $image): bool => throw new RuntimeException('no encoder'));

    $after = set_error_handler(null);
    restore_error_handler();

    expect(ob_get_level())->toBe($levels)
        ->and($after)->toBe($handler);
});

it('gives the answer it was built with, without asking GD', function () {
    expect((new AvifEncoding(available: false))->available())->toBeFalse()
        ->and((new AvifEncoding(available: true))->available())->toBeTrue();
});

it('says GD writes AVIF only where a real encode works', function () {
    $built = function_exists('imageavif') && (bool) (gd_info()['AVIF Support'] ?? false);

    expect((new AvifEncoding)->available())->toBe($built && AvifEncoding::encodes(fn (GdImage $image): bool => imageavif($image, null, 52, 6)));
});
