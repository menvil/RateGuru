<?php

namespace App\Support\Games\Publishing;

use App\Contracts\Games\FlowGoal;
use App\Enums\GameAdvanceMode;
use App\Enums\GameDuelGate;
use App\Enums\GameFlowStepType;
use App\Enums\GameGuestResult;
use App\Enums\GameOnward;
use App\Enums\GameOptionSource;
use App\Enums\GamePageDestination;
use App\Enums\GamePostTarget;
use App\Enums\GameResultOffer;
use App\Enums\GameRoundMode;
use App\Enums\GameSignupMode;
use App\Support\Games\Flow\GameFlowStepSettings;
use App\Support\Games\Snapshot\GameVersionSnapshot;
use App\Support\Games\Snapshot\LocalizedText;
use App\Support\Games\Snapshot\SnapshotDuelSet;
use App\Support\Games\Snapshot\SnapshotOption;
use App\Support\Games\Snapshot\SnapshotPersona;
use App\Support\Games\Snapshot\SnapshotProfile;
use App\Support\Games\Snapshot\SnapshotRound;
use App\Support\Games\Snapshot\SnapshotStep;
use App\Support\Games\Versus\VersusRoundCheck;

/**
 * What players would meet differently if a draft were published now, against
 * the version they play: the two snapshots compared part by part, each change
 * named as the editor that makes it names it — “Full Result · Way-on title”,
 * “Round 2 · Question”, “Step order”.
 *
 * Only what players meet counts. The crowd's votes, and the crowd's pick they
 * decide, move by themselves and are not a change; nor are names only the
 * admin sees — a flow's, a set's, a round's. A text counts once: by its
 * English, or, when only its translations differ, marked “· translations”.
 * Settings compare as GameFlowStepSettings normalises them, so a setting
 * stored before it had a default reads as that default.
 *
 * A step setting or text the step's own choices leave out of the Flow editor
 * is left out here too: the editor hides it because players never meet it —
 * the way-on texts of a Full Result that goes on to the next step, the post
 * of one that goes on to a page. A setting counts only where the editor shows
 * it in both the version and the draft; a change of the choice that hides or
 * shows it — Way on, Where it leads — is named instead.
 */
final class VersionChanges
{
    /** The Flow editor's label for each step setting; the keys one control holds share its label. */
    public const SETTING_LABELS = [
        'show_branding' => 'Show the site’s name',
        'advance' => 'Next pair',
        'advance_seconds' => 'Delay before the next pair',
        'show_partial' => 'Show partial score',
        'ask_signup' => 'Sign-up before the result',
        'not_now' => 'Not now link',
        'required' => 'Required to continue',
        'skip_known' => 'Don’t ask again on a replay',
        'consent_enabled' => 'Marketing consent checkbox',
        'share_enabled' => 'Share buttons',
        'onward' => 'Way on',
        'signup' => 'Sign-up for anonymous visitors',
        'guest_result' => 'Result for anonymous visitors',
        'offer_duel' => 'Offered under “Not now?”',
        'offer_post' => 'Offered under “Not now?”',
        'offer_feed' => 'Offered under “Not now?”',
        'offer_replay' => 'Offered under “Not now?”',
        'offer_order' => 'Offered under “Not now?”',
        'offer_result' => 'Not now — show my result',
        'google_card' => 'Google’s sign-in card',
        'lock_shows_score' => 'Score before sign-up',
        'lock_shows_profile' => 'Title before sign-up',
        'feed_sort' => 'Which feed',
        'post_target' => 'Which post',
        'post_id' => 'Post',
        'post_author' => 'On the post\'s card',
        'post_likes' => 'On the post\'s card',
        'post_votes' => 'On the post\'s card',
        'post_comments' => 'On the post\'s card',
        'ask_vote' => 'Ask on the post',
        'ask_groups' => 'Ask on the post',
        'auto_open' => 'Open the post by itself',
        'destination' => 'Where it leads',
        'category' => 'Category',
        'tag' => 'Tag',
        'path' => 'Page address',
        'url' => 'Site address',
        'new_tab' => 'Open in a new tab',
        'next_game_id' => 'Next game',
        'mode' => 'Mode',
        'rungs' => 'Ladder',
        'rematches' => 'Rematches after a loss',
        'rematch_sets' => 'Rematch sets',
        'gate' => 'Ask a guest for an account',
        'gate_mode' => 'A guest who says Not now',
        'save_screens' => 'Save-progress reminder',
        'share_buttons' => 'Share buttons',
    ];

