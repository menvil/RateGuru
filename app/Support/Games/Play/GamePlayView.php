<?php

namespace App\Support\Games\Play;

use App\Enums\GameAnswerOutcome;
use App\Enums\GameAttemptStatus;
use App\Enums\GameFlowStepType;
use App\Enums\GamePageDestination;
use App\Enums\GameResultOffer;
use App\Enums\GameRoundMode;
use App\Enums\GameStatus;
use App\Enums\ImageOrientation;
use App\Enums\MediaVariantName;
use App\Enums\PostImageContext;
use App\Enums\ShareProvider;
use App\Enums\SocialProvider;
use App\Models\Game;
use App\Models\GameAnswer;
use App\Models\GameAttempt;
use App\Models\GameVersion;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Models\User;
use App\Queries\Games\GameOnwardQuery;
use App\Queries\Games\GameResultPercentileQuery;
use App\Queries\Games\GameTrafficQuery;
use App\Support\Auth\GoogleSignInButton;
use App\Support\Auth\SocialProviderAvailability;
use App\Support\Games\Duel\DuelPlayView;
use App\Support\Games\Duel\DuelSaveBlock;
use App\Support\Games\Flow\GameFlowRunner;
use App\Support\Games\Scoring\GameScorer;
use App\Support\Games\Snapshot\GameVersionSnapshot;
use App\Support\Games\Snapshot\SnapshotOption;
use App\Support\Games\Snapshot\SnapshotRound;
use App\Support\Games\Snapshot\SnapshotStep;
use App\Support\Locale\IsolatedTranslation;
use App\Support\Locale\LanguagePrefix;
use App\Support\Locale\LocalNumber;
use App\Support\Media\ImageOrientationClassifier;
use App\Support\Media\PostImagePresenter;
use App\Support\Media\ResponsiveImage;
use App\Support\Seo\AdultContent;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\Sharing\ShareMetadata;
use App\Support\Translations\TranslatableField;
use App\Support\Urls\DisplayHost;
use Closure;
use Illuminate\Support\HtmlString;

/**
 * Everything the game page draws for the step on screen, in the visitor's
 * language: the round and its pictures, the reveal of a pick, the result and
 * its sharing, the texts of every other step with the player's numbers put
 * in. Nothing here decides anything — the attempt and the version's snapshot
 * already did.
 */
