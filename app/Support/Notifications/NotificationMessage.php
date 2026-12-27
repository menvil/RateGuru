<?php

namespace App\Support\Notifications;

use App\Notifications\StreakAtRiskNotification;
use App\Support\Engagement\StreakSettings;
use App\Support\Locale\IsolatedTranslation;
use App\Support\Locale\LanguageRules;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\HtmlString;

/**
 * The text of one in-app notification, decided at READ time.
 *
 * A notification is written once and read for as long as it sits in the bell —
 * possibly in a language the reader had not chosen yet when it was created, and
 * possibly by someone whose language changed in between. So the sentence cannot
 * be stored; only the key and its parameters can.
 *
 * Three payload shapes exist and all three have to render:
 *
 *   1. `message_key` + `message_params` — everything written from now on —
 *      and `message_count` where the sentence has plural forms; a parameter
 *      may be a piece with a key, a count and parameters of its own;
 *   2. `message` — rows written before that, kept readable rather than
 *      rewritten, because a backfill can be wrong and a fallback cannot;
 *   3. neither — a payload from a notification type nobody anticipated.
 *
 * Shape 2 renders in the language it was stored in, which is English. That is
 * not a regression: it is exactly what those rows have always shown, and the
 * alternative — guessing a key by matching English prose — is the kind of
 * cleverness that quietly mistranslates.
 */
final class NotificationMessage
{
    /**
     * The parameters that carry text people wrote — a post's title, a
     * member's name — read their own way inside the sentence in the bell
     * (see html()).
     */
    private const WRITTEN_PARAMETERS = ['title', 'name'];

    public static function for(DatabaseNotification $notification): string
    {
        /** @var array<string, mixed> $data */
        $data = $notification->data;

        $key = $data['message_key'] ?? null;

        if (is_string($key) && $key !== '') {
            $count = self::count($data);

            return $count === null ? __($key, self::params($data)) : trans_choice($key, $count, self::params($data));
        }

        $legacy = $data['message'] ?? null;

        if (is_string($legacy) && $legacy !== '') {
            return $legacy;
        }

        return __('ui.notifications.fallback_message');
    }

    /**
     * The same text as for(), as the bell draws it: a post's title or a name
     * put into the sentence sits in a <bdi>, so an English title keeps its punctuation
     * at its end in an Arabic sentence and an Arabic title in an English one.
     */
    public static function html(DatabaseNotification $notification): HtmlString
    {
        /** @var array<string, mixed> $data */
        $data = $notification->data;

        $key = $data['message_key'] ?? null;

        if (! is_string($key) || $key === '') {
            return new HtmlString(e(self::for($notification)));
        }

        $params = self::params($data);
        $written = array_intersect_key($params, array_flip(self::WRITTEN_PARAMETERS));

        $written = array_map(strval(...), $written);
        $others = array_diff_key($params, $written);
        $count = self::count($data);

        return $count === null
            ? IsolatedTranslation::line($key, $written, $others)
            : IsolatedTranslation::choice($key, $count, $written, $others);
    }

    /**
     * The number the sentence's plural form is chosen by, or null for a sentence without one.
     *
     * @param  array<string, mixed>  $data
     */
    private static function count(array $data): ?int
    {
        return isset($data['message_count']) ? (int) $data['message_count'] : null;
    }

    /**
     * What the sentence names, as the row has it. One written before members
     * were named by the name they show has their username, and keeps it: the
     * name beside it in the row is the account's own, which a member may never
     * have shown on the site. A streak's reminder names what keeps the streak,
     * by the acts the row has — by the rules of now where it was written before
     * reminders named them.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function params(array $data): array
    {
        $params = is_array($data['message_params'] ?? null) ? $data['message_params'] : [];

        if (array_key_exists('username', $params)) {
            $params['name'] ??= (string) $params['username'];
        }

        if (($data['type'] ?? null) === StreakAtRiskNotification::TYPE) {
            $acts = is_array($data['acts'] ?? null) ? array_filter($data['acts'], is_string(...)) : StreakSettings::current()->acts;
            $params['acts'] = LanguageRules::listed(array_map(fn (string $act): string => __('engagement.journey.streak_do.'.$act), $acts));
        }

        return array_map(self::piece(...), $params);
    }

    /**
     * A parameter as the sentence takes it: as it is, or put together first where it is a piece of the sentence with a
     * key of its own — "12 upvotes" in "12 upvotes and 3 new followers", each number with its own plural form.
     */
    private static function piece(mixed $param): mixed
    {
        if (! is_array($param) || ! is_string($param['key'] ?? null)) {
            return $param;
        }

        $params = array_map(self::piece(...), $param['params'] ?? []);

        return isset($param['count']) ? trans_choice($param['key'], (int) $param['count'], $params) : __($param['key'], $params);
    }
}