    /**
     * The game's own texts and cover, as the General tab names them.
     *
     * @return list<string>
     */
    public static function game(GameVersionSnapshot $published, GameVersionSnapshot $draft): array
    {
        return self::gameAgainst($published, $draft->title, $draft->description, $draft->coverAssetId);
    }

    /**
     * The same, against the game's own title, description and cover as they
     * stand — the values a snapshot would freeze, read without freezing the
     * whole draft.
     *
     * @return list<string>
     */
    public static function gameAgainst(GameVersionSnapshot $published, LocalizedText $title, LocalizedText $description, ?int $coverAssetId): array
    {
        return array_values(array_filter([
            self::text('Public title', $published->title, $title),
            self::text('Description', $published->description, $description),
            $published->coverAssetId !== $coverAssetId ? 'Cover image' : null,
        ]));
    }

    /**
     * The flow: its goal, its steps added, removed or put in another order,
     * and each step's audience, settings and texts.
     *
     * @param  FlowGoal|null  $publishedGoal  the goal the version counts (GameVersion::flowGoal()), for a snapshot that froze none
     * @return list<string>
     */
    public static function flow(GameVersionSnapshot $published, GameVersionSnapshot $draft, ?FlowGoal $publishedGoal = null): array
    {
        $changes = [];
        // A first-shape snapshot froze no goal: the goal its version counts stands in, and without one there is nothing to compare.
        $was = $published->flowGoal ?? $publishedGoal;

        if ($was !== null && $draft->flowGoal !== null && ! $was->is($draft->flowGoal)) {
            $changes[] = 'Goal';
        }

        $before = self::byKey($published->steps);
        $after = self::byKey($draft->steps);
        // A step whose kind changed is another step: the old one gone, the new one added.
        $kept = self::keys(array_filter($after, fn (SnapshotStep $step): bool => ($before[$step->key] ?? null)?->type === $step->type));

        if (self::reordered(self::keys($before), $kept)) {
            $changes[] = 'Step order';
        }

        $draftNames = self::stepNames($draft->steps);
        $publishedNames = self::stepNames($published->steps);

        foreach ($draft->steps as $step) {
            if (! in_array($step->key, $kept, true)) {
                $changes[] = $draftNames[$step->key].' added';

                continue;
            }

            // A kept step named by another place than the version's says where it was, so no name means two steps.
            $name = $draftNames[$step->key] !== $publishedNames[$step->key] && str_ends_with($draftNames[$step->key], ')')
                ? $draftNames[$step->key].' (was step '.(array_search($step->key, self::keys($before), true) + 1).')'
                : $draftNames[$step->key];

            foreach (self::step($before[$step->key], $step) as $what) {
                $changes[] = $name.' · '.$what;
            }
        }

        foreach ($published->steps as $step) {
            if (! in_array($step->key, $kept, true)) {
                $changes[] = $publishedNames[$step->key].' removed';
            }
        }

        return $changes;
    }

    /**
     * The content set: its rounds added, removed or put in another order and
     * what each says and shows, its scoring, and its result profiles.
     *
     * @return list<string>
     */
    public static function content(GameVersionSnapshot $published, GameVersionSnapshot $draft): array
    {
        // A version frozen before Personas' answers were kept says nothing of them: only a version that keeps them is behind on them.
        return self::setChanges(
            ['rounds' => $published->rounds, 'scoring' => [$published->pointsPerRound, $published->crowdMinVotes, $published->crowdMinGap], 'profiles' => $published->profiles, 'personas' => $published->schema >= 3 ? $published->personas : null],
            ['rounds' => $draft->rounds, 'scoring' => [$draft->pointsPerRound, $draft->crowdMinVotes, $draft->crowdMinGap], 'profiles' => $draft->profiles, 'personas' => $draft->personas],
        );
    }

