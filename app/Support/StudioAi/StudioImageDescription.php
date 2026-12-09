<?php

namespace App\Support\StudioAi;

/**
 * What a photo shows, as the generation is to read it: technical context,
 * never shown to visitors.
 *
 *  - summary — one or two sentences on what is in the photo;
 *  - subjects — the main people, animals and objects that are visible;
 *  - actions — what is visibly happening;
 *  - setting — the visible place or surroundings;
 *  - composition — framing, viewpoint, light and focus;
 *  - notable_details — small visible details worth knowing;
 *  - visible_text — text readable in the photo, as written;
 *  - uncertainties — what the photo leaves unclear;
 *  - viewer_notes — what a visitor of the site notices: how the person
 *    presents, body and figure, face, hair and style, pose and mood, the
 *    things about her a visitor notices first (about_her) and the things
 *    around her that stand out (in_scene). The thread's slots are built on
 *    those details. An analysis written before the post and its photo were
 *    one request has none, and is still a description. Of a video or GIF,
 *    seen as frames in order, they also say what moves and how (motion);
 *    those of a photo have no motion.
 *
 * Every field is always there: an empty string or list says nothing of the
 * kind is visible. A description is made only from an answer with exactly
 * these fields, of these types, and a summary that says something; one that
 * is not is refused whole. Lengths are the code's to keep, never the
 * instructions': a text past its limit is cut at a word, a list past its
 * limit keeps its first entries, an entry with nothing in it is left out,
 * and a control character becomes a space — a paid answer is never thrown
 * away for being too long.
 */
