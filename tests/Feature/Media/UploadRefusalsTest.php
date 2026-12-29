<?php

use App\Support\Media\UploadRefusals;

/*
 * What the upload form says it takes, and says again when it refuses a file: the size in the reader's own way of
 * writing a number, rounded down, so a refused file is never smaller than the limit it is told.
 */
it('tells the largest picture in megabytes as the reader\'s language writes the number', function (string $locale, string $megabytes) {
    config(['uploads.images.max_kilobytes' => 1536]);
    app()->setLocale($locale);

    expect(UploadRefusals::imageLimits()['megabytes'])->toBe($megabytes);
})->with([['en', '1.5'], ['de', '1,5'], ['ru', '1,5']]);

it('rounds the largest video down to the hundredth of a megabyte', function () {
    config(['uploads.videos.max_upload_kilobytes' => 97_279]);
    app()->setLocale('en');

    expect(UploadRefusals::ofVideo('video')['video.max'])->toContain('94.99');
});