    /**
     * A set a Duel plays, as a version froze it against the set as it stands:
     * the same changes the main set names.
     *
     * @return list<string>
     */
    public static function duelSet(SnapshotDuelSet $published, SnapshotDuelSet $draft): array
    {
        return self::setChanges(
            ['rounds' => $published->rounds, 'scoring' => [$published->pointsPerRound, $published->crowdMinVotes, $published->crowdMinGap], 'profiles' => $published->profiles, 'personas' => $published->personas],
            ['rounds' => $draft->rounds, 'scoring' => [$draft->pointsPerRound, $draft->crowdMinVotes, $draft->crowdMinGap], 'profiles' => $draft->profiles, 'personas' => $draft->personas],
        );
    }

    /**
     * @param  array{rounds: list<SnapshotRound>, scoring: array{int, int, int}, profiles: list<SnapshotProfile>, personas: list<SnapshotPersona>|null}  $was  personas null when that copy never kept them
     * @param  array{rounds: list<SnapshotRound>, scoring: array{int, int, int}, profiles: list<SnapshotProfile>, personas: list<SnapshotPersona>}  $is
     * @return list<string>
     */
    private static function setChanges(array $was, array $is): array
    {
        $changes = [];
        $before = self::byKey($was['rounds']);
        $after = self::byKey($is['rounds']);
        $kept = self::keys(array_intersect_key($after, $before));

        if (self::reordered(self::keys($before), $kept)) {
            $changes[] = 'Round order';
        }

        $at = array_flip(self::keys($before));

        foreach ($is['rounds'] as $index => $round) {
            $name = 'Round '.($index + 1);

            // A kept round at another place says where it was: removed rounds are named by the version's places.
            if (isset($before[$round->key]) && $at[$round->key] !== $index) {
                $name .= ' (was Round '.($at[$round->key] + 1).')';
            }

            if (! isset($before[$round->key])) {
                $changes[] = $name.' added';

                continue;
            }

            foreach (self::round($before[$round->key], $round) as $what) {
                $changes[] = $name.' · '.$what;
            }
        }

        foreach ($was['rounds'] as $index => $round) {
            if (! isset($after[$round->key])) {
                $changes[] = 'Round '.($index + 1).' removed';
            }
        }

        foreach ([
            'Points per match' => [$was['scoring'][0], $is['scoring'][0]],
            'Site votes each post needs' => [$was['scoring'][1], $is['scoring'][1]],
            'Gap the crowd pick needs' => [$was['scoring'][2], $is['scoring'][2]],
        ] as $label => [$old, $new]) {
            if ($old !== $new) {
                $changes[] = 'Scoring · '.$label;
            }
        }

        $profilesBefore = self::byKey($was['profiles']);
        $profilesAfter = self::byKey($is['profiles']);

        foreach ($is['profiles'] as $profile) {
            $old = $profilesBefore[$profile->key] ?? null;

            if ($old === null) {
                $changes[] = self::profileName($profile).' added';

                continue;
            }

            foreach (self::profile($old, $profile) as $what) {
                $changes[] = self::profileName($profile).' · '.$what;
            }
        }

        foreach ($was['profiles'] as $profile) {
            if (! isset($profilesAfter[$profile->key])) {
                $changes[] = self::profileName($profile).' removed';
            }
        }

        if ($was['personas'] !== null && self::personaChoices($was['personas']) !== self::personaChoices($is['personas'])) {
            $changes[] = 'Personas’ answers';
        }

        return $changes;
    }

    /**
     * The Personas' choices as one value: each Persona's, by round key.
     *
     * @param  list<SnapshotPersona>  $personas
     * @return array<int, array<string, int>>
     */
    private static function personaChoices(array $personas): array
    {
        $choices = [];

        foreach ($personas as $persona) {
            $picks = $persona->picks;
            ksort($picks);
            $choices[$persona->userId] = $picks;
        }

        ksort($choices);

        return $choices;
    }

