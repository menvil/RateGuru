<?php

namespace App\Support\Analytics;

use App\Enums\AnalyticsStep;
use App\Support\Traffic\Capture\BotSignals;

/**
 * The steps a visit recorded, each with the second it happened
 * (AnalyticsStep::ofVisits()), read from its row of traffic_visits and its
 * rows of traffic_visit_posts: that it came — once its page ran, as every
 * visitor of Analytics is counted —, the registration steps, each post it
 * opened or shared, and each vote or rating answer a guest cast that waits
 * for an account. None of a crawler's visit.
 *
 * Whether each was done in the visit's own session, too. A visit the site
 * records itself takes nothing once its session is over but a sign-in, which
 * goes on a visit up to a day old: one long after the visit was last seen was
 * done on a later one. A paid click keeps what its browser does for days,
 * with no other visit recorded meanwhile: what came after a silence longer
 * than a session lasts, and everything after it, was done on a later visit no
 * row tells. Pure.
 */
final class VisitSteps
{
    /** @var list<string> the columns of traffic_visits a visit's steps, person and session are read from */
    public const array COLUMNS = [
        'id', 'visitor_hash', 'network_day', 'arrived_at', 'last_seen_at', 'holds_until', 'entry_visit_id', 'opened_at', 'bot_flags',
        'auth_opened_at', 'auth_trigger', 'register_form_at', 'social_started_at', 'signup_submitted_at', 'signup_refused_at', 'login_at',
    ];

    /** @var list<string> the columns of traffic_visit_posts */
    public const array POST_COLUMNS = ['visit_id', 'post_id', 'views', 'first_at', 'shared_at', 'waiting_vote_at', 'waiting_rating_at'];

    /** @var array<string, AnalyticsStep> the steps kept as a moment of the visit itself, by their column */
    private const array MOMENTS = [
        'auth_opened_at' => AnalyticsStep::AuthOpened,
        'register_form_at' => AnalyticsStep::RegisterForm,
        'social_started_at' => AnalyticsStep::SocialStarted,
        'signup_submitted_at' => AnalyticsStep::SignupSubmitted,
        'signup_refused_at' => AnalyticsStep::SignupRefused,
        'login_at' => AnalyticsStep::LoggedIn,
    ];

    /**
     * @param  array<string, mixed>  $visit  COLUMNS
     * @param  iterable<array<string, mixed>>  $posts  its rows, POST_COLUMNS
     * @param  int  $silence  how long a session lasts with nothing done in it, in seconds
     * @return list<array{step: AnalyticsStep, at: int, subject: int, detail: string, own: bool}> the earliest first
     */
    public static function of(array $visit, iterable $posts, int $silence): array
    {
        if (BotSignals::isCrawler((int) $visit['bot_flags'])) {
            return [];
        }

        $steps = [];

        if ($visit['opened_at'] !== null) {
            $steps[] = self::step(AnalyticsStep::Arrived, $visit['arrived_at']);
        }

        foreach (self::MOMENTS as $column => $step) {
            if ($visit[$column] !== null) {
                $steps[] = self::step($step, $visit[$column], detail: $step === AnalyticsStep::AuthOpened ? (string) $visit['auth_trigger'] : '');
            }
        }

        foreach ($posts as $post) {
            $id = (int) $post['post_id'];

            // The row begins again at the first view, so of a post opened its beginning is when it was.
            if ((int) $post['views'] > 0) {
                $steps[] = self::step(AnalyticsStep::PostOpened, $post['first_at'], $id);
            }

            foreach (['shared_at' => AnalyticsStep::PostShared, 'waiting_vote_at' => AnalyticsStep::GuestVoted, 'waiting_rating_at' => AnalyticsStep::GuestRated] as $column => $step) {
                if ($post[$column] !== null) {
                    $steps[] = self::step($step, $post[$column], $id);
                }
            }
        }

        usort($steps, fn (array $one, array $other): int => $one['at'] <=> $other['at']);

        if ($visit['holds_until'] === null) {
            $seen = self::seconds($visit['last_seen_at']);

            return array_map(fn (array $step): array => [...$step, 'own' => $step['step'] !== AnalyticsStep::LoggedIn || $silence >= $step['at'] - $seen], $steps);
        }

        $last = self::seconds($visit['arrived_at']);

        return array_map(function (array $step) use ($silence, &$last): array {
            $own = $silence >= $step['at'] - $last;
            $last = $own ? max($last, $step['at']) : $last;

            return [...$step, 'own' => $own];
        }, $steps);
    }

    /** A moment as the database hands one back, in UTC, as seconds since 1970. */
    public static function seconds(mixed $moment): int
    {
        return (int) strtotime(substr(str_replace('T', ' ', (string) $moment), 0, 19).' UTC');
    }

    /** @return array{step: AnalyticsStep, at: int, subject: int, detail: string} */
    private static function step(AnalyticsStep $step, mixed $at, int $subject = 0, string $detail = ''): array
    {
        return ['step' => $step, 'at' => self::seconds($at), 'subject' => $subject, 'detail' => $detail];
    }
}
