<?php

namespace App\Enums;

/**
 * What a writing sample in Content Studio's sample library is: a post's
 * title, a post's description, a comment on a post, or a reply to a comment.
 * The generation asks for samples by kind (StudioSamplesQuery::pick()); a
 * request for comments takes replies too, since a reply is a comment written
 * under another one.
 */
enum StudioSampleKind: string
{
    case Title = 'title';
    case Description = 'description';
    case Comment = 'comment';
    case Reply = 'reply';

    /** The kind in the admin's words, one sample. */
    public function label(): string
    {
        return match ($this) {
            self::Title => 'Title',
            self::Description => 'Description',
            self::Comment => 'Comment',
            self::Reply => 'Reply',
        };
    }

    /** The kind in the admin's words, many samples. */
    public function pluralLabel(): string
    {
        return match ($this) {
            self::Title => 'Titles',
            self::Description => 'Descriptions',
            self::Comment => 'Comments',
            self::Reply => 'Replies',
        };
    }

    /**
     * The kinds a request for this kind takes: a comment's takes replies too.
     *
     * @return list<self>
     */
    public function picked(): array
    {
        return $this === self::Comment ? [self::Comment, self::Reply] : [$this];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $kind): string => $kind->value, self::cases());
    }
}