    /**
     * What changed in one step kept from the version to the draft, in the
     * order its panel shows it.
     *
     * @return list<string>
     */
    private static function step(SnapshotStep $published, SnapshotStep $draft): array
    {
        $changes = [];

        if ($draft->type->fixedAudience() === null && $published->audience !== $draft->audience) {
            $changes[] = 'Show to';
        }

        $was = GameFlowStepSettings::normalize($published->type, $published->settings);
        $is = GameFlowStepSettings::normalize($draft->type, $draft->settings);

        foreach (array_intersect(self::shownSettings($draft->type, $is), self::shownSettings($published->type, $was)) as $key) {
            // The rating groups a post asks are a set: the same groups in another order ask the same.
            $same = $key === 'ask_groups' ? self::groupSet($was[$key]) === self::groupSet($is[$key]) : $was[$key] === $is[$key];

            if (! $same) {
                $changes[] = self::SETTING_LABELS[$key];
            }
        }

        $empty = LocalizedText::of([]);

        foreach (array_intersect(self::shownTexts($draft->type, $is), self::shownTexts($published->type, $was)) as $column) {
            $changes[] = self::text($draft->type->texts()[$column]['label'], $published->texts[$column] ?? $empty, $draft->texts[$column] ?? $empty);
        }

        return array_values(array_unique(array_filter($changes)));
    }

    /**
     * The settings the Flow editor shows for a step with these settings, in
     * its order (filament.pages.games.flow.settings).
     *
     * @param  array<string, bool|int|float|string|null>  $settings  normalised
     * @return list<string>
     */
    private static function shownSettings(GameFlowStepType $type, array $settings): array
    {
        return match ($type) {
            GameFlowStepType::Landing => ['show_branding'],
            GameFlowStepType::Game => ['advance', ...($settings['advance'] === GameAdvanceMode::Auto->value ? ['advance_seconds'] : [])],
            GameFlowStepType::ResultPreview => ['show_partial', 'ask_signup', ...((bool) ($settings['ask_signup'] ?? false) ? ['not_now'] : [])],
            GameFlowStepType::EmailCapture => ['required', 'skip_known', 'consent_enabled'],
            GameFlowStepType::FullResult => ['share_enabled', 'guest_result', ...self::hiddenResultSettings($settings), 'onward', ...match ($settings['onward']) {
                GameOnward::Post->value => [...self::postSettings($settings), 'auto_open'],
                GameOnward::Page->value => self::pageSettings($settings),
                GameOnward::Feed->value => ['feed_sort'],
                default => ['signup'],
            }],
            GameFlowStepType::Feed => ['feed_sort'],
            GameFlowStepType::GoToPost => [...self::postSettings($settings), 'auto_open'],
            GameFlowStepType::GoToPage => self::pageSettings($settings),
            GameFlowStepType::NextGame => ['next_game_id'],
            GameFlowStepType::Duel => ['rungs', 'rematches', ...((int) $settings['rematches'] > 0 ? ['rematch_sets'] : []), 'gate', ...($settings['gate'] !== GameDuelGate::Never->value ? ['gate_mode'] : []), 'save_screens', 'share_buttons'],
            default => [],
        };
    }

    /**
     * @param  array<string, bool|int|float|string|null>  $settings
     * @return list<string>
     */
    private static function postSettings(array $settings): array
    {
        return [
            'post_target',
            ...($settings['post_target'] === GamePostTarget::Chosen->value ? ['post_id'] : []),
            'post_author', 'post_likes', 'post_votes', 'post_comments', 'ask_vote', 'ask_groups',
        ];
    }

    /**
     * @param  array<string, bool|int|float|string|null>  $settings
     * @return list<string>
     */
    private static function pageSettings(array $settings): array
    {
        return match ($settings['destination']) {
            GamePageDestination::Tag->value => ['destination', 'tag'],
            GamePageDestination::Page->value => ['destination', 'path'],
            GamePageDestination::Url->value => ['destination', 'url', 'new_tab'],
            default => ['destination', 'category'],
        };
    }

