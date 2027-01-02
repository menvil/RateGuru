<?php

namespace App\Support\Games\Duel;

use App\Enums\GameAnswerOutcome;
use App\Enums\GameDuelPhase;
use App\Enums\GameDuelStatus;
use App\Enums\ShareProvider;
use App\Models\GameAttempt;
use App\Models\GameDuel;
use App\Models\MediaAsset;
use App\Models\User;
use App\Support\Games\Flow\DuelStepSettings;
use App\Support\Games\Play\GamePlayView;
use App\Support\Games\Play\GameShare;
use App\Support\Games\Play\GameVisitor;
use App\Support\Games\Play\ResultScore;
use App\Support\Games\Snapshot\GameVersionSnapshot;
use App\Support\Games\Snapshot\SnapshotDuel;
use App\Support\Games\Snapshot\SnapshotDuelSet;
use App\Support\Games\Snapshot\SnapshotRound;
use App\Support\Games\Snapshot\SnapshotStep;
use App\Support\Locale\LanguagePrefix;
use App\Support\Media\ResponsiveImage;
use App\Support\Sharing\ShareMetadata;
use App\Support\Urls\DisplayHost;
use Closure;
use Illuminate\Support\Collection;

/**
 * What the Duel's screens draw, in the player's language: the challenge on
 * the result, then the ladder, a fight, its win or loss, the gate before the
 * rival it stands before, and the ladder beaten. Each rival is drawn as a
 * player is — its @name and picture — the last one named the boss. Nothing
 * here decides anything: the fights and the version's frozen ladder did
 * (DuelLadderState).
 */
final class DuelPlayView
{
    /**
     * The challenge set into the result: the ladder's first rival, its
     * target and the texts that ask the player in.
     *
     * @return array<string, mixed>|null
     */
    public static function challenge(GameVersionSnapshot $snapshot, SnapshotStep $step, string $locale, ?Closure $betterThan = null): ?array
    {
        $ladder = $snapshot->duel;
        $first = $ladder?->rungs[0] ?? null;

        if ($ladder === null || $first === null) {
            return null;
        }

        $rival = self::rivals($ladder, [], 1)[0];
        $texts = new DuelTexts($step, $locale, count($ladder->rungs), 0, $betterThan);

        return [
            'rival' => $rival,
            'count' => count($ladder->rungs),
            'title' => $texts->text('challenge_title', $rival['name'], $rival['target']),
            'text' => $texts->text('challenge_text', $rival['name'], $rival['target']),
            'button' => $texts->text('challenge_button', $rival['name'], $rival['target']),
        ];
    }

