<?php

namespace App\Filament\Pages\Analytics;

use App\Filament\Pages\GrowthAnalyticsPage;
use App\Models\Funnel;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Analytics\FunnelNamesQuery;
use App\Queries\Analytics\FunnelPeopleQuery;
use App\Queries\Analytics\JourneyQuery;
use App\Support\Analytics\AnalyticsFilter;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelPeopleChoice;
use App\Support\Analytics\Funnels\FunnelWords;
use App\Support\Analytics\JourneyTimeline;

/**
 * Analytics → Journeys, as the reference draws it: one visitor's or one
 * member's way through the site, looked up by an opaque ID — a browser by
 * `visitor_` and the first hex digits of its visitor hash, a member by
 * `user_` and the account's id, whose journey joins every browser it signed
 * up or signed in with. The search, the examples to pick — the latest
 * accounts and anonymous players, or with neither the latest visitors —
 * and, with nothing looked up, the first
 * example's journey; the steps in order beside Attribution and Identity
 * (JourneyTimeline). An ID several browsers share lists them to pick one;
 * one nobody has, or anything that is no ID, says so — names and emails
 * can't be searched. No filter of the page applies. One opened from the
 * people of a funnel's step says what became of them there, and leads back.
 *
 * Read with JourneyQuery; reads only. That a journey was looked up is the
 * page's to write down (LogJourneyLookupAction), once, as it is asked for.
 */
final class JourneysTab implements AnalyticsTab
{
    public function __construct(
        private readonly JourneyQuery $journeys,
        private readonly FunnelPeopleQuery $people,
        private readonly FunnelNamesQuery $names,
        private readonly AnalyticsRollupGate $gate,
        private readonly AnalyticsView $view,
    ) {}

    /** @return array<string, mixed> */
    public function data(GrowthAnalyticsPage $page, AnalyticsFilter $filter): array
    {
        $who = is_string($page->who) ? $page->who : '';
        $examples = $this->journeys->examples();
        $id = JourneyTimeline::read($who === '' ? ($examples[0] ?? null) : $who);
        $base = [
            'who' => $who,
            'funnel' => $this->funnel($page, $filter, null),
            'examples' => array_map(fn (string $example): array => ['id' => $example, 'on' => $id !== null && JourneyTimeline::read($example) === $id], $examples),
        ];

        if ($who === '' && $examples === []) {
            return [...$base, 'state' => 'none'];
        }

        $found = $id === null ? null : $this->journeys->find($id);

        if ($found === null) {
            return [...$base, 'state' => 'missing', 'missing' => $id === null
                ? '“'.$who.'” isn’t a visitor_… or user_… ID. IDs are opaque; names and emails can’t be searched here.'
                : 'No first-party journey for “'.$who.'”. IDs are opaque; names and emails can’t be searched here.'];
        }

        if ($found['matches'] !== []) {
            $listed = array_slice($found['matches'], 0, JourneyTimeline::MOST_MATCHES);

            return [...$base, 'state' => 'matches', 'matches' => [
                'title' => (count($found['matches']) > count($listed) ? 'More than '.count($listed) : count($listed)).' browsers have IDs beginning '.JourneyTimeline::visitorId((string) $id['value'], strlen((string) $id['value'])),
                'note' => 'A visitor ID shows the first '.JourneyTimeline::VISITOR_DIGITS.' hex digits of a browser’s own. Pick one by more of them'.(count($found['matches']) > count($listed) ? ', or type more digits to narrow the list.' : '.'),
                'rows' => array_map(fn (string $hash): string => JourneyTimeline::visitorId($hash, JourneyTimeline::LONG_DIGITS), $listed),
            ]];
        }

        // The account's own records — signed-in attempts and versions, its sign-up and days — belong wherever its sign-up does.
        $journey = $this->journeys->journey(
            $found['browsers'],
            $found['account'] ? $found['user'] : null,
            $found['account'] ? $found['user'] : null,
        );
        $visits = [...$journey['visits'], ...$journey['credited'], ...array_filter([$journey['first'], $journey['lastNamed']])];

        // A browser's journey is one browser's, however many others have an ID that begins as it was typed.
        $whose = $id['kind'] === 'visitor' ? ['kind' => 'visitor', 'value' => $found['browsers'][0] ?? $id['value']] : $id;

        return [...$base, 'funnel' => $this->funnel($page, $filter, $whose), 'state' => 'journey', 'journey' => (new JourneyTimeline(
            ['kind' => $id['kind'], 'browsers' => $found['browsers'], 'user' => $found['user'], 'account' => $found['account'], 'more' => $found['more'], ...$journey],
            $this->view->sourceNames(array_column($visits, 'source')),
            $this->view->campaignNames(array_column($visits, 'campaign')),
        ))->view()];
    }

    /**
     * The funnel the journey was opened from the people of, and what became
     * of whose it is there: looked for among them, as an address can name
     * anybody. Null of a journey looked up here.
     *
     * @param  array{kind: 'visitor', value: string}|array{kind: 'user', value: int}|null  $id  whose journey is shown; null while it is nobody's, or one of several's
     * @return array{name: string, status: string}|null
     */
    private function funnel(GrowthAnalyticsPage $page, AnalyticsFilter $filter, ?array $id): ?array
    {
        $funnel = $page->funnel === '' ? null : Funnel::query()->find((int) $page->funnel);
        $counts = $funnel === null ? null : rescue(fn (): FunnelDefinition => $funnel->counts(), null, false);
        $looked = $counts === null ? null : FunnelPeopleChoice::read($page->people)?->within(count($counts->steps));

        if ($funnel === null || $counts === null || $looked === null) {
            return null;
        }

        $words = new FunnelWords($this->names->of([$counts]));
        $reads = $this->gate->readsMoments();
        $among = $id !== null && $reads && $this->people->find($counts, $filter->period, $looked->everyone()->crowd(count($counts->steps)), $id) !== [];

        return ['name' => $funnel->name, 'status' => match (true) {
            $id === null => 'Opened from “'.$funnel->name.'”.',
            ! $reads => 'Opened from “'.$funnel->name.'”. The steps of the visits are being brought up to date, so what became of them there can’t be told for now.',
            ! $among => 'Not among the people of “'.$funnel->name.'” who were looked at.',
            $looked->end => 'Got to the end of “'.$funnel->name.'”.',
            default => 'Stopped after “'.$words->line($counts->steps[$looked->step - 1]).'” in “'.$funnel->name.'”: didn’t go on to “'.$words->line($counts->steps[$looked->step]).'” '.lcfirst($counts->window->label()).'.',
        }];
    }
}