    /**
     * The texts the Flow editor shows for a step with these settings: all
     * its kind has, but a Full Result's — its sign-up texts while it signs up
     * in place, its way-on texts while it sends the visitor on — and a Result
     * Preview's: its button while it opens the result, its sign-up texts while
     * it asks for an account, Not now while guests may go on without one.
     *
     * @param  array<string, bool|int|float|string|null>  $settings  normalised
     * @return list<string>
     */
    private static function shownTexts(GameFlowStepType $type, array $settings): array
    {
        if ($type === GameFlowStepType::ResultPreview) {
            return self::previewTexts($settings);
        }

        if ($type !== GameFlowStepType::FullResult) {
            return array_keys($type->texts());
        }

        // A result hidden from guests shows the words of its lock too.
        $locked = ($settings['guest_result'] ?? null) === GameGuestResult::Hidden->value ? ['locked_title', 'locked_prompt', 'locked_more'] : [];

        return [...$locked, ...match (true) {
            $settings['onward'] !== GameOnward::Next->value => ['secondary_label', 'notice', 'button_label'],
            $settings['signup'] === GameSignupMode::Inline->value => ['title', 'body'],
            default => [],
        }];
    }

    /**
     * The settings of a Full Result hiding the result from guests, as its
     * editor shows them: what it offers, in its order, the post and the feed
     * among them with their own settings — unless the way on already shows
     * those — and Not now.
     *
     * @param  array<string, bool|int|float|string|null>  $settings  normalised
     * @return list<string>
     */
    private static function hiddenResultSettings(array $settings): array
    {
        if (($settings['guest_result'] ?? null) !== GameGuestResult::Hidden->value) {
            return [];
        }

        $offered = [];

        foreach (GameResultOffer::cases() as $offer) {
            $offered[] = $offer->setting();

            if ((bool) ($settings[$offer->setting()] ?? false) && $offer === GameResultOffer::Post && $settings['onward'] !== GameOnward::Post->value) {
                array_push($offered, ...self::postSettings($settings));
            }

            if ((bool) ($settings[$offer->setting()] ?? false) && $offer === GameResultOffer::Feed && $settings['onward'] !== GameOnward::Feed->value) {
                $offered[] = 'feed_sort';
            }
        }

        return ['lock_shows_score', 'lock_shows_profile', ...$offered, 'offer_order', 'offer_result', 'google_card'];
    }

    /**
     * A Result Preview's texts the Flow editor shows, in its order: the
     * headline and the teaser, then the button that opens the result, or,
     * asking for an account, the prompt and — while guests may go on
     * without one — Not now.
     *
     * @param  array<string, bool|int|float|string|null>  $settings  normalised
     * @return list<string>
     */
    private static function previewTexts(array $settings): array
    {
        if (! (bool) ($settings['ask_signup'] ?? false)) {
            return ['title', 'body', 'button_label'];
        }

        return ['title', 'body', 'notice', ...((bool) ($settings['not_now'] ?? true) ? ['secondary_label'] : [])];
    }