    /**
     * The Duel's screen the attempt's fights lead to.
     *
     * @param  array<string, mixed>|null  $reveal  the pick just made in a fight, while its reveal is on screen
     * @param  int|null  $gateAfter  the won fight the guest went on from to the gate: the gate stays open while it is the last fight
     * @param  array<string, mixed>|null  $signup  the sign-up a guest's save block is drawn from
     * @param  array<string, mixed>  $roundSettings  the game's own round settings — how a reveal moves on — which a fight's rounds follow
     * @param  Closure(): array{slug: string, version: int, title: string, site: string, preview: bool}  $sharing  what a title's sharing links to — the game, the version by its number (0 for a draft), its title and the site's name — read only once a title is shown
     * @param  (Closure(): ?int)|null  $betterThan  the share of players the game's result beats, for a text's {percent} — read only where a text says it
     * @return array<string, mixed>|null
     */
    public static function screen(GameVersionSnapshot $snapshot, SnapshotStep $step, GameAttempt $attempt, GameVisitor $visitor, string $locale, ?array $reveal, ?int $gateAfter, ?array $signup, array $roundSettings, Closure $sharing, ?Closure $betterThan = null): ?array
    {
        $ladder = $snapshot->duel;

        if ($ladder === null) {
            return null;
        }

        $settings = DuelStepSettings::of($step->settings);
        // Loaded as they are here, or as a preview's unsaved attempt brought them along.
        $fights = $attempt->loadMissing('duels.answers')->duels;
        $state = DuelLadderState::ofAttempt($ladder, $settings, $fights, $attempt, $visitor);
        $hasAccount = DuelLadderState::hasAccount($attempt, $visitor);
        $wins = $fights->filter(fn (GameDuel $fight): bool => $fight->status === GameDuelStatus::Won)->count();
        $rivals = self::rivals($ladder, array_values($fights->all()));
        $last = $fights->last();
        // A reveal belongs to the fight it was picked in; the last pick of a fight stays on screen with it.
        $reveal = $reveal !== null && $last !== null && (int) ($reveal['duel'] ?? 0) === (int) $last->id ? $reveal : null;
        $phase = match (true) {
            $reveal !== null => GameDuelPhase::Round->value,
            $gateAfter !== null && $last !== null && $gateAfter === (int) $last->id && $state->gated => 'gate',
            default => $state->phase->value,
        };
        // A fight's rounds show none of the texts: the share is not read for them.
        $texts = new DuelTexts($step, $locale, count($ladder->rungs), $wins, $phase === GameDuelPhase::Round->value ? null : $betterThan);
        // The rival of the fight under way or just over — the first before any — and the one after it.
        $rival = $rivals[$last->rung ?? 0] ?? null;
        $next = $state->next !== null ? ($rivals[$state->next] ?? null) : null;
        // The target a fight's texts speak of: the last fight's own — the first rival's before any — and a rematch's on its set.
        $target = $last !== null ? (int) $last->target : (int) ($rival['target'] ?? 0);
        $rematchTarget = $state->rematch !== null && $last !== null ? ($ladder->set($state->rematch)?->matchesOf((int) $last->persona_user_id) ?? $target) : $target;
        $screen = match ($phase) {
            'ladder' => 'ladder',
            'won', 'champion' => 'win',
            'lost' => 'lose',
            'gate' => 'gate',
            default => null,
        };

        return [
            'phase' => $phase,
            'rivals' => $rivals,
            'rival' => $rival,
            'next' => $next,
            // The rival the ladder marks as the one to beat now.
            'at' => ($state->next ?? $last->rung ?? 0) + 1,
            'roundSettings' => $roundSettings,
            'fight' => $phase === GameDuelPhase::Round->value && $last !== null ? self::fight($ladder, $last, $rivals[$last->rung] ?? null, $reveal, $locale) : null,
            'outcome' => in_array($phase, ['won', 'lost', 'champion', 'gate'], true) && $last !== null ? self::outcome($ladder, $last) : null,
            'title' => in_array($phase, ['won', 'lost', 'champion'], true) && $last !== null ? self::title($ladder, $last, $settings, $locale, $sharing) : null,
            'rematchesLeft' => $state->phase === GameDuelPhase::Lost ? $state->rematchesLeft : 0,
            'gateSkips' => DuelLadderState::mayStart($state, $settings),
            // The gate always holds the save block; the other screens show it where the save reminder is ticked.
            'save' => ! $hasAccount && $signup !== null && $screen !== null && ($screen === 'gate' || in_array($screen, $settings->saveScreens, true))
                ? [...$signup, 'screen' => $screen]
                : null,
            'texts' => [
                'ladder_title' => $texts->text('ladder_title'),
                'win_title' => $texts->text('win_title', $rival['name'] ?? '', $target),
                'next_button' => $texts->text('next_button', $next['name'] ?? '', $next['target'] ?? 0),
                'lose_title' => $texts->text('lose_title', $rival['name'] ?? '', $target),
                'rematch_button' => $texts->text('rematch_button', $rival['name'] ?? '', $rematchTarget),
                'save_title' => $texts->text('save_title'),
                'save_text' => $texts->text('save_text'),
                'gate_title' => $texts->text('gate_title', $next['name'] ?? '', $next['target'] ?? 0),
                'gate_text' => $texts->text('gate_text', $next['name'] ?? '', $next['target'] ?? 0),
                'gate_skip' => $texts->text('gate_skip'),
                'champion_title' => $texts->text('champion_title'),
                'champion_text' => $texts->text('champion_text'),
            ],
        ];
    }

