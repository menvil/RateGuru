<?php

namespace App\Support\Media;

use App\Support\Locale\LocalNumber;

/**
 * What a person is told when the picture or video they chose is refused by
 * its field's rules, said by what they can do about it — which files the site
 * takes, how large — in place of the rule's own words, which name the field
 * and count kilobytes.
 */
final class UploadRefusals
{
    private const array TYPES = [
        'jpg' => 'JPEG', 'jpeg' => 'JPEG', 'png' => 'PNG', 'webp' => 'WebP', 'gif' => 'GIF',
        'image/gif' => 'GIF', 'video/mp4' => 'MP4', 'application/mp4' => 'MP4', 'video/x-m4v' => 'MP4', 'video/quicktime' => 'MOV', 'video/webm' => 'WebM',
    ];

    /**
     * The pictures the site takes, as the form says it before one is chosen: which files, and how large — the same it
     * says when it refuses one.
     *
     * @return array{types: string, megabytes: string}
     */
    public static function imageLimits(): array
    {
        return [
            'types' => self::types((array) config('uploads.images.mimes', ['jpg', 'jpeg', 'png', 'webp'])),
            'megabytes' => self::megabytes((int) config('uploads.images.max_kilobytes', 5120)),
        ];
    }

    /** @return array<string, string> validation messages by "field.rule" */
    public static function ofImage(string $field): array
    {
        ['types' => $types, 'megabytes' => $megabytes] = self::imageLimits();
        $type = __('ui.upload.error_image_type', ['types' => $types]);

        return [
            "{$field}.image" => $type,
            "{$field}.mimes" => $type,
            "{$field}.max" => __('ui.upload.error_image_too_large', ['megabytes' => $megabytes]),
            "{$field}.dimensions" => __('ui.upload.error_image_dimensions', [
                'width' => LocalNumber::format((int) config('uploads.images.max_width', 6000)),
                'height' => LocalNumber::format((int) config('uploads.images.max_height', 6000)),
            ]),
        ];
    }

    /** @return array<string, string> validation messages by "field.rule" */
    public static function ofVideo(string $field): array
    {
        return [
            "{$field}.mimetypes" => __('ui.upload.error_video_type', ['types' => self::types((array) config('uploads.videos.mimetypes'))]),
            "{$field}.max" => __('ui.upload.error_video_too_large', ['megabytes' => self::megabytes((int) config('uploads.videos.max_upload_kilobytes'))]),
        ];
    }

    /**
     * The types as people know them, each once. One with no name here is
     * named by its own last part, so a type added to the configuration is
     * never left out.
     *
     * @param  array<mixed>  $types
     */
    private static function types(array $types): string
    {
        return implode(', ', array_unique(array_map(
            fn (string $type): string => self::TYPES[$type] ?? strtoupper((string) preg_replace('~^.*/~', '', $type)),
            array_filter($types, is_string(...)),
        )));
    }

    /** Rounded down, as the reader's language writes it: a refused file is larger than what it is told, whatever the limit. */
    private static function megabytes(int $kilobytes): string
    {
        return LocalNumber::decimal(floor($kilobytes / 1024 * 100) / 100, 2);
    }
}