    /**
     * What changed in one round kept from the version to the draft.
     *
     * @return list<string>
     */
    private static function round(SnapshotRound $published, SnapshotRound $draft): array
    {
        $changes = [
            self::text('Question', $published->question, $draft->question),
            self::text('Description', $published->description, $draft->description),
            $published->mode !== $draft->mode ? 'Round mode' : null,
            $published->scored !== $draft->scored ? 'Play without points' : null,
            // The crowd's pick follows the votes; only a correct answer is an administrator's.
            $published->mode === GameRoundMode::Objective && $draft->mode === GameRoundMode::Objective && $published->answer !== $draft->answer ? 'Correct answer' : null,
        ];

        $positions = array_unique([...array_map(fn (SnapshotOption $option): int => $option->position, $draft->options), ...array_map(fn (SnapshotOption $option): int => $option->position, $published->options)]);
        sort($positions);

        foreach ($positions as $position) {
            $name = VersusRoundCheck::optionName($position);
            $was = $published->option($position);
            $is = $draft->option($position);

            if ($was === null || $is === null) {
                $changes[] = $name.($was === null ? ' added' : ' removed');

                continue;
            }

            $changes[] = match (true) {
                $was->source !== $is->source => $name.' · Picture from',
                $is->source === GameOptionSource::Post && $was->postId !== $is->postId => $name.' · Post',
                $is->source === GameOptionSource::Upload && $was->assetId !== $is->assetId => $name.' · Picture',
                default => null,
            };

            $label = self::text('Answer label', $was->label, $is->label);
            $changes[] = $label === null ? null : $name.' · '.$label;
        }

        $changes[] = self::text('Reveal message', $published->reveal, $draft->reveal);
        $changes[] = $published->showCrowd !== $draft->showCrowd ? 'Show each post’s upvote share' : null;

        return array_values(array_filter($changes));
    }

    /**
     * What changed in one result profile kept from the version to the draft.
     *
     * @return list<string>
     */
    private static function profile(SnapshotProfile $published, SnapshotProfile $draft): array
    {
        return array_values(array_filter([
            self::text('Name', $published->name, $draft->name),
            [$published->min, $published->max] !== [$draft->min, $draft->max] ? 'Score range' : null,
            self::text('Description', $published->description, $draft->description),
            $published->icon !== $draft->icon ? 'Badge' : null,
            self::text('Share text', $published->shareText, $draft->shareText),
            $published->shareAssetId !== $draft->shareAssetId ? 'Share image' : null,
        ]));
    }

    /** A text's label when it changed — “· translations” when its English did not — or null. */
    private static function text(string $label, LocalizedText $published, LocalizedText $draft): ?string
    {
        $was = $published->toArray();
        $is = $draft->toArray();
        ksort($was);
        ksort($is);

        return match (true) {
            $was === $is => null,
            $published->english() !== $draft->english() => $label,
            default => $label.' · translations',
        };
    }

    /**
     * Each step's name as the Flow editor gives it: its kind, and its place
     * when the flow has more than one step of that kind.
     *
     * @param  list<SnapshotStep>  $steps
     * @return array<string, string>
     */
    private static function stepNames(array $steps): array
    {
        $kinds = array_count_values(array_map(fn (SnapshotStep $step): string => $step->type->value, $steps));
        $names = [];

        foreach ($steps as $index => $step) {
            $names[$step->key] = $step->type->label().($kinds[$step->type->value] > 1 ? ' (step '.($index + 1).')' : '');
        }

        return $names;
    }

    /** @return list<string> the rating groups a post is asked, in one order */
    private static function groupSet(bool|int|float|string|null $groups): array
    {
        $keys = array_values(array_filter(array_map(trim(...), explode(',', (string) $groups)), fn (string $key): bool => $key !== ''));
        sort($keys);

        return $keys;
    }

    private static function profileName(SnapshotProfile $profile): string
    {
        $name = trim($profile->name->english());

        return 'Profile “'.($name !== '' ? $name : $profile->key).'”';
    }

    /**
     * Whether the items both lists keep stand in another order in the draft.
     *
     * @param  list<string>  $published  every key of the version, in its order
     * @param  list<string>  $kept  the keys the draft kept, in its order
     */
    private static function reordered(array $published, array $kept): bool
    {
        return array_values(array_intersect($published, $kept)) !== $kept;
    }

    /**
     * The keys of items keyed by their key, in order, as the strings they are.
     *
     * @param  array<array-key, mixed>  $keyed
     * @return list<string>
     */
    private static function keys(array $keyed): array
    {
        return array_map(strval(...), array_keys($keyed));
    }

    /**
     * @template T of SnapshotStep|SnapshotRound|SnapshotProfile
     *
     * @param  list<T>  $items
     * @return array<string, T>
     */
    private static function byKey(array $items): array
    {
        $keyed = [];

        foreach ($items as $item) {
            $keyed[$item->key] = $item;
        }

        return $keyed;
    }
}