    /**
     * The ladder's rivals in order: name, picture, target and where the
     * player stands with each — beaten (with the score), or not yet.
     *
     * @param  list<GameDuel>  $fights
     * @param  int|null  $first  only the first this many rivals
     * @return list<array{place: int, persona: int, name: string, avatar: string|null, boss: bool, target: int, rounds: int, beaten: array{you: int, them: int}|null}>
     */
    private static function rivals(SnapshotDuel $ladder, array $fights, ?int $first = null): array
    {
        $rungs = array_slice($ladder->rungs, 0, $first);
        $users = User::query()->with('avatarAsset.variants')->whereIn('id', array_map(fn (array $rung): int => $rung['persona'], $rungs))->get()->keyBy('id');
        $count = count($ladder->rungs);
        $rivals = [];

        foreach ($rungs as $place => $rung) {
            $won = (new Collection($fights))->first(fn (GameDuel $fight): bool => $fight->rung === $place && $fight->status === GameDuelStatus::Won);

            $rivals[] = [
                'place' => $place + 1,
                'persona' => $rung['persona'],
                'name' => '@'.$rung['name'],
                'avatar' => $users->get($rung['persona'])?->resolved_avatar_url,
                'boss' => $count > 1 && $place === $count - 1,
                'target' => $rung['target'],
                'rounds' => count($ladder->set($rung['set'])->rounds ?? []),
                'beaten' => $won === null ? null : ['you' => $won->player_matches, 'them' => $won->target],
            ];
        }

        return $rivals;
    }

    /**
     * A fight on screen: its round as the game draws one, the score so far
     * and, once picked, the rival's pick in that round.
     *
     * @param  array<string, mixed>|null  $rival
     * @param  array<string, mixed>|null  $reveal
     * @return array<string, mixed>
     */
    private static function fight(SnapshotDuel $ladder, GameDuel $fight, ?array $rival, ?array $reveal, string $locale): array
    {
        $set = $ladder->set($fight->set_key);
        $rounds = $set->rounds ?? [];
        $outcomes = $fight->answers->mapWithKeys(fn ($answer): array => [(int) $answer->round_index => $answer->outcome->value])->all();
        $index = $reveal !== null ? (int) $reveal['round'] : $fight->rounds_answered;
        $round = GamePlayView::roundOf($rounds, $outcomes, $index, $reveal, $locale);
        $picks = $set?->persona($fight->persona_user_id ?? 0)->picks ?? [];
        $them = 0;

        foreach ($rounds as $position => $item) {
            if ($position < $fight->rounds_answered && self::matched($item, $picks[$item->key] ?? null)) {
                $them++;
            }
        }

        $shown = $rounds[$round['index']] ?? null;
        $pick = $shown !== null ? ($picks[$shown->key] ?? null) : null;

        return [
            ...$round,
            // The fight drawn: a pick counts in it only (PlaysDuel).
            'id' => (int) $fight->id,
            'rival' => $rival,
            'score' => ['you' => $fight->player_matches, 'them' => $them],
            // The rival's pick shows with the reveal, never before the player picks.
            'rivalPick' => $round['reveal'] !== null && $shown !== null ? ['position' => $pick, 'matched' => self::matched($shown, $pick), 'scored' => $shown->scored && $shown->answer !== null] : null,
        ];
    }