final readonly class GamePlayView
{
    /** Pictures of a pair sit side by side from the smallest screens up. */
    // A pair's pictures take half the round on a phone and up to about half the screen above it.
    private const PAIR_SIZES = '(max-width: 639px) 50vw, 45vw';

    /** The result's card (x-games.result-card) takes the screen's width on a phone and its column above it. */
    public const RESULT_CARD_SIZES = '(max-width: 767px) 100vw, 640px';

    /**
     * @param  array<string, mixed>  $data
     */
    private function __construct(
        public string $state,
        public string $pageTitle,
        public array $data,
    ) {}

    public static function unavailable(Game $game, string $reason): self
    {
        // No version to read the title from: the game's own, in the visitor's language where it is translated.
        return new self('unavailable', TranslatableField::resolve($game->title_translations, (string) $game->title), [
            'game' => self::gameData($game, 0, null, app()->getLocale()),
            'reason' => $reason,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $reveal
     * @param  ImageOrientation|null  $shape  every pair's frames in one shape, for a preview of how pictures of that shape sit
     * @param  array<string, array{src: string, width: int|null, height: int|null}>  $pictures  pictures a preview shows in options' places, by "round index:option position" — chosen in the editor, not stored yet
     * @param  bool  $revealed  a preview's guest chose to see a result its Full Result hides (a play's attempt keeps that itself)
     */
    public static function of(Game $game, int $versionId, GameVersionSnapshot $snapshot, string $stepKey, ?GameAttempt $attempt, ?array $reveal, GameVisitor $visitor, string $locale, ?Game $nextGame, bool $hasNext, bool $preview = false, ?ImageOrientation $shape = null, array $pictures = [], ?int $gateAfter = null, bool $revealed = false): self
    {
        $title = $snapshot->title->in($locale);
        $gameData = self::gameData($game, $versionId, $snapshot, $locale);
        $step = $snapshot->step($stepKey);

        // A post the version shows has left the site: nothing of it is shown.
        if (! $preview && app(GameTrafficQuery::class)->unplayableVersionIds([$versionId]) !== []) {
            return new self('unavailable', $title, ['game' => $gameData, 'reason' => 'unavailable']);
        }

        if ($step === null) {
            return new self('end', $title, [
                'game' => $gameData,
                'canReplay' => $preview || $game->status === GameStatus::Live,
            ]);
        }

        $result = $attempt !== null && $attempt->status === GameAttemptStatus::Completed ? self::result($game, $versionId, $snapshot, $attempt, $visitor, $locale, $preview) : null;
        // The share of players the result beats: read only where it is said — the result card, or a Duel text with {percent} — and once, however many texts say it.
        $share = false;
        $betterThan = function () use (&$share, $result, $versionId, $snapshot): ?int {
            if ($share === false) {
                $share = $result !== null ? self::betterThan($versionId, $snapshot, $result['matches']) : null;
            }

            return $share;
        };

        // Kept from a guest, the result is drawn nowhere from its Full Result on, nor named in any text: the numbers alone stay.
        $kept = self::resultKept($snapshot, $step, $visitor, $attempt, $revealed);

        // A ranking says what the score would: read only where the card is drawn, which shows the score whenever it is.
        if ($result !== null && ! $kept && $step->type === GameFlowStepType::FullResult) {
            $result['betterThan'] = $betterThan();
        }

        $shown = self::texts($step, $locale, $kept && $result !== null ? [...$result, 'profile' => null] : $result, $title);
        $signup = self::signup($game, $step, $visitor, $snapshot);
        $duel = self::duel($game, $versionId, $snapshot, $step, $attempt, $visitor, $locale, $reveal, $gateAfter, $preview, $betterThan);
        $canReplay = $preview || $game->status === GameStatus::Live;
        // A guest who has not chosen to see it meets the lock: the result itself is not drawn.
        $locked = $kept && $step->type === GameFlowStepType::FullResult && $step->draft()->hidesResult()
            ? self::locked($game, $step, $shown, $snapshot, $attempt, $visitor, $preview, $result, $duel, $canReplay)
            : null;

        if ($locked !== null && $signup !== null) {
            $signup['folded'] = true;
        }

        return new self('step', $title, [
            'game' => $gameData,
            'type' => $step->type->value,
            // Plain, as they are shared and checked; drawn as shown.
            'texts' => array_map(fn (StepText $text): string => $text->text, $shown),
            'shown' => $shown,
            'settings' => $step->settings,
            'round' => $step->type === GameFlowStepType::Game ? self::round($snapshot, $attempt, $reveal, $locale, $shape, $pictures) : null,
            'result' => $kept ? null : $result,
            'locked' => $locked,
            'signup' => $signup,
            'duel' => $duel,
            'onward' => self::onward($game, $step, $shown, $snapshot, $attempt, $visitor, $preview),
            'preview' => $preview,
            'authenticated' => ! $visitor->isAnonymous(),
            // The other game's own title, as it stands, in the player's language where it is translated.
            'nextGame' => $nextGame === null ? null : ['title' => TranslatableField::resolve($nextGame->title_translations, (string) $nextGame->title, $locale), 'slug' => $nextGame->slug],
            'canReplay' => $canReplay,
            'stepKey' => $step->key,
            'hasNext' => $hasNext,
        ]);
    }

    /**
     * Where the step sends the visitor on into the site, when it does — Go to
     * Post, Go to Page, Go to Feed, or Full Result going on to a post or the
     * feed: the prompt's texts, with the player's numbers put in as in every
     * step's (the site's own when the flow left them empty, as a version
     * published before they existed did), the post it leads to, whether it
     * opens by itself, and another site's address when it opens in a tab of
     * its own. The site's own texts keep the page's direction, the site's
     * name in them read its own way.
     *
     * @param  array<string, StepText>  $texts  the step's texts in the visitor's language, the player's numbers put in
     * @return array{kind: string, title: StepText, text: StepText, button: StepText, post: array{title: string, image: ResponsiveImage|null, author: string|null, votes: int|null, likes: int|null, comments: int|null}|null, autoOpen: bool, newTab: bool, href: string|null}|null
     */
    private static function onward(Game $game, SnapshotStep $step, array $texts, GameVersionSnapshot $snapshot, ?GameAttempt $attempt, GameVisitor $visitor, bool $preview, ?string $offered = null): ?array
    {
        $draft = $step->draft();

        // A post a hidden result offers a guest is drawn as the way on to a post is, and never opens by itself;
        // in the site's own words unless the step's way on is that post, whose words it then has.
        if ($offered !== null && $draft->onward()->value !== $offered) {
            $texts = [];
        }

        $kind = $offered ?? match (true) {
            $draft->sendsToPage() => 'page',
            $draft->sendsToPost() => 'post',
            $draft->sendsToFeed() => 'feed',
            default => null,
        };

        if ($kind === null) {
            return null;
        }

        $result = $step->type === GameFlowStepType::FullResult;
        $text = fn (string $column, string|HtmlString $fallback): StepText => isset($texts[$column]) && ! $texts[$column]->isEmpty() ? $texts[$column] : StepText::own($fallback);
        $site = app(ProjectSettingsManager::class)->current()->siteName();
        [$title, $body, $button] = match ($kind) {
            'post' => [
                $text($result ? 'secondary_label' : 'title', __('games.play.onward_post_title')),
                $text($result ? 'notice' : 'body', __('games.play.onward_post_text')),
                $text('button_label', __('games.play.onward_post_button')),
            ],
            'feed' => [
                $text($result ? 'secondary_label' : 'title', __('games.play.onward_feed_title')),
                $text($result ? 'notice' : 'body', __('games.play.onward_feed_text')),
                $text('button_label', IsolatedTranslation::line('games.play.onward_feed_button', ['site' => $site])),
            ],
            default => [$text($result ? 'secondary_label' : 'title', ''), $result ? $text('notice', '') : StepText::own(''), $text('button_label', __('games.play.continue'))],
        };

        $post = null;

        if ($kind === 'post') {
            $found = app(GameOnwardQuery::class)->post($draft, $snapshot, $attempt, $visitor->userId);
            $asset = $found?->image_asset_id === null ? null : MediaAsset::query()->with('variants')->find($found->image_asset_id);
            $show = fn (string $key): bool => (bool) $draft->setting($key);
            $post = $found === null ? null : [
                'title' => (string) $found->title,
                'image' => self::image($asset, '(max-width: 767px) 100vw, 640px'),
                'author' => $show('post_author') ? $found->user?->username : null,
                'votes' => $show('post_votes') ? (int) $found->upvotes_count + (int) $found->downvotes_count : null,
                'likes' => $show('post_likes') ? (int) $found->upvotes_count : null,
                'comments' => $show('post_comments') && (int) $found->comments_count > 0 ? (int) $found->comments_count : null,
            ];
        }

        $newTab = $kind === 'page' && $draft->destination() === GamePageDestination::Url && (bool) $draft->setting('new_tab');

        return [
            'kind' => $kind,
            'title' => $title,
            'text' => $body,
            'button' => $button,
            'post' => $post,
            'autoOpen' => $offered === null && $kind === 'post' && $post !== null && ! $preview && (bool) $draft->setting('auto_open') && $attempt?->onward_at === null,
            'newTab' => $newTab,
            'href' => $newTab ? app(GameOnwardQuery::class)->externalAddress((string) $draft->setting('url'), $game, $attempt) : null,
        ];
    }

    /**
     * Whether the result is kept from this visitor on this step: a guest who
     * has not chosen to see it, on or after a Full Result that hides it.
     */
    private static function resultKept(GameVersionSnapshot $snapshot, SnapshotStep $step, GameVisitor $visitor, ?GameAttempt $attempt, bool $revealed): bool
    {
        if (! $visitor->isAnonymous() || $revealed || $attempt?->result_revealed_at !== null) {
            return false;
        }

        return GameFlowRunner::hiddenResultAt($snapshot->flowSteps(), $step->key) !== null;
    }

    /**
     * A Full Result that keeps the result from a guest until they sign up: the
     * headline — the step's own line when it has one, with the player's
     * numbers under it while the lock shows the score; without one, the
     * numbers, or the site's line while it does not — the profile's name in
     * the lock where the step shows it, the prompt over the sign-up, then what the step offers them meanwhile under
     * its "Not now?", in its order and only what can be offered here (the
     * Duel's challenge when a Duel follows, a post when there is one, a replay
     * while the game is live), and the result without an account when the
     * step lets them have it; and whether Google's sign-in card is offered by
     * itself.
     *
     * @param  array<string, StepText>  $texts
     * @param  array<string, mixed>|null  $result
     * @param  array<string, mixed>|null  $duel
     * @return array{headline: StepText, score: StepText|null, profile: string|null, prompt: StepText, more: StepText, offers: list<array{kind: string, onward?: array<string, mixed>|null, button?: StepText}>, notNow: StepText|null, googleCard: bool}
     */
    private static function locked(Game $game, SnapshotStep $step, array $texts, GameVersionSnapshot $snapshot, ?GameAttempt $attempt, GameVisitor $visitor, bool $preview, ?array $result, ?array $duel, bool $canReplay): array
    {
        $draft = $step->draft();
        $text = fn (string $key, string|HtmlString $fallback): StepText => isset($texts[$key]) && ! $texts[$key]->isEmpty() ? $texts[$key] : StepText::own($fallback);
        $score = $draft->lockShowsScore() && $result !== null
            ? StepText::own(ResultScore::matches((int) $result['matches'], (int) $result['scored'], (bool) $result['byCrowd']))
            : null;
        // The step's own headline leads whenever it has one, the numbers under it; without one, the numbers lead, or the site's line.
        $own = isset($texts['locked_title']) && ! $texts['locked_title']->isEmpty() ? $texts['locked_title'] : null;
        $headline = $own ?? $score ?? StepText::own(__('games.play.locked_ready'));
        $offers = [];

        foreach ($draft->offers() as $offer) {
            $offers[] = match ($offer) {
                GameResultOffer::Duel => $duel !== null ? ['kind' => 'duel'] : null,
                GameResultOffer::Post => ($onward = self::onward($game, $step, $texts, $snapshot, $attempt, $visitor, $preview, 'post'))['post'] !== null
                    ? ['kind' => 'post', 'onward' => $onward]
                    : null,
                GameResultOffer::Feed => ['kind' => 'feed', 'button' => StepText::own(IsolatedTranslation::line('games.play.onward_feed_button', ['site' => app(ProjectSettingsManager::class)->current()->siteName()]))],
                GameResultOffer::Replay => $canReplay ? ['kind' => 'replay'] : null,
            };
        }

        return [
            'headline' => $headline,
            'score' => $own !== null ? $score : null,
            // The profile's name in the lock, where the step shows it before the guest signs up: the rest stays locked.
            'profile' => $draft->lockShowsProfile() && is_string($result['profile']['name'] ?? null) ? $result['profile']['name'] : null,
            'prompt' => $text('locked_prompt', __('games.play.result_signup_prompt')),
            'more' => $text('locked_more', __('games.play.locked_more')),
            'offers' => array_values(array_filter($offers)),
            'notNow' => $draft->offersResult() ? StepText::own(__('games.play.result_not_now')) : null,
            // Google's sign-in card offered by itself as the lock shows, where the step asks for it and the button is on.
            'googleCard' => ! $preview && $visitor->isAnonymous() && (bool) $draft->setting('google_card') && app(GoogleSignInButton::class)->enabled(),
        ];
    }

    /**
     * The sign-up set into a step for an anonymous visitor — the Registration
     * step's own, Full Result's while it asks for sign-up there, or Result
     * Preview's while it asks before the result: the page a registration
     * comes back to, and the providers the site signs people up with right now.
     *
     * A version with a Duel asks on its result as the Duel asks on its
     * screens, with the save block (DuelSaveBlock; `screen` names where it
     * stands), and only while the Duel's save reminder includes the result.
     * Result Preview draws it as short (`folded`): the providers, then
     * Continue with email, which opens the email form in place.
     *
     * @return array{returnTo: string, providers: list<SocialProvider>, screen: string|null, folded: bool}|null
     */
    private static function signup(Game $game, SnapshotStep $step, GameVisitor $visitor, GameVersionSnapshot $snapshot): ?array
    {
        $steps = $snapshot->flowSteps();
        $draft = $step->draft();

        // Sent on into the site, Full Result asks for no sign-up: voting there does.
        if (! $visitor->isAnonymous() || ! DuelSaveBlock::asksForAccount($draft, $steps)) {
            return null;
        }

        return [
            'returnTo' => self::returnPath($game),
            'providers' => app(SocialProviderAvailability::class)->available(),
            'screen' => DuelSaveBlock::screenOf($draft, $steps),
            'folded' => $draft->type === GameFlowStepType::ResultPreview,
        ];
    }

    /**
     * Where a sign-up started on the game comes back to: the game's page, in
     * the language edition it is drawn in. The path of its whole address: a
     * relative route names the plain path on the page's own request — Laravel
     * takes the request's base URL, where the edition is mounted, off it — and
     * the edition's on a Livewire update.
     */
    private static function returnPath(Game $game): string
    {
        return (string) parse_url(route('games.play', ['slug' => $game->slug]), PHP_URL_PATH);
    }

    /** The share of players a result beats, once a version has players to compare with (GameResultPercentileQuery). */
    private static function betterThan(int $versionId, GameVersionSnapshot $snapshot, int $matches): ?int
    {
        $version = $versionId > 0 ? GameVersion::query()->find($versionId) : null;

        return $version === null ? null : app(GameResultPercentileQuery::class)->betterThan($version, $snapshot, $matches);
    }

    /**
     * A Duel's part of the step: its challenge on the result while the
     * player can take it up, or the Duel's own screen — a preview's from the
     * fights it keeps in memory.
     *
     * @param  array<string, mixed>|null  $reveal
     * @param  Closure(): ?int  $betterThan
     * @return array<string, mixed>|null
     */
    private static function duel(Game $game, int $versionId, GameVersionSnapshot $snapshot, SnapshotStep $step, ?GameAttempt $attempt, GameVisitor $visitor, string $locale, ?array $reveal, ?int $gateAfter, bool $preview, Closure $betterThan): ?array
    {
        if ($attempt === null || ! $attempt->isCompleted() || $snapshot->duel === null) {
            return null;
        }

        if ($step->type === GameFlowStepType::Duel) {
            $signup = [
                'returnTo' => self::returnPath($game),
                'providers' => app(SocialProviderAvailability::class)->available(),
            ];
            $gameStep = GameFlowRunner::ofType($snapshot->flowSteps(), GameFlowStepType::Game);
            // Read only when a title is shown, not on every pick of a fight.
            $sharing = fn (): array => [
                'slug' => $game->slug,
                'version' => (int) $game->versions()->whereKey($versionId)->value('number'),
                'title' => $snapshot->title->in($locale),
                'site' => app(ProjectSettingsManager::class)->current()->siteName(),
                'preview' => $preview,
            ];

            return DuelPlayView::screen($snapshot, $step, $attempt, $visitor, $locale, $reveal, $gateAfter, $signup, $gameStep !== null ? $gameStep->settings : [], $sharing, $betterThan);
        }

        // The Duel stands right after the result (GameFlowValidator), shown by audience alone.
        $at = array_search($step, $snapshot->steps, true);
        $duelStep = $step->type === GameFlowStepType::FullResult && is_int($at) ? ($snapshot->steps[$at + 1] ?? null) : null;

        return $duelStep?->type === GameFlowStepType::Duel && $duelStep->audience->includes($visitor->audience)
            ? DuelPlayView::challenge($snapshot, $duelStep, $locale, $betterThan)
            : null;
    }

    /** @return array<string, mixed> */
    private static function gameData(Game $game, int $versionId, ?GameVersionSnapshot $snapshot, string $locale = 'en'): array
    {
        $settings = app(ProjectSettingsManager::class)->current();
        $coverId = $snapshot?->coverAssetId;
        $cover = $coverId !== null ? MediaAsset::query()->with('variants')->find($coverId) : null;

        return [
            'id' => (int) $game->id,
            'slug' => $game->slug,
            'title' => $snapshot?->title->in($locale) ?? TranslatableField::resolve($game->title_translations, (string) $game->title, $locale),
            'description' => $snapshot?->description->in($locale) ?? TranslatableField::resolve($game->description_translations, (string) $game->description, $locale),
            'site' => $settings->siteName(),
            'cover' => self::image($cover, '(max-width: 767px) 100vw, 720px'),
            // The game's own link, shared: its cover, never a post's picture.
            'ogImage' => $cover !== null && ! $cover->trashed() ? app(PostImagePresenter::class)->openGraphAsset($cover) : null,
            // Its canonical link and its card's: the plain address, whichever language edition the page is drawn in.
            'url' => app(LanguagePrefix::class)->plain(fn (): string => route('games.play', ['slug' => $game->slug])),
            'versionId' => $versionId,
            'roundCount' => $snapshot?->roundCount() ?? 0,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $result
     * @return array<string, StepText>
     */
    private static function texts(SnapshotStep $step, string $locale, ?array $result, string $gameTitle): array
    {
        // As the player's language writes a number.
        $numbers = [
            '{matches}' => LocalNumber::format((int) ($result['matches'] ?? 0), $locale),
            '{total}' => LocalNumber::format((int) ($result['scored'] ?? 0), $locale),
            '{score}' => LocalNumber::format((int) ($result['score'] ?? 0), $locale),
            '{max}' => LocalNumber::format((int) ($result['max'] ?? 0), $locale),
        ];
        // Written in the admin too: each reads its own way in the step's text.
        $names = [
            '{profile}' => (string) ($result['profile']['name'] ?? ''),
            '{game}' => $gameTitle,
        ];
        $texts = [];

        foreach (array_keys($step->type->texts()) as $column) {
            $texts[$column] = StepText::written($step->text($column, $locale), $names, $numbers);
        }

        return $texts;
    }

    /**
     * @param  array<string, mixed>|null  $reveal
     * @param  array<string, array{src: string, width: int|null, height: int|null}>  $pictures
     * @return array<string, mixed>
     */
    private static function round(GameVersionSnapshot $snapshot, ?GameAttempt $attempt, ?array $reveal, string $locale, ?ImageOrientation $shape, array $pictures): array
    {
        $outcomes = $attempt === null ? [] : $attempt->answers->mapWithKeys(fn ($answer): array => [(int) $answer->round_index => $answer->outcome->value])->all();
        $index = $reveal !== null ? (int) $reveal['round'] : ($attempt === null ? 0 : $attempt->rounds_answered);

        return self::roundOf($snapshot->rounds, $outcomes, $index, $reveal, $locale, $shape, $pictures);
    }

    /**
     * A round on screen among its rounds — the game's, or a Duel fight's set:
     * its pair, the picks so far by outcome, and the reveal of the pick just
     * made.
     *
     * @param  list<SnapshotRound>  $rounds
     * @param  array<int, string>  $outcomes  the outcome of each round answered, by its index
     * @param  array<string, mixed>|null  $reveal
     * @param  array<string, array{src: string, width: int|null, height: int|null}>  $pictures
     * @return array<string, mixed>
     */
    public static function roundOf(array $rounds, array $outcomes, int $index, ?array $reveal, string $locale, ?ImageOrientation $shape = null, array $pictures = []): array
    {
        $index = min($index, max(0, count($rounds) - 1));
        $round = $rounds[$index] ?? null;
        $next = $rounds[$index + 1] ?? null;
        $assetIds = array_values(array_filter([
            ...array_map(fn ($option) => $option->assetId, $round === null ? [] : $round->options),
            ...array_map(fn ($option) => $option->assetId, $next === null ? [] : $next->options),
        ]));
        $assets = MediaAsset::query()->with('variants')->whereIn('id', $assetIds)->get()->keyBy('id');
        $progress = [];
        // An option's picture as its round draws it: the one chosen in the editor, or its own.
        $picture = fn (int $at, SnapshotOption $option): ?ResponsiveImage => isset($pictures[$at.':'.$option->position])
            ? new ResponsiveImage($pictures[$at.':'.$option->position]['src'], null, null, $pictures[$at.':'.$option->position]['width'], $pictures[$at.':'.$option->position]['height'], adult: AdultContent::notKnownSafe($assets->get((int) $option->assetId)))
            : self::image($assets->get((int) $option->assetId), self::PAIR_SIZES);

        foreach (array_keys($rounds) as $position) {
            $progress[] = match (true) {
                isset($outcomes[$position]) => $outcomes[$position],
                $position === $index => 'current',
                default => 'todo',
            };
        }

        $pairShape = $shape ?? self::pairShape($round === null ? [] : array_map(fn ($option): ?ImageOrientation => self::pictureOrientation($pictures[$index.':'.$option->position] ?? null) ?? self::orientation($assets->get((int) $option->assetId)), $round->options));

        return [
            'index' => $index,
            'total' => count($rounds),
            'question' => $round?->question->in($locale) ?? '',
            'description' => $round?->description->in($locale) ?? '',
            'scored' => $round === null || $round->scored,
            'shape' => $pairShape->value,
            'widest' => $round === null ? null : self::widest($pairShape, array_map(fn ($option): ?array => self::largest($assets->get((int) $option->assetId), $pictures[$index.':'.$option->position] ?? null), $round->options)),
            'options' => $round === null ? [] : array_map(fn ($option): array => [
                'position' => $option->position,
                'label' => $option->label->in($locale),
                'image' => $picture($index, $option),
            ], $round->options),
            // The next pair's pictures, for the page to fetch while this one is on screen.
            'preload' => $next === null ? [] : array_values(array_filter(array_map(fn ($option): ?ResponsiveImage => $picture($index + 1, $option), $next->options))),
            'progress' => $progress,
            'reveal' => $reveal === null || $round === null ? null : self::reveal($round, $reveal, $locale),
        ];
    }

    /**
     * @param  array<string, mixed>  $reveal
     * @return array<string, mixed>
     */
    private static function reveal(SnapshotRound $round, array $reveal, string $locale): array
    {
        $site = app(ProjectSettingsManager::class)->current()->siteName();
        $outcome = GameAnswerOutcome::from((string) $reveal['outcome']);
        $crowd = $round->mode === GameRoundMode::Crowd && $round->scored;
        $shares = $crowd && $round->showCrowd
            ? array_combine(array_map(fn ($option) => $option->position, $round->options), array_map(fn ($option) => $option->displayShare(), $round->options))
            : [];

        $picked = $round->option((int) $reveal['position'])?->displayShare();
        $other = $round->option(1 - (int) $reveal['position'])?->displayShare();

        $verdict = match (true) {
            $outcome === GameAnswerOutcome::Neutral => __('games.play.verdict_neutral'),
            $crowd && $outcome === GameAnswerOutcome::Correct => __('games.play.verdict_match'),
            $crowd => __('games.play.verdict_differ'),
            $outcome === GameAnswerOutcome::Correct => __('games.play.verdict_correct'),
            default => __('games.play.verdict_incorrect'),
        };

        return [
            'position' => (int) $reveal['position'],
            'answer' => $outcome === GameAnswerOutcome::Neutral ? null : $round->answer,
            'outcome' => $outcome->value,
            'shares' => $shares,
            'crowd' => $crowd,
            'verdict' => $verdict,
            'detail' => $shares !== [] && $picked !== null && $other !== null
                ? __('games.play.shares_detail', ['picked' => self::percent($picked), 'other' => self::percent($other), 'site' => $site])
                : '',
            'message' => $round->reveal->in($locale),
            'last' => (bool) $reveal['last'],
        ];
    }

    /** @return array<string, mixed> */
    private static function result(Game $game, int $versionId, GameVersionSnapshot $snapshot, GameAttempt $attempt, GameVisitor $visitor, string $locale, bool $preview): array
    {
        $outcomes = array_values($attempt->answers->sortBy('round_index')->map(fn (GameAnswer $answer): GameAnswerOutcome => $answer->outcome)->all());
        $result = GameScorer::result($snapshot, $outcomes);
        $profile = $attempt->profile_key !== null ? $snapshot->profile($attempt->profile_key) : $result->profile;
        $title = $snapshot->title->in($locale);
        $site = app(ProjectSettingsManager::class)->current()->siteName();
        $versionNumber = (int) $game->versions()->whereKey($versionId)->value('number');
        // The player's own name on the card while they have an account: the
        // attempt's owner, nobody while a played attempt is still a guest's —
        // whoever is signed in now, as its shared page names nobody — or in a
        // preview, whose attempt is never saved, the administrator's as a
        // logged-in player.
        $userId = $attempt->exists ? $attempt->user_id : $visitor->userId;
        $player = PlayerHandle::of($userId !== null ? User::query()->find($userId) : null);
        $own = $player !== null && $attempt->exists && $profile !== null;
        // A share to a provider goes by the attempt, so it is counted on it;
        // the attempt's address shares the profile's page while it names nobody.
        $played = $attempt->exists && $profile !== null;
        // Shared plain, like every share, whichever language edition the page is drawn in.
        $shareUrl = app(LanguagePrefix::class)->plain(fn (): string => match (true) {
            $own => route('games.player-result', ['slug' => $game->slug, 'attempt' => $attempt->public_id]),
            $profile !== null && $versionNumber > 0 => route('games.result', ['slug' => $game->slug, 'version' => $versionNumber, 'profile' => $profile->key]),
            default => route('games.play', ['slug' => $game->slug]),
        });
        $shareText = $profile !== null
            ? GameShare::text($profile, $locale, $title)
            : $title;
        $shareImage = $profile?->shareAssetId !== null ? MediaAsset::query()->with('variants')->find($profile->shareAssetId) : null;

        return [
            'matches' => (int) ($attempt->matches ?? $result->matches),
            'scored' => $result->scored,
            'score' => (int) ($attempt->score ?? $result->score),
            'max' => (int) $attempt->max_score,
            'points' => $snapshot->pointsPerRound,
            'byCrowd' => $snapshot->scoresByCrowdOnly(),
            'profile' => $profile === null ? null : [
                'key' => $profile->key,
                'name' => $profile->name->in($locale),
                'description' => $profile->description->in($locale),
                'icon' => $profile->icon,
                'image' => self::image($shareImage, self::RESULT_CARD_SIZES),
            ],
            'share' => [
                'url' => $shareUrl,
                // What the card names after the score: the player, or the site.
                'byline' => $player ?? DisplayHost::of($shareUrl),
                'text' => $shareText,
                'links' => self::shareLinks($game, $versionNumber, $profile?->key, $played ? $attempt->public_id : null, $shareUrl, $shareText, $title, $site, $preview),
            ],
            // Signed up or in from this attempt: the name is on the card now.
            'named' => $player !== null && $attempt->account_outcome !== null ? $player : null,
        ];
    }

    /**
     * Each provider's link: through the share counter while the share is of a
     * played result; straight to the provider in a preview — the admin's or a
     * test link's — which counts nothing.
     *
     * @return list<array{provider: string, label: string, url: string|null}>
     */
    private static function shareLinks(Game $game, int $versionNumber, ?string $profileKey, ?string $attemptId, string $url, string $text, string $title, string $site, bool $preview): array
    {
        return GameShare::links(
            new ShareMetadata(title: $title, shareText: $text, description: $text, url: $url, imageUrl: null, siteName: $site),
            $preview,
            fn (ShareProvider $provider): ?string => match (true) {
                $attemptId !== null => route('games.player-share', ['slug' => $game->slug, 'attempt' => $attemptId, 'provider' => $provider->value]),
                $profileKey !== null && $versionNumber > 0 => route('games.share', ['slug' => $game->slug, 'version' => $versionNumber, 'profile' => $profileKey, 'provider' => $provider->value]),
                default => null,
            },
        );
    }

    /**
     * A pair's frames: wide when both pictures are wide, upright when both are
     * upright, square for a mixed pair or one without a picture.
     *
     * @param  list<ImageOrientation|null>  $orientations
     */
    private static function pairShape(array $orientations): ImageOrientation
    {

        foreach ([ImageOrientation::Landscape, ImageOrientation::Portrait] as $shape) {
            if ($orientations !== [] && array_filter($orientations, fn (?ImageOrientation $orientation): bool => $orientation !== $shape) === []) {
                return $shape;
            }
        }

        return ImageOrientation::Square;
    }

    /** @param  array{src: string, width: int|null, height: int|null}|null  $picture */
    private static function pictureOrientation(?array $picture): ?ImageOrientation
    {
        return $picture !== null && (int) $picture['width'] > 0 && (int) $picture['height'] > 0
            ? app(ImageOrientationClassifier::class)->classify((int) $picture['width'], (int) $picture['height'])
            : null;
    }

    private static function orientation(?MediaAsset $asset): ?ImageOrientation
    {
        if ($asset === null || $asset->trashed()) {
            return null;
        }

        $width = (int) $asset->width;
        $height = (int) $asset->height;

        return $width > 0 && $height > 0 ? app(ImageOrientationClassifier::class)->classify($width, $height) : null;
    }

    /**
     * How wide, in CSS pixels, the pair's frames may grow before the smaller
     * of its pictures is drawn past its own pixels: the frames are one size,
     * so the pair stops where its smaller picture would. Null when a picture's
     * size isn't known, and nothing holds the frames back but the screen.
     *
     * @param  list<array{0: int, 1: int}|null>  $sizes  each picture's largest file, width and height
     */
    private static function widest(ImageOrientation $shape, array $sizes): ?int
    {
        if ($sizes === [] || in_array(null, $sizes, true)) {
            return null;
        }

        $ratio = match ($shape) {
            ImageOrientation::Landscape => 4 / 3,
            ImageOrientation::Portrait => 3 / 4,
            default => 1.0,
        };

        // A picture fills its frame by cropping: at full size the frame is as wide as the picture, or as its height allows.
        return (int) min(array_map(fn (array $size): float => min($size[0], $size[1] * $ratio), $sizes));
    }

    /**
     * The largest file of an option's picture a pair can draw — the widest
     * feed file, else the original — by its width and height; a picture
     * chosen in the editor by its own.
     *
     * @param  array{src: string, width: int|null, height: int|null}|null  $picture
     * @return array{0: int, 1: int}|null
     */
    private static function largest(?MediaAsset $asset, ?array $picture): ?array
    {
        if ($picture !== null) {
            return ($picture['width'] ?? 0) > 0 && ($picture['height'] ?? 0) > 0 ? [(int) $picture['width'], (int) $picture['height']] : null;
        }

        if ($asset === null) {
            return null;
        }

        $widest = $asset->variants
            ->filter(fn (MediaVariant $variant): bool => in_array($variant->name, [MediaVariantName::PostFeed640, MediaVariantName::PostFeed1280], true) && (int) $variant->width > 0 && (int) $variant->height > 0)
            ->sortByDesc('width')
            ->first();
        $width = (int) ($widest->width ?? $asset->width ?? 0);
        $height = (int) ($widest->height ?? $asset->height ?? 0);

        return $width > 0 && $height > 0 ? [$width, $height] : null;
    }

    /**
     * A picture an administrator chose for a game's screen — a cover, a
     * pair's option, a profile's share image — at the sizes it is drawn at:
     * none for an asset gone or put in the bin. It says whether it is known
     * to be safe, for the screen that draws it (x-games.picture).
     */
    public static function image(?MediaAsset $asset, string $sizes): ?ResponsiveImage
    {
        if ($asset === null || $asset->trashed()) {
            return null;
        }

        $image = app(PostImagePresenter::class)->responsiveAsset($asset, PostImageContext::Feed);

        return $image === null ? null : new ResponsiveImage($image->src, $image->srcset, $image->srcset !== null ? $sizes : null, $image->width, $image->height, $image->srcset !== null ? $image->avifSrcset : null, adult: AdultContent::notKnownSafe($asset));
    }

    /** A share to one decimal, as the reader's language writes it: the text puts the % in. */
    private static function percent(float $share): string
    {
        return LocalNumber::decimal($share, 1);
    }
}