final readonly class StudioImageDescription
{
    public const SUMMARY_MAX_CHARS = 600;

    public const TEXT_MAX_CHARS = 400;

    public const LIST_MAX_ITEMS = 12;

    public const ITEM_MAX_CHARS = 200;

    /** The fields, in the order the schema and the editor list them. */
    public const FIELDS = ['summary', 'subjects', 'actions', 'setting', 'composition', 'notable_details', 'visible_text', 'uncertainties'];

    private const TEXT_FIELDS = ['setting', 'composition'];

    private const LIST_FIELDS = ['subjects', 'actions', 'notable_details', 'visible_text', 'uncertainties'];

    /** What a visitor notices, its texts and then its lists, in the order the schema lists them. */
    public const VIEWER_NOTE_TEXTS = ['presentation', 'body', 'face', 'hair_and_style', 'pose_and_mood'];

    public const VIEWER_NOTE_LISTS = ['about_her', 'in_scene'];

    /** What moves across a clip's frames, and how: in the viewer notes of a video or GIF only. */
    public const VIEWER_NOTE_MOTION = 'motion';

    /**
     * @param  list<string>  $subjects
     * @param  list<string>  $actions
     * @param  list<string>  $notableDetails
     * @param  list<string>  $visibleText
     * @param  list<string>  $uncertainties
     * @param  array{presentation: string, body: string, face: string, hair_and_style: string, pose_and_mood: string, about_her: list<string>, in_scene: list<string>, motion?: string}|null  $viewerNotes
     */
    private function __construct(
        public string $summary,
        public array $subjects,
        public array $actions,
        public string $setting,
        public string $composition,
        public array $notableDetails,
        public array $visibleText,
        public array $uncertainties,
        public ?array $viewerNotes = null,
    ) {}

    /**
     * The description these values make, or null when they are not one.
     *
     * @param  array<mixed>  $values  as decoded from the provider's structured output, or as stored
     */
    public static function from(array $values): ?self
    {
        $keys = array_keys($values);
        $expected = array_key_exists('viewer_notes', $values) ? [...self::FIELDS, 'viewer_notes'] : self::FIELDS;
        sort($keys);
        sort($expected);

        if ($keys !== $expected) {
            return null;
        }

        $viewerNotes = array_key_exists('viewer_notes', $values) ? self::viewerNotes($values['viewer_notes']) : null;

        if (array_key_exists('viewer_notes', $values) && $viewerNotes === null) {
            return null;
        }

        $summary = self::text($values['summary'], self::SUMMARY_MAX_CHARS);

        if ($summary === null || $summary === '') {
            return null;
        }

        $texts = [];

        foreach (self::TEXT_FIELDS as $field) {
            $texts[$field] = self::text($values[$field], self::TEXT_MAX_CHARS);

            if ($texts[$field] === null) {
                return null;
            }
        }

        $lists = [];

        foreach (self::LIST_FIELDS as $field) {
            $lists[$field] = self::items($values[$field]);

            if ($lists[$field] === null) {
                return null;
            }
        }

        return new self(
            $summary,
            $lists['subjects'],
            $lists['actions'],
            $texts['setting'],
            $texts['composition'],
            $lists['notable_details'],
            $lists['visible_text'],
            $lists['uncertainties'],
            $viewerNotes,
        );
    }

    /**
     * The JSON schema the provider's answer must follow, in strict mode:
     * exactly these fields, viewer_notes among them — with motion when the
     * request shows a clip's frames — every one required, nothing more. The
     * lengths are kept to their limits by from().
     *
     * @return array<string, mixed>
     */
    public static function schema(bool $motion = false): array
    {
        $list = ['type' => 'array', 'items' => ['type' => 'string']];
        $notes = [];

        foreach (self::VIEWER_NOTE_TEXTS as $field) {
            $notes[$field] = ['type' => 'string'];
        }

        foreach (self::VIEWER_NOTE_LISTS as $field) {
            $notes[$field] = $list;
        }

        if ($motion) {
            $notes[self::VIEWER_NOTE_MOTION] = ['type' => 'string'];
        }

        return [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string'],
                'subjects' => $list,
                'actions' => $list,
                'setting' => ['type' => 'string'],
                'composition' => ['type' => 'string'],
                'notable_details' => $list,
                'visible_text' => $list,
                'uncertainties' => $list,
                'viewer_notes' => [
                    'type' => 'object',
                    'properties' => $notes,
                    'required' => array_keys($notes),
                    'additionalProperties' => false,
                ],
            ],
            'required' => [...self::FIELDS, 'viewer_notes'],
            'additionalProperties' => false,
        ];
    }

    /** @return array<string, mixed> every field, viewer_notes only when it has them */
    public function toArray(): array
    {
        return [
            'summary' => $this->summary,
            'subjects' => $this->subjects,
            'actions' => $this->actions,
            'setting' => $this->setting,
            'composition' => $this->composition,
            'notable_details' => $this->notableDetails,
            'visible_text' => $this->visibleText,
            'uncertainties' => $this->uncertainties,
            ...($this->viewerNotes !== null ? ['viewer_notes' => $this->viewerNotes] : []),
        ];
    }

    /**
     * The things about her a visitor notices first, as the analysis lists
     * them; none for an analysis without viewer notes.
     *
     * @return list<string>
     */
    public function aboutHer(): array
    {
        return $this->viewerNotes['about_her'] ?? [];
    }

    /**
     * The things around her that stand out; none for an analysis without
     * viewer notes.
     *
     * @return list<string>
     */
    public function inScene(): array
    {
        return $this->viewerNotes['in_scene'] ?? [];
    }

    /**
     * What moves across the frames of a video or GIF, and how; none for a
     * photo's, or an analysis without viewer notes.
     */
    public function motion(): ?string
    {
        return $this->viewerNotes[self::VIEWER_NOTE_MOTION] ?? null;
    }

    /**
     * The description in one value, to tell whether two are the same: a hash
     * of every field, in the fixed order of toArray() — an analysis without
     * viewer notes, or a photo's without motion, keeps the hash it always had.
     */
    public function hash(): string
    {
        return hash('sha256', json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @return array{presentation: string, body: string, face: string, hair_and_style: string, pose_and_mood: string, about_her: list<string>, in_scene: list<string>, motion?: string}|null
     */
    private static function viewerNotes(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $keys = array_keys($value);
        $expected = [...self::VIEWER_NOTE_TEXTS, ...self::VIEWER_NOTE_LISTS, ...(array_key_exists(self::VIEWER_NOTE_MOTION, $value) ? [self::VIEWER_NOTE_MOTION] : [])];
        sort($keys);
        sort($expected);

        if ($keys !== $expected) {
            return null;
        }

        $notes = [];

        foreach (self::VIEWER_NOTE_TEXTS as $field) {
            $notes[$field] = self::text($value[$field], self::TEXT_MAX_CHARS);

            if ($notes[$field] === null) {
                return null;
            }
        }

        foreach (self::VIEWER_NOTE_LISTS as $field) {
            $notes[$field] = self::items($value[$field]);

            if ($notes[$field] === null) {
                return null;
            }
        }

        if (array_key_exists(self::VIEWER_NOTE_MOTION, $value)) {
            $notes[self::VIEWER_NOTE_MOTION] = self::text($value[self::VIEWER_NOTE_MOTION], self::TEXT_MAX_CHARS);

            if ($notes[self::VIEWER_NOTE_MOTION] === null) {
                return null;
            }
        }

        /** @var array{presentation: string, body: string, face: string, hair_and_style: string, pose_and_mood: string, about_her: list<string>, in_scene: list<string>, motion?: string} $notes */
        return $notes;
    }

    /**
     * The text kept: valid UTF-8, a control character but a line feed a
     * space, trimmed, and cut at a word to the limit; null when it is no
     * text at all.
     */
    private static function text(mixed $value, int $maxChars): ?string
    {
        if (! is_string($value) || mb_check_encoding($value, 'UTF-8') === false) {
            return null;
        }

        return self::cut(trim(preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', ' ', $value) ?? ''), $maxChars);
    }

    /**
     * The entries kept: the first LIST_MAX_ITEMS with something in them,
     * each on one line and cut at a word to its limit; null when it is no
     * list of texts at all.
     *
     * @return list<string>|null
     */
    private static function items(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }

        $items = [];

        foreach ($value as $item) {
            if (! is_string($item) || mb_check_encoding($item, 'UTF-8') === false) {
                return null;
            }

            $text = self::cut(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $item) ?? ''), self::ITEM_MAX_CHARS);

            if ($text !== '' && count($items) < self::LIST_MAX_ITEMS) {
                $items[] = $text;
            }
        }

        return $items;
    }

    /** The text within the limit: cut at the last word that fits, an ellipsis saying so. */
    private static function cut(string $text, int $maxChars): string
    {
        if (mb_strlen($text) <= $maxChars) {
            return $text;
        }

        $kept = mb_substr($text, 0, $maxChars - 1);
        $space = mb_strrpos($kept, ' ');

        if ($space !== false && $space > $maxChars / 2) {
            $kept = mb_substr($kept, 0, $space);
        }

        return (preg_replace('/[\s,;:.\-—]+$/u', '', $kept) ?? $kept).'…';
    }
}