    /**
     * The fight just over: the player's matches against the rival's target,
     * and each pair as both played it.
     *
     * @return array{you: int, them: int, rows: list<array{pair: int, you: bool|null, them: bool|null}>}
     */
    private static function outcome(SnapshotDuel $ladder, GameDuel $fight): array
    {
        $set = $ladder->set($fight->set_key);
        $picks = $set?->persona($fight->persona_user_id ?? 0)->picks ?? [];
        $answers = $fight->answers->keyBy('round_index');
        $rows = [];

        foreach ($set->rounds ?? [] as $position => $round) {
            $scored = $round->scored && $round->answer !== null;
            $answer = $answers->get($position);

            $rows[] = [
                'pair' => $position + 1,
                'you' => $scored && $answer !== null ? $answer->outcome === GameAnswerOutcome::Correct : null,
                'them' => $scored ? self::matched($round, $picks[$round->key] ?? null) : null,
            ];
        }

        return ['you' => $fight->player_matches, 'them' => $fight->target, 'rows' => $rows];
    }

    /**
     * The title the fight just over won the player: the profile of its set
     * for their matches, drawn on the card a game's result is (its picture,
     * the fight's matches on the set, the address it goes out from), and its
     * sharing — the ways the step shows, each to the title's own page, counted
     * through the site's address where a provider goes by it; straight to the
     * provider in a preview or a draft.
     *
     * @param  Closure(): array{slug: string, version: int, title: string, site: string, preview: bool}  $sharing
     * @return array{name: string, description: string, icon: string, image: ResponsiveImage|null, score: string, byline: string, ways: list<string>, share: array{url: string, text: string, links: list<array{provider: string, label: string, url: string|null}>}}|null
     */
    private static function title(SnapshotDuel $ladder, GameDuel $fight, DuelStepSettings $settings, string $locale, Closure $sharing): ?array
    {
        $set = $ladder->set($fight->set_key);

        if ($set === null) {
            return null;
        }

        $profile = $set->profileFor($fight->player_matches);

        if ($profile === null) {
            return null;
        }

        $context = $sharing();
        $route = ['slug' => $context['slug'], 'version' => $context['version'], 'set' => SnapshotDuelSet::idOf($fight->set_key), 'profile' => $profile->key];
        // Shared plain, like every share, whichever language edition the page is drawn in.
        $url = app(LanguagePrefix::class)->plain(fn (): string => $context['version'] > 0 ? route('games.duel-result', $route) : route('games.play', ['slug' => $context['slug']]));
        $text = GameShare::text($profile, $locale, $context['title']);
        $links = GameShare::links(
            new ShareMetadata(title: $context['title'], shareText: $text, description: $text, url: $url, imageUrl: null, siteName: $context['site']),
            $context['preview'] || $context['version'] === 0,
            fn (ShareProvider $provider): string => route('games.duel-share', [...$route, 'provider' => $provider->value]),
            $settings->shareButtons,
        );
        $providers = array_column($links, 'provider');
        $shareImage = $profile->shareAssetId !== null ? MediaAsset::query()->with('variants')->find($profile->shareAssetId) : null;
        $scored = $set->scoredRoundCount();

        return [
            'name' => $profile->name->in($locale),
            'description' => $profile->description->in($locale),
            'icon' => $profile->icon,
            // The profile's share image on the card; the view puts the game's cover, or the profile's sign, where it has none.
            'image' => GamePlayView::image($shareImage, GamePlayView::RESULT_CARD_SIZES),
            // Read as a game's result is: each match worth the set's points.
            'score' => ResultScore::line($fight->player_matches, $scored, $set->scoresByCrowdOnly(), $set->pointsPerRound, $fight->player_matches * $set->pointsPerRound, $scored * $set->pointsPerRound, $locale),
            // The title's page names nobody: the card names the address it goes out from.
            'byline' => DisplayHost::of($url),
            // The ways there are to show: the copy and the device's sheet, and the providers left on.
            'ways' => array_values(array_filter($settings->shareButtons, fn (string $way): bool => in_array($way, ['share', 'link'], true) || in_array($way, $providers, true))),
            'share' => ['url' => $url, 'text' => $text, 'links' => $links],
        ];
    }

    /** Whether a pick matched the round's frozen answer, in a round that scores. */
    private static function matched(SnapshotRound $round, ?int $pick): bool
    {
        return $round->scored && $round->answer !== null && $pick === $round->answer;
    }
}
