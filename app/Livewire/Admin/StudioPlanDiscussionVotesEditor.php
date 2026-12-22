<?php

namespace App\Livewire\Admin;

use App\Actions\Studio\SaveStudioVotesAction;
use App\Data\Studio\SavedStudioVotes;
use App\Data\Studio\StudioDiscussionVotesSettings;
use App\Data\Studio\StudioDiscussionVoteTargetSettings;
use App\Data\Studio\StudioVoteData;
use App\Data\Studio\StudioVotesData;
use App\Enums\CommentStatus;
use App\Enums\StudioActionType;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Filament\Resources\StudioPlans\StudioPlanFormat;
use App\Models\Comment;
use App\Models\PersonaProfile;
use App\Models\Post;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Models\User;
use App\Queries\Personas\PersonasQuery;
use App\Support\Studio\BuildStudioDiscussionVotesData;
use App\Support\Studio\StudioBoostCastVotes;
use App\Support\Studio\StudioBoostThread;
use App\Support\Studio\StudioPlanRefusal;
use App\Support\Studio\StudioVoteSpread;
use App\Support\Studio\StudioVoteValidationRules;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * The Discussion step's votes on its comments (docs/architecture/studio-plans.md,
 * "The Comment votes editor"): the Comment voters — drawn at random from the
 * active Personas in the post language's tiers (its own Personas, then those
 * that write it besides, then the others), or chosen one by one — and the
 * Comment votes: how many vote
 * each prepared comment and reply up and down, shared out automatically by
 * priority or set by hand, who casts which, and when, after each comment.
 * A comment's own Persona never votes on it, and votes on the others all the
 * same.
 *
 * Every change is saved at once, as the post's votes are — once for a
 * request, however many settings it carries: the votes the settings ask for
 * are made (BuildStudioDiscussionVotesData), a Persona keeping its saved vote
 * and its moment as far as the settings allow, and saved through
 * SaveStudioVotesAction — shown on the discussion tree, each comment's
 * counts, beside it the breakdown of the one opened, and on its Timing tab
 * every vote at its moment among the comments, where a vote's own moment is
 * set and a comment's is moved. Votes a write of the discussion asks for
 * again — a tree written anew, the totals carried over to it — are saved on a
 * request of their own (SAVE_EVENT), once every editor on the page has taken
 * that write's version. The totals are always the comments' votes added up:
 * a total changed gives or takes the difference by priority, a comment's own
 * votes changed move it. Drawn at random, the voters grow with what a comment
 * asks for. The votes on the post and its rating questions are kept as the
 * plan has them at that moment; only the votes on comments are replaced. A
 * change that can't be made — too few Personas, a moment past thirty days —
 * is marked where it is, and nothing is saved until it is fixed, or Discard
 * goes back to the votes saved; leaving the step then asks first. Opened
 * again, the editor draws the votes as they are saved: their counts, their
 * Personas, their times, and the voters chosen as this session left them
 * (VOTERS_SESSION) — or, with nothing kept, drawn at random, the Personas
 * voting kept in the draw. Nothing is cast — prepared votes are no votes on
 * the site.
 *
 * One version for the whole plan, as with the other editors on the page: a
 * save here raises it and says so with `studio-plan-version-moved` from
 * `discussion_votes`, and a move said by another editor is taken only when
 * the plan is at that version now with this page's part of it as it was —
 * its comment votes the same, and the comments they are on too, unless the
 * move is the discussion's own, whose save may only take votes away with the
 * comments it deletes, or move them with the comments it moves. Votes made
 * before the comments changed are made again. Any other move is somebody
 * else's, and nothing here is written until Reload. Every request checks the
 * viewer may still manage plans.
 *
 * A boost (docs/architecture/studio-plans.md, "Comments for a published
 * post") prepares votes the same way on the comments already under its post,
 * a member's or a Persona's — each one the post shows and the plan did not
 * write itself, keyed `p{comment}` wherever a comment of the plan's own is
 * keyed by its id: its counts set by hand in its breakdown, its votes on the
 * Timing and Voters tabs, from its own moment counted from the start, never
 * by its writer nor by a Persona that voted on it on the site already. They
 * take no part in Total up and Total down, shared out over the plan's own
 * comments; Spread over the posted comments (spreadOnPosted()) sets them all
 * at once instead: so many votes, so many of them up, over so long, drawn
 * toward the comments that already score higher
 * (BuildStudioDiscussionVotesData::spreadOverPosted()).
 */
final class StudioPlanDiscussionVotesEditor extends Component
{
    /** What this editor's writes and Reloads are said from. */
    public const SOURCE = 'discussion_votes';

    /** When a comment's votes come by default: five minutes after it, spread over six hours. */
    private const TIMING = [300, 21600];

    /** Spread over the posted comments, as it starts: twenty votes, four in five up, over a day. */
    private const POSTED_SPREAD = [20, 80, 86_400];

    /** How many voters a random draw starts with, at most. */
    private const DEFAULT_VOTERS = 20;

    /** The most Personas listed to choose from at once. */
    private const PERSONA_LIST = 50;

    /** Said by the discussion tree's See breakdown, with the comment to open beside it. */
    public const SELECT_EVENT = 'studio-comment-votes-select';

    /** Said by the step's Back, Continue and tabs while votes are not saved, with where to go. */
    public const LEAVE_EVENT = 'studio-comment-votes-leave';

    /**
     * Where what is asked of the comments to come — totals, timing, voters —
     * is kept in the session, by plan, while the plan has no comments: it
     * outlives the page, opened again or by a save of a new publication,
     * until the tree is written and takes it.
     */
    public const ASKED_SESSION = 'rg-admin-studio-comment-votes-asked';

    /** Said to the plan's editor once the votes are saved or discarded: go on where it was asked to. */
    public const STEP_EVENT = 'studio-plan-step';

    /**
     * Said to itself once another editor's write is taken that asks for other
     * votes — a tree written anew: they are saved on a request of their own,
     * after every editor on the page has taken the version that write left.
     */
    public const SAVE_EVENT = 'studio-comment-votes-save';

    /**
     * Where how the voters are chosen — the mode, the Personas chosen, how
     * many drawn — is kept in the session, by plan, so the editor opened
     * again chooses them as it was left.
     */
    public const VOTERS_SESSION = 'rg-admin-studio-comment-voters';

    #[Locked]
    public int $planId = 0;

    /** The plan's lock_version as this page last read or wrote it. */
    #[Locked]
    public int $lockVersion = 0;

    /**
     * The comment votes as this page last read or wrote them, one value each.
     *
     * @var list<string>
     */
    #[Locked]
    public array $heldVotes = [];

    /** The comments those votes are on — their ids, places, Personas and moments — in one value. */
    #[Locked]
    public string $treeFingerprint = '';

    #[Locked]
    public bool $conflict = false;

    #[Locked]
    public bool $gone = false;

    #[Locked]
    public bool $closed = false;

    /** random: as many as voterCount drawn from the active Personas; manual: the ones chosen. */
    public string $voterMode = 'random';

    public int $voterCount = 0;

    /** @var list<int> */
    #[Locked]
    public array $voterIds = [];

    /** The search over the Personas listed to choose. */
    public string $voterSearch = '';

    /** The Voters tab's filter and search. */
    public string $votersFilter = 'all';

    public string $votersSearch = '';

    /**
     * The comments' up and down votes added up; a total changed gives or takes
     * the difference by priority. With no comments yet, what is asked of the
     * comments to come: shared out over them once the tree is written.
     */
    public int $totalUp = 0;

    public int $totalDown = 0;

    /**
     * When every comment's votes come, as last asked of them all: a comment
     * added since takes it, and with no comments yet the comments to come do.
     *
     * @var array{first: int, spread: int}
     */
    #[Locked]
    public array $timingAsked = ['first' => self::TIMING[0], 'spread' => self::TIMING[1]];

    /**
     * Each comment's votes: how many up and down, its priority for the
     * automatic share, and when, after the comment — spread from the first
     * moment over the spread, but a Persona's vote set to a moment of its own
     * (`moments`, by Persona) then. A comment of the plan's own by its id, one
     * already under a boost's post by `p{comment}`.
     *
     * @var array<int|string, array{up: int, down: int, priority: string, first: int, spread: int, moments: array<int, int>}>
     */
    #[Locked]
    public array $targets = [];

    #[Locked]
    public ?int $seed = null;

    /** Whether the saved votes are preferred: until a new draw is asked for. */
    #[Locked]
    public bool $keepSaved = true;

    /**
     * The votes the settings make while they are not the saved votes', exactly
     * as they are saved.
     *
     * @var list<array<string, mixed>>|null
     */
    #[Locked]
    public ?array $preview = null;

    /**
     * The Personas the last draw took part, voting or not.
     *
     * @var list<int>
     */
    #[Locked]
    public array $drawn = [];

    /** What the preview was made from (previewKey()). */
    #[Locked]
    public string $previewFor = '';

    /** The settings the saved votes were made from, or drawn from them (settingsKey()): any other are not saved. */
    #[Locked]
    public string $savedFor = '';

    /** The comment whose breakdown is open beside the discussion tree: its id, or `p{comment}` for one already under the post. */
    #[Locked]
    public int|string|null $selected = null;

    /** Spread over the posted comments: how many votes, how many in a hundred up, and over how long from the start. */
    public int $postedVotes = self::POSTED_SPREAD[0];

    public int $postedUpPercent = self::POSTED_SPREAD[1];

    public int $postedSpread = self::POSTED_SPREAD[2];

    /** Whether the votes as set here are not the saved ones: what is marked keeps them from being saved. */
    #[Locked]
    public bool $unsaved = false;

    /**
     * Each comment's votes as set here, for the discussion tree: how many up
     * and down, whether not saved yet, and what stands in the way.
     *
     * @var array<int|string, array{up: int, down: int, changed: bool, problem: string|null}>
     */
    #[Locked]
    public array $summary = [];

    /** The comment votes as they stand, in a few words, for the Discussion step's Generate strip. */
    #[Locked]
    public string $status = '';

    /** Where the step was asked to go while the votes are not saved: a step, `next` or `previous`. */
    #[Locked]
    public ?string $leaving = null;

    /**
     * Whether a setting changed on this request: the votes are saved once,
     * as the request leaves them, before the editor is drawn — never once
     * for each setting a request carries.
     */
    private bool $changed = false;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage-studio-plans'), 403);
    }

    public function mount(int $planId = 0): void
    {
        $this->planId = $planId;

        if ($planId !== 0) {
            $this->load();
        }
    }

    // ------------------------------------------------------------------
    // Settings
    // ------------------------------------------------------------------

    public function updatedVoterCount(): void
    {
        $this->voterCount = self::count($this->voterCount);
        $this->change();
    }

    /** Choose starts from the voters drawn, so switching to it changes no vote. */
    public function updatedVoterMode(): void
    {
        $this->voterMode = $this->voterMode === 'manual' ? 'manual' : 'random';

        if ($this->voterMode === 'manual' && $this->voterIds === []) {
            $plan = StudioPlan::query()->find($this->planId);
            $this->voterIds = $this->drawn !== [] ? $this->drawn : array_values(array_unique(array_map(intval(...), array_column($plan !== null ? self::commentVotesOf($plan) : [], 'personaUserId'))));
        }

        $this->growVoters();
        $this->change();
    }

    public function updatedVotersFilter(): void
    {
        $this->votersFilter = in_array($this->votersFilter, ['all', 'voting', 'writers', 'idle'], true) ? $this->votersFilter : 'all';
    }

    /** Total up, changed: the votes it gained or lost given or taken at once, the rest kept. */
    public function updatedTotalUp(): void
    {
        $this->totalUp = self::count($this->totalUp);

        if ($this->nodeTargets() !== []) {
            $this->adjust('up');
        }

        $this->growVoters();
        $this->change();
    }

    public function updatedTotalDown(): void
    {
        $this->totalDown = self::count($this->totalDown);

        if ($this->nodeTargets() !== []) {
            $this->adjust('down');
        }

        $this->growVoters();
        $this->change();
    }

    /**
     * Up or Down of one comment, set by hand: the totals follow — for a
     * comment of the plan's own. A comment already under the post counts
     * apart, so the totals stay as they are: with no comment of the plan's
     * yet, what is asked of the comments to come (ASKED_SESSION).
     */
    public function setVotes(mixed $node, mixed $way, mixed $count): void
    {
        $node = self::targetKey($node);

        if ($node !== null && isset($this->targets[$node]) && in_array($way, ['up', 'down'], true) && is_numeric($count)) {
            $this->targets[$node][$way] = self::count((int) $count);

            if (is_int($node)) {
                $this->tally();
            }

            $this->growVoters();
            $this->change();
        }
    }

    /**
     * One step up or down from the count as it is now — not as the button
     * last drew it, so two clicks sent before the page redraws make two.
     */
    public function stepVotes(mixed $node, mixed $way, mixed $by): void
    {
        $node = self::targetKey($node);

        if ($node !== null && isset($this->targets[$node]) && in_array($way, ['up', 'down'], true) && in_array($by, [-1, 1], true)) {
            $this->setVotes($node, $way, $this->targets[$node][$way] + $by);
        }
    }

    /** A comment's priority for the automatic share: low, normal or high. */
    public function setPriority(mixed $node, mixed $priority): void
    {
        $node = self::targetKey($node);

        // A comment already under the post takes no share of the totals: it has no priority to set.
        if (is_int($node) && isset($this->targets[$node]) && array_key_exists((string) $priority, StudioDiscussionVoteTargetSettings::WEIGHTS)) {
            $this->targets[$node]['priority'] = (string) $priority;
        }
    }

    /**
     * Distribute automatically: both totals shared out again, after the
     * comments' priorities or their own votes were changed.
     */
    public function distribute(): void
    {
        if ($this->nodeTargets() !== []) {
            $this->share('up');
            $this->share('down');
            $this->growVoters();
            $this->change();
        }
    }

    /**
     * First vote after, and Spread over — after each comment — for one
     * comment, or for every comment of the plan's own: their votes spread
     * again, none keeping a moment of its own. The comments already under the
     * post keep theirs: each is timed in its breakdown, or all of them by
     * Spread over the posted comments.
     */
    public function setTiming(mixed $field, mixed $seconds, mixed $node = null): void
    {
        $key = $node !== null ? self::targetKey($node) : null;

        if (! is_numeric($seconds) || ! in_array($field, ['first', 'spread'], true) || ($node !== null && ($key === null || ! isset($this->targets[$key])))) {
            return;
        }

        $seconds = (int) $seconds;
        $current = array_column($this->targets, $field);
        $offered = array_keys($field === 'first' ? StudioPlanPostVotesEditor::FIRST_CHOICES : StudioPlanPostVotesEditor::SPREAD_CHOICES);

        if (in_array($seconds, [...$offered, ...$current], true)) {
            foreach ($key !== null ? [$key] : array_keys($this->nodeTargets()) as $target) {
                $this->targets[$target][$field] = $seconds;
                $this->targets[$target]['moments'] = [];
            }

            if ($node === null) {
                $this->timingAsked[$field] = $seconds;
            }

            $this->change();
        }
    }

    /**
     * A vote's own moment, set on the Timing tab in seconds after the post:
     * the Persona's vote on that comment comes then, the others keeping
     * theirs. Never before the comment, nor later than a vote may come.
     */
    public function setMoment(mixed $node, mixed $persona, mixed $seconds): void
    {
        $plan = $this->writablePlan();
        $node = self::targetKey($node);

        if ($plan === null || $node === null || ! is_numeric($persona) || ! is_numeric($seconds) || ! isset($this->targets[$node])) {
            return;
        }

        [$persona, $seconds] = [(int) $persona, (int) round((float) $seconds)];
        $anchor = $this->anchors($plan)[$node] ?? null;
        $shown = $this->drafted() ? ($this->preview ?? []) : self::commentVotesOf($plan);

        if ($anchor === null || ! in_array($persona, array_column(self::on($shown, $node), 'personaUserId'), true)) {
            return;
        }

        if ($seconds < $anchor['offset']) {
            $this->toast('No vote can come before the comment it is on: '.$anchor['label'].' comes at +'.StudioPlanDiscussionEditor::relative($anchor['offset']).'.');

            return;
        }

        if ($seconds > StudioVoteValidationRules::LATEST_OFFSET_SECONDS) {
            $this->toast('A vote comes at most 30 days after the '.($plan->isBoost() ? 'start.' : 'post.'));

            return;
        }

        $this->targets[$node]['moments'][$persona] = $seconds - $anchor['offset'];
        ksort($this->targets[$node]['moments']);
        $this->change();
    }

    /** See breakdown: the comment's votes opened beside the tree, or closed when they are open already. */
    #[On(self::SELECT_EVENT)]
    public function select(mixed $node): void
    {
        $node = self::targetKey($node);
        $this->selected = $node !== null && isset($this->targets[$node]) && $this->selected !== $node ? $node : null;
    }

    /**
     * Spread over the posted comments: so many votes, so many in a hundred
     * of them up, over so long from the start, drawn toward the comments
     * that already score higher (BuildStudioDiscussionVotesData::spreadOverPosted())
     * — a comment taking no more than can vote on it: of the Personas chosen
     * by hand, while they are, or else of every active one. Every comment already
     * under the post takes the counts drawn in place of its own, its votes
     * coming over that time from its own moment; the plan's own comments keep
     * theirs. A new draw each time it is asked.
     */
    public function spreadOnPosted(): void
    {
        $plan = $this->writablePlan();
        $anchors = $plan !== null ? array_filter($this->anchors($plan), fn (array $anchor): bool => $anchor['posted']) : [];

        if ($anchors === []) {
            return;
        }

        $this->postedVotes = self::count($this->postedVotes);
        $this->postedUpPercent = max(0, min(100, $this->postedUpPercent));

        if (! array_key_exists($this->postedSpread, StudioPlanPostVotesEditor::SPREAD_CHOICES)) {
            return;
        }

        // Who can vote on a comment: of the Personas chosen by hand, or else of every active one, all but who never votes on it.
        $active = app(PersonasQuery::class)->activeIds();
        $pool = $this->voterMode === 'manual' ? array_values(array_intersect($this->voterIds, $active)) : $active;
        $spread = BuildStudioDiscussionVotesData::spreadOverPosted(
            array_map(fn (array $anchor): int => $anchor['score'], $anchors),
            array_map(fn (array $anchor): int => count(array_diff($pool, $anchor['leftOut'])), $anchors),
            $this->postedVotes,
            $this->postedUpPercent,
            random_int(1, 2_147_483_647),
        );

        foreach ($spread as $key => $counts) {
            $this->targets[$key] = [...$this->targets[$key] ?? self::emptyTarget(self::TIMING[0], self::TIMING[1]), ...$counts, 'first' => self::TIMING[0], 'spread' => $this->postedSpread, 'moments' => []];
        }

        $placed = array_sum(array_map(fn (array $counts): int => $counts['up'] + $counts['down'], $spread));

        if ($placed < $this->postedVotes) {
            $this->toast('Only '.$placed.' of the '.$this->postedVotes.' votes fit: no comment takes more votes than personas can vote on it.', 'warning');
        }

        $this->growVoters();
        $this->change();
    }

    public function closeBreakdown(): void
    {
        $this->selected = null;
    }

    /** Chooses a Persona that may vote now, or takes one chosen away, whatever its status now. */
    public function toggleVoter(mixed $id): void
    {
        if (! is_numeric($id)) {
            return;
        }

        $id = (int) $id;

        if (in_array($id, $this->voterIds, true)) {
            $this->voterIds = array_values(array_diff($this->voterIds, [$id]));
            $this->change();

            return;
        }

        if (app(PersonasQuery::class)->active($id) !== null) {
            $this->voterIds[] = $id;
            $this->change();
        }
    }

    /** Chooses every Persona the search shows, or takes them away when all are chosen. */
    public function selectShown(): void
    {
        // Select all, with no search, is every active Persona — not the
        // first page of them the list happens to show.
        $shown = trim($this->voterSearch) === ''
            ? app(PersonasQuery::class)->activeIds()
            : $this->personaList()->map(fn (User $persona): int => (int) $persona->id)->values()->all();

        $this->voterIds = array_diff($shown, $this->voterIds) === []
            ? array_values(array_diff($this->voterIds, $shown))
            : array_values(array_unique([...$this->voterIds, ...$shown]));
        $this->change();
    }

    public function clearVoters(): void
    {
        $this->voterIds = [];
        $this->change();
    }

    // ------------------------------------------------------------------
    // Reshuffle and Discard
    // ------------------------------------------------------------------

    /** Pick others, or Reshuffle: a new draw, with the same numbers, the saved votes no longer preferred — saved at once. */
    public function redraw(): void
    {
        if ($this->writable()) {
            $this->seed = random_int(1, 2_147_483_647);
            $this->keepSaved = false;
            $this->change();
        }
    }

    /** Discard: the settings as the saved votes have them, the votes made of others gone. */
    public function discard(): void
    {
        $this->load();
    }

    /**
     * The step's Back, Continue or one of its tabs, asked while a change here
     * is not saved: it is tried once more, and when it still can't be saved —
     * what keeps it marked — whether to discard it or stay. Asked with nothing
     * unsaved, it goes on at once.
     */
    #[On(self::LEAVE_EVENT)]
    public function askLeave(mixed $step): void
    {
        if (! is_string($step) || ! in_array($step, ['next', 'previous', ...EditStudioPlan::stepKeys()], true)) {
            return;
        }

        if ($this->drafted()) {
            $this->commit();
        }

        if ($this->pending()) {
            $this->leaving = $step;

            return;
        }

        $this->dispatch(self::STEP_EVENT, step: $step);
    }

    public function stay(): void
    {
        $this->leaving = null;
    }

    /** Another editor's write, taken, asked for other votes: saved now, on a request of its own (SAVE_EVENT). */
    #[On(self::SAVE_EVENT)]
    public function saveTaken(): void
    {
        $this->change();
    }

    /** Discard changes: the votes as saved, and on to where it was asked. */
    public function discardAndLeave(): void
    {
        $to = $this->leaving;
        $this->leaving = null;

        if ($to !== null) {
            $this->discard();
            $this->dispatch(self::STEP_EVENT, step: $to);
        }
    }

    // ------------------------------------------------------------------
    // The plan's one version, shared with the other editors on the page
    // ------------------------------------------------------------------

    /** Reload votes: the comment votes as saved now, said to the other editors on the page. */
    #[On('reload-studio-discussion-votes')]
    public function reload(): void
    {
        $this->load();

        if (! $this->gone) {
            $this->dispatch(StudioPlanDiscussionEditor::RELOAD_EVENT, planId: $this->planId, current: $this->lockVersion, source: self::SOURCE);
        }
    }

    /**
     * Another editor on the page drew the plan again at the version it says:
     * taken when this page's part of the plan is as it holds it, the preview
     * kept; otherwise the votes are drawn again from what is saved — unless
     * votes here are not saved, which stay, the conflict said, until Reload
     * votes.
     */
    #[On(StudioPlanDiscussionEditor::RELOAD_EVENT)]
    public function followReload(mixed $planId, mixed $current, mixed $source = null): void
    {
        if ($source === self::SOURCE || ! is_numeric($planId) || (int) $planId !== $this->planId || $this->planId === 0 || ! is_numeric($current)) {
            return;
        }

        if ((int) $current === $this->lockVersion && ! $this->conflict && ! $this->gone) {
            return;
        }

        if ($this->holdsAt((int) $current, null)) {
            $this->take((int) $current, null);

            return;
        }

        // Votes not saved are never thrown away for another editor's Reload: the notice here asks first.
        if ($this->drafted() && ! $this->gone) {
            $this->conflict = true;

            return;
        }

        $this->load();
    }

    /**
     * Another editor on the page moved the plan's version with a write of its
     * own: taken when it was written from the version this page holds and the
     * plan is at the version it says now, with this page's comment votes as it
     * holds them — or, for the discussion's own save, with no vote but those of
     * the comments it deleted gone. Any other move is somebody else's. The
     * post votes' saves change nothing drawn here, so they draw nothing again.
     */
    #[On(StudioPlanDiscussionEditor::VERSION_EVENT)]
    #[Renderless]
    public function followVersion(mixed $planId, mixed $previous, mixed $current, mixed $source = null, mixed $writes = 1, mixed $language = false): void
    {
        if ($source === self::SOURCE || ! is_numeric($planId) || (int) $planId !== $this->planId || ! is_numeric($previous) || ! is_numeric($current)) {
            return;
        }

        [$previous, $current] = [(int) $previous, (int) $current];

        if ($current === $this->lockVersion) {
            return;
        }

        if ($previous === $this->lockVersion && StudioPlanDiscussionEditor::isOneMove($previous, $current, $writes) && $this->holdsAt($current, is_string($source) ? $source : null, $language === true)) {
            $this->take($current, is_string($source) ? $source : null);
            $this->drawnAgainIf($source !== StudioPlanPostVotesEditor::SOURCE);

            return;
        }

        $this->conflict = true;
        $this->forceRender();
    }

    /**
     * Draws the editor again only when something it shows changed. The
     * listener is renderless (#[Renderless]), which Livewire honours only when
     * a request carries nothing else for this editor: a click, or a setting,
     * on the same request is drawn — and saved — as ever.
     */
    private function drawnAgainIf(bool $changed): void
    {
        if ($changed) {
            $this->forceRender();
        }
    }

    /** A field set on a request that also carries another editor's write is drawn too. */
    public function updated(): void
    {
        $this->forceRender();
    }

    public function render(): View
    {
        $plan = $this->planId !== 0 ? StudioPlan::query()->find($this->planId) : null;
        $nodes = $plan !== null ? $this->orderedNodes() : [];
        // Every comment votes are prepared on: the plan's own, and a boost's comments already under its post. A save
        // here writes votes only, so they are the same once it is made.
        $anchors = $plan !== null ? $this->anchors($plan, $nodes) : [];

        if ($plan !== null) {
            $this->forgetVanished($anchors);
            $this->adoptAppeared($anchors);
        }

        if ($this->changed) {
            $this->commit($plan !== null ? $anchors : null);
        }

        $this->sync();
        $this->rememberAsked();
        $plan = $plan !== null ? StudioPlan::query()->find($this->planId) : null;
        $labels = array_map(fn (array $anchor): string => $anchor['label'], $anchors);
        $saved = $plan !== null ? self::commentVotesOf($plan) : [];
        $drafted = $this->drafted();
        // The votes as they stand: the ones made of the settings while those are changed, the saved ones otherwise.
        $shown = $drafted ? ($this->preview ?? []) : $saved;
        $voterIds = match (true) {
            $this->voterMode === 'manual' => $this->voterIds,
            $this->drawn !== [] => $this->drawn,
            default => array_values(array_unique(array_column($saved, 'personaUserId'))),
        };
        $people = User::query()
            ->whereKey(array_values(array_unique([...$voterIds, ...array_column($saved, 'personaUserId'), ...array_column($shown, 'personaUserId'), ...array_column($anchors, 'writer')])))
            ->with('avatarAsset.variants')
            ->get()
            ->keyBy('id');
        $active = app(PersonasQuery::class)->activeIds();
        $cap = count($active);
        $eligible = array_values(array_intersect($this->voterIds, $active));
        $voters = $this->voterMode === 'manual' ? count($eligible) : min($this->voterCount, $cap);
        $problems = $plan !== null && ! $drafted ? app(StudioVoteValidationRules::class)->readinessByVote($plan) : [];
        $wrote = [];

        foreach ($nodes as $node) {
            $wrote[$node->persona_user_id][] = $labels[(int) $node->id] ?? '';
        }

        $this->selected = $this->selected !== null && isset($this->targets[$this->selected], $anchors[$this->selected]) ? $this->selected : null;
        $this->unsaved = $this->pending($saved);
        $this->summary = $this->summaryOf($anchors, $saved, $eligible, $problems);
        $marked = array_map(fn (int|string $key): string => $labels[$key] ?? '', array_keys(array_filter($this->summary, fn (array $entry): bool => $entry['problem'] !== null)));
        // What stands in the way of a save on a comment no longer drawn here, said all the same: never a save refused unsaid.
        $stray = array_values(array_filter(
            $this->getErrorBag()->toArray(),
            fn (string $field): bool => preg_match('/^(?:targets|timing)\.(.+)$/', $field, $match) === 1 && ! isset($anchors[self::targetKey($match[1]) ?? '']),
            ARRAY_FILTER_USE_KEY,
        ));
        $posted = array_filter($this->targets, is_string(...), ARRAY_FILTER_USE_KEY);
        [$postedUp, $postedDown] = [array_sum(array_column($posted, 'up')), array_sum(array_column($posted, 'down'))];
        $tallied = self::tallied($this->totalUp, $this->totalDown)
            .($postedUp + $postedDown > 0 ? ' · +'.$postedUp.' / −'.$postedDown.' on comments already posted' : '');
        $this->status = match (true) {
            $stray !== [] => 'comment votes: '.(string) ($stray[0][0] ?? 'not saved'),
            $this->unsaved && $marked !== [] => 'comment votes: fix what is marked on '.implode(', ', $marked),
            $marked !== [] => $tallied.' · see what is marked on '.implode(', ', $marked),
            default => $tallied,
        };
        $nodeTargets = $this->nodeTargets();

        return view('livewire.admin.studio-plan-discussion-votes-editor', [
            'editable' => $this->writable(),
            'cap' => $cap,
            'voters' => $voters,
            'commentCount' => count($nodes),
            'voted' => count(array_filter($nodeTargets, fn (array $target): bool => $target['up'] + $target['down'] > 0)),
            // A boost's comments already under its post, and how many of them votes are prepared on.
            'postedCount' => count($posted),
            'postedVoted' => count(array_filter($posted, fn (array $target): bool => $target['up'] + $target['down'] > 0)),
            'postedTotals' => [$postedUp, $postedDown],
            'spreadChoices' => StudioPlanPostVotesEditor::SPREAD_CHOICES,
            'marked' => $marked,
            'listed' => $this->voterMode === 'manual' ? $this->personaList()->map(fn (User $persona): array => [
                ...(StudioPlanFormat::author($persona) ?? []),
                'short' => PersonaProfile::summaryOf($persona->personaProfile),
                'on' => in_array((int) $persona->id, $this->voterIds, true),
                'writes' => $wrote[(int) $persona->id] ?? [],
            ])->values()->all() : [],
            'chosen' => array_map(fn (int $id): array => StudioPlanFormat::author($people->get($id)) ?? ['id' => $id, 'name' => 'Deleted user', 'username' => null, 'avatar' => null, 'initials' => '', 'status' => null, 'problem' => 'deleted'], $this->voterMode === 'manual' ? $this->voterIds : []),
            'voterTable' => $this->voterTable($shown, $voterIds, $people, $labels, $wrote),
            'chips' => [
                'first' => self::chips(StudioPlanPostVotesEditor::FIRST_CHOICES, $nodeTargets !== [] ? array_values(array_unique(array_column($nodeTargets, 'first'))) : [$this->timingAsked['first']]),
                'spread' => self::chips(StudioPlanPostVotesEditor::SPREAD_CHOICES, $nodeTargets !== [] ? array_values(array_unique(array_column($nodeTargets, 'spread'))) : [$this->timingAsked['spread']]),
            ],
            'breakdown' => $this->selected !== null ? $this->breakdown($anchors[$this->selected], $shown, $people, $anchors, $problems, $plan?->isBoost() === true) : null,
            'timing' => $this->timing($anchors, $shown, $saved, $people, $problems, $plan?->isBoost() === true),
            'moving' => $plan !== null && ! $this->gone && ! $this->closed,
            'changes' => $this->leaving !== null ? $this->changes($anchors, $saved) : [],
        ]);
    }

    /**
     * Comment votes counted, as the Generate strip says them after the
     * discussion's own numbers: how many, and how many up and down.
     */
    public static function tallied(int $up, int $down): string
    {
        return $up + $down === 0
            ? 'no comment votes'
            : ($up + $down).' comment '.($up + $down === 1 ? 'vote' : 'votes').' (+'.$up.' / −'.$down.')';
    }

    // ------------------------------------------------------------------

    /**
     * Reads the plan as it is now — its version, whether it can be written,
     * its comments and the votes on them — and the settings from the saved
     * votes: each comment's up and down votes and their times after it, and
     * their Personas, as chosen by hand. A plan with none starts from a random
     * draw; every comment's priority starts Normal, priorities being no part
     * of a vote.
     */
    private function load(): void
    {
        $plan = StudioPlan::query()->find($this->planId);
        $this->resetErrorBag();
        $this->conflict = false;
        $this->preview = null;
        $this->drawn = [];
        $this->previewFor = '';
        $this->seed = null;
        $this->keepSaved = true;

        if ($plan === null) {
            $this->gone = true;

            return;
        }

        $this->lockVersion = $plan->lock_version;
        $this->closed = ! $plan->isDraft();
        $saved = self::commentVotesOf($plan);
        $nodes = $this->orderedNodes();
        $this->heldVotes = self::hashes($saved, $nodes);
        $this->treeFingerprint = self::treeOf($nodes);
        $this->targets = [];

        // The plan's own comments, then — for a boost — those already under its post.
        foreach ($this->anchors($plan, $nodes) as $key => $anchor) {
            $votes = self::on($saved, $key);
            $up = count(array_filter($votes, fn (array $vote): bool => $vote['voteType'] === 'up'));
            // Each Persona's vote by its time after the comment, in the order they come.
            $offsets = array_column(array_map(fn (array $vote): array => [(int) $vote['personaUserId'], (int) $vote['offsetSeconds'] - $anchor['offset']], $votes), 1, 0);
            uksort($offsets, fn (int $a, int $b): int => [$offsets[$a], $a] <=> [$offsets[$b], $b]);
            $first = $offsets !== [] ? min($offsets) : self::TIMING[0];
            $spread = count($offsets) > 1 ? max($offsets) - min($offsets) : self::TIMING[1];
            $laid = StudioVoteSpread::moments(count($offsets), $spread, BuildStudioDiscussionVotesData::spreadSalt($plan, $key));

            $this->targets[$key] = [
                'up' => $up,
                'down' => count($votes) - $up,
                'priority' => 'normal',
                'first' => $first,
                'spread' => $spread,
                // A vote away from its place in the spread came at a moment of its own.
                'moments' => array_filter(
                    $offsets,
                    fn (int $after, int $persona): bool => $after !== $first + $laid[(int) array_search($persona, array_keys($offsets), true)],
                    ARRAY_FILTER_USE_BOTH,
                ),
            ];
            ksort($this->targets[$key]['moments']);
        }

        $this->tally();
        $voted = array_filter($this->nodeTargets(), fn (array $target): bool => $target['up'] + $target['down'] > 0);

        foreach (['first' => self::TIMING[0], 'spread' => self::TIMING[1]] as $field => $default) {
            $values = array_values(array_unique(array_column($voted, $field)));
            $this->timingAsked[$field] = count($values) === 1 ? (int) $values[0] : $default;
        }

        $this->restoreVoters(array_values(array_unique(array_map(intval(...), array_column($saved, 'personaUserId')))));
        $this->restoreAsked();
        $this->savedFor = $this->settingsKey();
    }

    /**
     * With no comments yet, what was asked of the comments to come, as the
     * session keeps it for this plan (ASKED_SESSION).
     */
    private function restoreAsked(): void
    {
        $asked = $this->nodeTargets() === [] ? session(self::ASKED_SESSION.'.'.$this->planId) : null;

        if (! is_array($asked)) {
            return;
        }

        $this->totalUp = self::count((int) ($asked['up'] ?? 0));
        $this->totalDown = self::count((int) ($asked['down'] ?? 0));

        foreach (['first', 'spread'] as $field) {
            if (is_int($asked['timing'][$field] ?? null)) {
                $this->timingAsked[$field] = $asked['timing'][$field];
            }
        }

        if (in_array($asked['mode'] ?? null, ['random', 'manual'], true)) {
            $this->voterMode = $asked['mode'];
            $this->voterIds = array_values(array_filter(array_map('intval', (array) ($asked['ids'] ?? [])), fn (int $id): bool => $id > 0));
            $this->voterCount = self::count((int) ($asked['count'] ?? $this->voterCount));
        }
    }

    /** What is asked of the comments to come kept in the session while there are none; forgotten once there are. */
    private function rememberAsked(): void
    {
        if ($this->planId === 0 || $this->gone || $this->closed) {
            return;
        }

        $key = self::ASKED_SESSION.'.'.$this->planId;

        if ($this->nodeTargets() !== [] || $this->totalUp + $this->totalDown === 0) {
            session()->forget($key);

            return;
        }

        session()->put($key, [
            'up' => $this->totalUp, 'down' => $this->totalDown, 'timing' => $this->timingAsked,
            'mode' => $this->voterMode, 'ids' => $this->voterIds, 'count' => $this->voterCount,
        ]);
    }

    /**
     * Takes a version another editor's write left. Only the discussion's own
     * write changes anything here — any other left the comments and their
     * votes as this page holds them (holdsAt()). Its comments as the plan has
     * them now, each kept as set here — a new one asked about with no votes
     * and the timing every comment was last given, a deleted one gone with the
     * votes the discussion's save took away, a moved one with the votes it
     * moved along. A discussion written anew as a whole keeps what was asked
     * of its votes (carryOver()). Votes asked for again are saved on a request
     * of their own (SAVE_EVENT): the other editors take the same version on
     * this one, and a write now would move it under them.
     */
    private function take(int $version, ?string $source): void
    {
        $plan = StudioPlan::query()->find($this->planId);

        if ($plan === null) {
            $this->gone = true;

            return;
        }

        $this->lockVersion = $version;
        $this->conflict = false;

        if ($source !== 'discussion') {
            return;
        }

        $kept = array_map(fn (StudioDiscussionNode $node): int => (int) $node->id, $this->orderedNodes());

        // The tree written anew as a whole, or written at last with totals asked of it already.
        $anew = $this->nodeTargets() !== [] && array_intersect_key($this->nodeTargets(), array_flip($kept)) === [];
        $first = $this->nodeTargets() === [] && $this->totalUp + $this->totalDown > 0;

        if ($kept !== [] && ($anew || $first)) {
            $this->carryOver($version);
            $this->dispatch(self::SAVE_EVENT)->self();

            return;
        }

        $nodes = $this->orderedNodes();
        $this->heldVotes = self::hashes(self::commentVotesOf($plan), $nodes);
        $this->treeFingerprint = self::treeOf($nodes);
        $targets = [];

        foreach ($nodes as $node) {
            $targets[(int) $node->id] = $this->targets[(int) $node->id] ?? self::emptyTarget($this->timingAsked['first'], $this->timingAsked['spread']);
        }

        // The comments already under the post are no write of the discussion's: they stay as set.
        $this->targets = $targets + array_filter($this->targets, is_string(...), ARRAY_FILTER_USE_KEY);
        $this->tally();

        if ($this->drafted()) {
            $this->dispatch(self::SAVE_EVENT)->self();
        }
    }

    /**
     * The whole discussion written anew — generated again, say — while votes
     * were asked of the old one, which took its votes with it, or written at
     * last while totals were asked of the comments to come: the same voters,
     * the same totals shared out over the new comments by priority, and the
     * timing every voted comment had — or the one asked — saved once every
     * editor on the page has taken the write.
     */
    private function carryOver(int $version): void
    {
        [$mode, $ids, $count, $up, $down, $asked] = [$this->voterMode, $this->voterIds, $this->voterCount, $this->totalUp, $this->totalDown, $this->timingAsked];
        $voted = array_filter($this->nodeTargets(), fn (array $target): bool => $target['up'] + $target['down'] > 0) ?: $this->nodeTargets();
        $timing = $voted !== []
            ? ['first' => array_unique(array_column($voted, 'first')), 'spread' => array_unique(array_column($voted, 'spread'))]
            : ['first' => [$asked['first']], 'spread' => [$asked['spread']]];

        $this->load();
        $this->lockVersion = $version;
        [$this->voterMode, $this->voterIds, $this->voterCount, $this->timingAsked] = [$mode, $ids, $count, $asked];

        foreach (array_keys($this->nodeTargets()) as $node) {
            foreach ($timing as $field => $values) {
                if (count($values) === 1) {
                    $this->targets[$node][$field] = (int) reset($values);
                }
            }
        }

        // Each total shared in turn: a share adds the totals up again from the comments.
        $this->totalUp = $up;
        $this->share('up');
        $this->totalDown = $down;
        $this->share('down');
    }

    /**
     * One way's total shared out among the comments by their priorities —
     * Low 1, Normal 2, High 3 — the remainders to the largest fractions, then
     * in the tree's order. Nothing is saved; each comment can be set by hand
     * afterwards.
     *
     * @param  'up'|'down'  $way
     */
    private function share(string $way): void
    {
        $priorities = $this->priorities();
        $shares = BuildStudioDiscussionVotesData::distribute($priorities, $way === 'up' ? $this->totalUp : $this->totalDown);

        foreach (array_keys($priorities) as $node) {
            $this->targets[$node][$way] = $shares[$node] ?? 0;
        }

        $this->tallyWay($way);
    }

    /**
     * One way's total changed: each vote it gained given, one at a time, to
     * the comment furthest below its share of the new total by priority —
     * equal ones first in the tree — and each it lost taken from the one
     * furthest above, equal ones last in the tree. Every other comment keeps
     * its votes as set.
     *
     * @param  'up'|'down'  $way
     */
    private function adjust(string $way): void
    {
        $priorities = $this->priorities();
        $total = $way === 'up' ? $this->totalUp : $this->totalDown;
        $shares = BuildStudioDiscussionVotesData::distribute($priorities, $total);
        $left = $total - array_sum(array_map(fn (int $node): int => $this->targets[$node][$way], array_keys($priorities)));

        while ($left !== 0) {
            $step = $left > 0 ? 1 : -1;
            [$pick, $furthest] = [null, null];

            foreach (array_keys($priorities) as $node) {
                $gap = $step * (($shares[$node] ?? 0) - $this->targets[$node][$way]);

                if (($step > 0 || $this->targets[$node][$way] > 0) && ($furthest === null || $gap > $furthest || ($step < 0 && $gap === $furthest))) {
                    [$pick, $furthest] = [$node, $gap];
                }
            }

            if ($pick === null) {
                break;
            }

            $this->targets[$pick][$way] += $step;
            $left -= $step;
        }

        $this->tallyWay($way);
    }

    /**
     * The comments' priorities, in the tree's order.
     *
     * @return array<int, string>
     */
    private function priorities(): array
    {
        $priorities = [];

        foreach ($this->orderedNodes() as $node) {
            if (isset($this->targets[(int) $node->id])) {
                $priorities[(int) $node->id] = $this->targets[(int) $node->id]['priority'];
            }
        }

        return $priorities;
    }

    /**
     * One way's total as the comments' votes add up, the other left alone: a
     * request can carry both totals, and the other may not have been taken
     * in yet when this one is.
     *
     * @param  'up'|'down'  $way
     */
    private function tallyWay(string $way): void
    {
        if ($way === 'up') {
            $this->totalUp = array_sum(array_column($this->nodeTargets(), 'up'));

            return;
        }

        $this->totalDown = array_sum(array_column($this->nodeTargets(), 'down'));
    }

    /** The totals as the plan's own comments' votes add up: those already under the post count apart. */
    private function tally(): void
    {
        $this->totalUp = array_sum(array_column($this->nodeTargets(), 'up'));
        $this->totalDown = array_sum(array_column($this->nodeTargets(), 'down'));
    }

    /**
     * Whether the plan is at this version now with this page's part of it as
     * it holds it: the comment votes the same, and the comments too — or, after
     * the discussion's own save, which may only take away the votes of the
     * comments it deletes and move those of the ones it moves, no vote added
     * or changed but for its moment, with its comment's. Exactly at it — so a
     * later change of the comments by another page is never taken for this
     * move — but for a language save (`$ahead`): the page may save its
     * language again before this move is heard of, a later write said on its
     * own or found as a conflict when this page writes.
     */
    private function holdsAt(int $version, ?string $source, bool $ahead = false): bool
    {
        $plan = StudioPlan::query()->find($this->planId);

        if ($plan === null || ! ($plan->lock_version === $version || ($ahead && $plan->lock_version > $version))) {
            return false;
        }

        $nodes = $this->orderedNodes();
        $votes = self::hashes(self::commentVotesOf($plan), $nodes);

        if ($source === 'discussion') {
            return array_diff($votes, $this->heldVotes) === [];
        }

        return $votes === $this->heldVotes && self::treeOf($nodes) === $this->treeFingerprint;
    }

    /**
     * Writes the comment votes as given, the votes on the post and its
     * questions as the plan has them now, and takes the version the save left.
     * What the action refuses is said, nothing kept of it.
     *
     * @param  list<StudioVoteData>  $commentVotes
     */
    private function write(array $commentVotes): bool
    {
        $plan = $this->writablePlan();

        if ($plan === null) {
            return false;
        }

        // Read at the version the save is checked against, and kept as they are.
        $others = array_values(array_filter(
            StudioVotesData::of($plan)->votes,
            fn (StudioVoteData $vote): bool => $vote->type !== StudioActionType::VoteComment->value,
        ));

        try {
            $saved = app(SaveStudioVotesAction::class)->handle($this->admin(), $plan, new StudioVotesData([...$others, ...$commentVotes]), $this->lockVersion);
        } catch (CannotManageStudioPlanException $exception) {
            $this->refuse($exception);

            return false;
        } catch (ValidationException $exception) {
            $this->toast(self::obstacle($exception, count($others)));

            return false;
        }

        $this->settle($saved);

        return true;
    }

    /**
     * Takes the version a save left and the votes it saved — the settings
     * kept as they are, the saved votes' now — and says the version to the
     * other editors on the page.
     */
    private function settle(SavedStudioVotes $saved): void
    {
        $previous = $this->lockVersion;
        $this->lockVersion = $saved->lockVersion;
        $plan = StudioPlan::query()->find($this->planId);
        $nodes = $this->orderedNodes();
        $this->heldVotes = self::hashes($plan !== null ? self::commentVotesOf($plan) : [], $nodes);
        $this->treeFingerprint = self::treeOf($nodes);
        $this->saved();

        $this->dispatch(StudioPlanDiscussionEditor::VERSION_EVENT, planId: $this->planId, previous: $previous, current: $this->lockVersion, source: self::SOURCE);
    }

    /** A setting changed: the votes are saved as the request leaves them (render()). */
    private function change(): void
    {
        $this->changed = true;
    }

    /**
     * Saves the votes the settings make now, unless they are the saved ones
     * already. What can't be made is marked where it is, and nothing is saved
     * until it is fixed.
     *
     * @param  array<int|string, array<string, mixed>>|null  $anchors  the comments votes are prepared on (anchors()), when already read
     */
    private function commit(?array $anchors = null): void
    {
        $this->changed = false;
        $plan = $anchors === null && $this->writable() ? StudioPlan::query()->find($this->planId) : null;
        $anchors ??= $plan !== null ? $this->anchors($plan) : null;

        if ($anchors !== null) {
            $this->forgetVanished($anchors);
        }

        if (! $this->writable() || ! $this->drafted()) {
            return;
        }

        $this->sync();

        if ($this->preview === null) {
            return;
        }

        $plan = StudioPlan::query()->find($this->planId);

        if ($plan !== null && self::comparable($this->preview) === self::comparable(self::commentVotesOf($plan))) {
            $this->saved();

            return;
        }

        $this->write(array_map(fn (array $vote): StudioVoteData => new StudioVoteData(...$vote), $this->preview));
    }

    /**
     * The comments already under the post it no longer shows — hidden or
     * deleted since the editor read them — taken out of the settings: no
     * vote on one could be cast, and while it stood every save would be
     * refused. One given no votes goes unsaid, and the votes as saved are
     * still the saved ones; one given votes takes them along, says so once,
     * and the change is saved as any other is. Votes go only with a comment
     * the post really stopped showing (stillShown()): one merely no longer
     * drawn — past the latest StudioBoostThread::MOST_SHOWN, its votes not
     * saved yet — keeps them, and is drawn again once they are saved
     * (StudioBoostThread::shownFor()).
     *
     * @param  array<int|string, array<string, mixed>>  $anchors  the comments votes are prepared on now (anchors()), read from the plan as it is
     */
    private function forgetVanished(array $anchors): void
    {
        if (! $this->writable()) {
            return;
        }

        $vanished = array_diff_key(array_filter($this->targets, is_string(...), ARRAY_FILTER_USE_KEY), $anchors);
        $voted = array_keys(array_filter($vanished, fn (array $target): bool => $target['up'] + $target['down'] > 0));
        $vanished = array_diff_key($vanished, array_flip($this->stillShown($voted)));

        if ($vanished === []) {
            return;
        }

        $wasSaved = $this->settingsKey() === $this->savedFor;
        $this->targets = array_diff_key($this->targets, $vanished);
        $this->selected = isset($vanished[$this->selected ?? '']) ? null : $this->selected;
        $votes = array_sum(array_map(fn (array $target): int => $target['up'] + $target['down'], $vanished));

        if ($votes === 0) {
            $this->savedFor = $wasSaved ? $this->settingsKey() : $this->savedFor;

            return;
        }

        $one = count($vanished) === 1;
        $this->toast(($one ? 'A comment' : count($vanished).' comments').' already under the post '.($one ? 'is' : 'are').' no longer shown there: '
            .($one ? 'its ' : 'their ').$votes.' prepared '.($votes === 1 ? 'vote is' : 'votes are').' taken away.', 'warning');
        $this->change();
    }

    /**
     * Of these comments already under a boost's post, by their keys
     * (`p{comment}`), the ones the post still shows: visible and not deleted,
     * under a post that still takes comments — as the votes are made of them
     * (BuildStudioDiscussionVotesData), however many came since.
     *
     * @param  list<int|string>  $keys
     * @return list<string>
     */
    private function stillShown(array $keys): array
    {
        $plan = $keys !== [] ? StudioPlan::query()->find($this->planId) : null;
        $post = $plan !== null && $plan->isBoost() && $plan->target_post_id !== null ? Post::query()->find($plan->target_post_id) : null;

        if ($post === null || ! $post->canReceiveComments()) {
            return [];
        }

        return Comment::query()
            ->whereKey(array_map(fn (int|string $key): int => (int) substr((string) $key, 1), $keys))
            ->where('post_id', $post->id)
            ->where('status', CommentStatus::Visible)
            ->pluck('id')
            ->map(fn (mixed $id): string => 'p'.$id)
            ->all();
    }

    /**
     * The comments already under the post it shows now that it did not when
     * the editor read them — written since by a member, say — taken into the
     * settings with no votes yet, so that each can be opened and given votes
     * as the others are. Those already set keep their settings, and none
     * given no votes is a change: the votes as saved are still the saved ones.
     *
     * @param  array<int|string, array<string, mixed>>  $anchors  the comments votes are prepared on now (anchors()), read from the plan as it is
     */
    private function adoptAppeared(array $anchors): void
    {
        $appeared = array_diff_key(array_filter($anchors, fn (array $anchor): bool => $anchor['posted']), $this->targets);

        if ($appeared === []) {
            return;
        }

        $wasSaved = $this->settingsKey() === $this->savedFor;

        foreach (array_keys($appeared) as $key) {
            $this->targets[$key] = self::emptyTarget(self::TIMING[0], self::TIMING[1]);
        }

        $this->savedFor = $wasSaved ? $this->settingsKey() : $this->savedFor;
    }

    /** The settings are the saved votes' now: the saved ones preferred again, as drawn. */
    private function saved(): void
    {
        $this->keepSaved = true;
        $this->preview = null;
        $this->previewFor = '';
        $this->savedFor = $this->settingsKey();
        $this->rememberVoters();
    }

    /**
     * Drawn at random, the voters are as many as a comment's votes need, as
     * far as there are Personas to draw: one more than the most a comment
     * asks for, since its own Persona never votes on it. Chosen by hand, they
     * are the ones chosen.
     */
    private function growVoters(): void
    {
        if ($this->voterMode !== 'random') {
            return;
        }

        $need = max([0, ...array_map(fn (array $target): int => $target['up'] + $target['down'], $this->nodeTargets())]);
        $plan = array_filter($this->targets, is_string(...), ARRAY_FILTER_USE_KEY) !== [] ? StudioPlan::query()->find($this->planId) : null;

        // A comment already under the post: none of its writer, nor the Personas that voted on it on the site.
        foreach ($plan !== null ? $this->anchors($plan) : [] as $key => $anchor) {
            if ($anchor['posted'] && isset($this->targets[$key])) {
                $need = max($need, $this->targets[$key]['up'] + $this->targets[$key]['down'] + count($anchor['leftOut']) - 1);
            }
        }

        if ($need >= $this->voterCount) {
            $this->voterCount = max($this->voterCount, min($need + 1, count(app(PersonasQuery::class)->activeIds())));
        }
    }

    /**
     * How the voters are chosen, as the session kept it for this plan
     * (VOTERS_SESSION) — chosen by hand, the Personas voting now always among
     * them — or else drawn at random: as many as a draw starts with, or as
     * vote now if they are more, the Personas voting now kept in the draw
     * (BuildStudioDiscussionVotesData). Never the hand-chosen list of exactly
     * those voting, which one vote more would be short of.
     *
     * @param  list<int>  $voting  the Personas the saved comment votes are given to
     */
    private function restoreVoters(array $voting): void
    {
        $kept = session(self::VOTERS_SESSION.'.'.$this->planId);
        $kept = is_array($kept) ? $kept : [];
        $cap = count(app(PersonasQuery::class)->activeIds());

        if (($kept['mode'] ?? null) === 'manual') {
            $chosen = array_values(array_filter(array_map(intval(...), (array) ($kept['ids'] ?? [])), fn (int $id): bool => $id > 0));
            $this->voterMode = 'manual';
            $this->voterIds = array_values(array_unique([...$chosen, ...$voting]));
            $this->voterCount = is_int($kept['count'] ?? null) ? self::count($kept['count']) : count($this->voterIds);

            return;
        }

        $this->voterMode = 'random';
        $this->voterIds = [];
        $this->voterCount = min($cap, max(count($voting), is_int($kept['count'] ?? null) ? self::count($kept['count']) : self::DEFAULT_VOTERS));
    }

    /** How the voters are chosen, kept in the session for this plan (VOTERS_SESSION) as the votes saved were made. */
    private function rememberVoters(): void
    {
        if ($this->planId !== 0) {
            session()->put(self::VOTERS_SESSION.'.'.$this->planId, ['mode' => $this->voterMode, 'ids' => $this->voterIds, 'count' => $this->voterCount]);
        }
    }

    /**
     * The votes follow the settings: made again whenever the settings, the
     * draw or the comments are other than the votes were made of, and none
     * while the settings are the saved votes' and no new draw is asked.
     */
    private function sync(): void
    {
        if (! $this->drafted()) {
            if ($this->previewFor !== '') {
                $this->resetErrorBag();
            }

            // The last draw's voters stay: the saved votes were made of it.
            $this->preview = null;
            $this->previewFor = '';

            return;
        }

        if ($this->writable() && $this->previewFor !== $this->previewKey()) {
            $this->seed ??= random_int(1, 2_147_483_647);
            $this->makePreview();
        }
    }

    /** Whether the settings ask for other votes than the saved ones: changed, or drawn anew. */
    private function drafted(): bool
    {
        return $this->settingsKey() !== $this->savedFor || ! $this->keepSaved;
    }

    /**
     * Whether there are votes here not saved: the settings changed and the
     * votes they make — or would make, once what is marked is fixed — not the
     * saved ones.
     *
     * @param  list<array<string, mixed>>|null  $saved  the comment votes as saved, read when not given
     */
    private function pending(?array $saved = null): bool
    {
        if (! $this->writable() || ! $this->drafted()) {
            return false;
        }

        if ($this->preview === null) {
            return true;
        }

        $plan = $saved === null ? StudioPlan::query()->find($this->planId) : null;

        return self::comparable($this->preview) !== self::comparable($saved ?? ($plan !== null ? self::commentVotesOf($plan) : []));
    }

    private function makePreview(): void
    {
        $plan = $this->writablePlan();

        if ($plan === null) {
            return;
        }

        $this->resetErrorBag();
        $this->preview = null;
        $this->drawn = [];
        // A refused preview is marked as one, never as made: it is tried
        // again on the next request, since what it was short of — a Persona
        // able to vote, say — can come back without the settings changing,
        // and settings back at the saved votes still clear what it said.
        $this->previewFor = 'refused '.$this->previewKey();

        try {
            $built = app(BuildStudioDiscussionVotesData::class)->handle($plan, $this->settings());
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError($field, (string) ($messages[0] ?? ''));
            }

            return;
        }

        $this->preview = array_map(fn (StudioVoteData $vote): array => $vote->toArray(), $built->votes->votes);
        $this->drawn = $built->voters;
        $this->previewFor = $this->previewKey();
    }

    /** The settings as BuildStudioDiscussionVotesData takes them. */
    private function settings(): StudioDiscussionVotesSettings
    {
        [$targets, $posted] = [[], []];

        foreach ($this->targets as $node => $target) {
            if (is_string($node)) {
                $comment = (int) substr($node, 1);
                $posted[$comment] = new StudioDiscussionVoteTargetSettings(0, $target['up'], $target['down'], $target['priority'], $target['first'], $target['spread'], $target['moments'], commentId: $comment);

                continue;
            }

            $targets[$node] = new StudioDiscussionVoteTargetSettings($node, $target['up'], $target['down'], $target['priority'], $target['first'], $target['spread'], $target['moments']);
        }

        return new StudioDiscussionVotesSettings(
            voterMode: $this->voterMode,
            voterCount: $this->voterCount,
            voterIds: $this->voterIds,
            targets: $targets,
            seed: $this->seed ?? 1,
            keepSaved: $this->keepSaved,
            posted: $posted,
        );
    }

    /** What the settings ask for, in one value; a comment's priority asks for nothing by itself. */
    private function settingsKey(): string
    {
        return hash('xxh3', json_encode([
            $this->voterMode, $this->voterMode === 'manual' ? $this->voterIds : $this->voterCount,
            array_map(fn (array $target): array => [$target['up'], $target['down'], $target['first'], $target['spread'], $target['moments']], $this->targets),
        ], JSON_THROW_ON_ERROR));
    }

    /** What a preview is made from: the settings, the draw, and the comments as they were. */
    private function previewKey(): string
    {
        return $this->settingsKey().'|'.($this->seed ?? 0).'|'.($this->keepSaved ? 1 : 0).'|'.$this->treeFingerprint;
    }

    /**
     * The plan's comments in the tree's order.
     *
     * @return list<StudioDiscussionNode>
     */
    private function orderedNodes(): array
    {
        $nodes = StudioDiscussionNode::query()->where('studio_plan_id', $this->planId)->get()->keyBy('id');

        return array_map(
            fn (array $entry): StudioDiscussionNode => $nodes->get((int) $entry['row']['id']),
            StudioPlanDiscussionEditor::ordered($nodes->map(fn (StudioDiscussionNode $node): array => self::nodeRow($node))->values()->all()),
        );
    }

    /** @return array<string, mixed> */
    private static function nodeRow(StudioDiscussionNode $node): array
    {
        return ['id' => (int) $node->id, 'parentId' => $node->parent_id, 'offsetSeconds' => (int) $node->offset_seconds, 'sortOrder' => (int) $node->sort_order];
    }

    /** @param  list<StudioDiscussionNode>  $nodes */
    private static function treeOf(array $nodes): string
    {
        return hash('xxh3', json_encode(array_map(fn (StudioDiscussionNode $node): array => [(int) $node->id, $node->parent_id, $node->persona_user_id, (int) $node->offset_seconds], $nodes), JSON_THROW_ON_ERROR));
    }

    /**
     * The votes on comments as the plan has them saved, in the order they are cast.
     *
     * @return list<array<string, mixed>>
     */
    private static function commentVotesOf(StudioPlan $plan): array
    {
        return array_values(array_map(
            fn (StudioVoteData $vote): array => $vote->toArray(),
            array_filter(StudioVotesData::of($plan)->votes, fn (StudioVoteData $vote): bool => $vote->type === StudioActionType::VoteComment->value),
        ));
    }

    /**
     * Each vote in one value, its moment counted from its comment's — the
     * same once the comment, moved, takes it along — the list sorted.
     *
     * @param  list<array<string, mixed>>  $votes
     * @param  list<StudioDiscussionNode>  $nodes
     * @return list<string>
     */
    private static function hashes(array $votes, array $nodes): array
    {
        $moments = [];

        foreach ($nodes as $node) {
            $moments[(int) $node->id] = (int) $node->offset_seconds;
        }

        $hashes = array_map(fn (array $vote): string => hash('xxh3', json_encode(
            [...$vote, 'offsetSeconds' => (int) $vote['offsetSeconds'] - ($moments[(int) $vote['discussionNodeId']] ?? 0)],
            JSON_THROW_ON_ERROR,
        )), $votes);
        sort($hashes);

        return $hashes;
    }

    /**
     * Votes as a save compares them: who, which way, on what, when, and which
     * row, in the order they come — their places among the votes of one moment
     * compared, not the numbers those places were saved with, which a comment
     * deleted before them shifts.
     *
     * @param  list<array<string, mixed>>  $votes
     * @return list<array<int, mixed>>
     */
    private static function comparable(array $votes): array
    {
        $rows = array_map(fn (array $vote): array => [(int) $vote['offsetSeconds'], (int) $vote['sortOrder'], $vote['id'], $vote['personaUserId'], $vote['voteType'], $vote['discussionNodeId'], $vote['commentId'] ?? null], $votes);
        sort($rows);

        return array_map(fn (array $row): array => [$row[0], ...array_slice($row, 2)], $rows);
    }

    /** What stands in the way of a save, said with whose vote it is when it is not a comment's. */
    private static function obstacle(ValidationException $exception, int $others): string
    {
        foreach ($exception->errors() as $field => $messages) {
            $message = (string) ($messages[0] ?? '');

            if (preg_match('/^votes\.(\d+)\./', $field, $match) === 1 && (int) $match[1] < $others) {
                return 'A vote on the post or its questions saved earlier stands in the way: '.$message.' Fix it on Post · Votes.';
            }

            return $message;
        }

        return 'These votes can’t be saved.';
    }

    /**
     * Votes as the summary lists them: when — after the post and after the
     * comment — who, on which comment, which way, and what keeps a saved one
     * from being cast.
     *
     * @param  list<array<string, mixed>>  $votes
     * @param  Collection<int, User>  $people
     * @param  array<int|string, array<string, mixed>>  $anchors  the comments voted on, by key (anchors())
     * @param  array<int, string>  $problems
     * @return list<array<string, mixed>>
     */
    private function rows(array $votes, Collection $people, array $anchors, array $problems): array
    {
        return array_map(function (array $vote) use ($people, $anchors, $problems): array {
            $anchor = $anchors[self::voteKey($vote)] ?? null;

            return [
                'persona' => StudioPlanFormat::author($people->get($vote['personaUserId'])),
                'label' => $anchor['label'] ?? 'A deleted comment',
                'body' => $anchor !== null ? Str::limit((string) $anchor['body'], 60) : '',
                'vote' => $vote['voteType'],
                'when' => '+'.StudioPlanDiscussionEditor::relative((int) $vote['offsetSeconds']),
                'after' => $anchor !== null ? '+'.StudioPlanDiscussionEditor::relative((int) $vote['offsetSeconds'] - (int) $anchor['offset']).' after it' : '',
                'offset' => (int) $vote['offsetSeconds'],
                'problem' => $vote['id'] !== null ? ($problems[(int) $vote['id']] ?? null) : null,
            ];
        }, $votes);
    }

    /**
     * The Voters tab: each voter with the comments it votes up and down and
     * the ones it writes, from the preview, or the saved votes when there is
     * none.
     *
     * @param  list<array<string, mixed>>  $votes
     * @param  list<int>  $voterIds
     * @param  Collection<int, User>  $people
     * @param  array<int|string, string>  $labels
     * @param  array<int, list<string>>  $wrote
     * @return array<string, mixed>
     */
    private function voterTable(array $votes, array $voterIds, Collection $people, array $labels, array $wrote): array
    {
        $by = [];

        foreach ($votes as $vote) {
            $by[$vote['personaUserId']][$vote['voteType']][] = $labels[self::voteKey($vote)] ?? '?';
        }

        foreach ($by as $id => $ways) {
            foreach ($ways as $way => $list) {
                sort($by[$id][$way], SORT_NATURAL);
            }
        }

        $search = mb_strtolower(ltrim(trim($this->votersSearch), '@'));
        $rows = [];

        foreach (array_values(array_unique([...$voterIds, ...array_keys($by)])) as $id) {
            $persona = StudioPlanFormat::author($people->get($id));
            $voting = isset($by[$id]);
            $writes = $wrote[$id] ?? [];

            if (($this->votersFilter === 'voting' && ! $voting) || ($this->votersFilter === 'idle' && $voting) || ($this->votersFilter === 'writers' && $writes === [])
                || ($search !== '' && ! str_contains(mb_strtolower(($persona['name'] ?? '').' '.($persona['username'] ?? '')), $search))) {
                continue;
            }

            $rows[] = ['persona' => $persona, 'voting' => $voting, 'up' => $by[$id]['up'] ?? [], 'down' => $by[$id]['down'] ?? [], 'writes' => $writes];
        }

        usort($rows, fn (array $a, array $b): int => [$b['voting'], $a['persona']['name'] ?? ''] <=> [$a['voting'], $b['persona']['name'] ?? '']);

        return [
            'rows' => $rows,
            'pool' => count(array_unique([...$voterIds, ...array_keys($by)])),
            'voting' => count($by),
        ];
    }

    /**
     * Each comment's votes as set here, for the discussion tree to show beside
     * its moment: how many up and down, whether that is not saved yet, and
     * what stands in the way of them.
     *
     * @param  array<int|string, array<string, mixed>>  $anchors  the comments votes are prepared on, by key (anchors())
     * @param  list<array<string, mixed>>  $saved
     * @param  list<int>  $eligible
     * @param  array<int, string>  $problems
     * @return array<int|string, array{up: int, down: int, changed: bool, problem: string|null}>
     */
    private function summaryOf(array $anchors, array $saved, array $eligible, array $problems): array
    {
        $summary = [];

        foreach ($anchors as $key => $anchor) {
            $target = $this->targets[$key] ?? self::emptyTarget(self::TIMING[0], self::TIMING[1]);
            $savedOn = self::on($saved, $key);
            $up = count(array_filter($savedOn, fn (array $vote): bool => $vote['voteType'] === 'up'));

            $summary[$key] = [
                'up' => $target['up'],
                'down' => $target['down'],
                'changed' => $this->unsaved && ($this->preview !== null
                    ? self::moments(self::on($this->preview, $key)) !== self::moments($savedOn)
                    : [$target['up'], $target['down']] !== [$up, count($savedOn) - $up]),
                'problem' => $this->problemOf($key, $anchor['leftOut'], $target, $eligible, $problems, $savedOn),
            ];
        }

        return $summary;
    }

    /**
     * What stands in the way of a comment's votes: what the settings ask for
     * that can't be made, the voters it is short, or what keeps a saved vote
     * on it from being cast.
     *
     * @param  list<int>  $leftOut  who never votes on it: its writer, and for a comment already under the post who voted on it there
     * @param  array{up: int, down: int, priority: string, first: int, spread: int, moments: array<int, int>}  $target
     * @param  list<int>  $eligible
     * @param  array<int, string>  $problems
     * @param  list<array<string, mixed>>  $savedOn
     */
    private function problemOf(int|string $key, array $leftOut, array $target, array $eligible, array $problems, array $savedOn): ?string
    {
        $errors = $this->getErrorBag();
        $can = count(array_diff($eligible, $leftOut));
        $short = $this->voterMode === 'manual' ? max(0, $target['up'] + $target['down'] - $can) : 0;

        foreach (["targets.{$key}", "timing.{$key}"] as $field) {
            if ($errors->has($field)) {
                return $errors->first($field);
            }
        }

        if ($short > 0) {
            return 'Needs '.($target['up'] + $target['down']).' voters; '.$can.' can vote on it — '.$short.' short.';
        }

        foreach ($savedOn as $vote) {
            if ($vote['id'] !== null && isset($problems[(int) $vote['id']])) {
                return $problems[(int) $vote['id']];
            }
        }

        return null;
    }

    /**
     * The breakdown of the comment opened beside the tree: the comment, its
     * votes as set here — how many, its priority, when they come — and each
     * vote as it stands: who casts it, which way, and when. A comment already
     * under the post has no priority: it takes no share of the totals.
     *
     * @param  array<string, mixed>  $anchor  the comment opened (anchors())
     * @param  list<array<string, mixed>>  $shown
     * @param  Collection<int, User>  $people
     * @param  array<int|string, array<string, mixed>>  $anchors
     * @param  array<int, string>  $problems
     * @return array<string, mixed>
     */
    private function breakdown(array $anchor, array $shown, Collection $people, array $anchors, array $problems, bool $boost): array
    {
        $key = $anchor['key'];
        $target = $this->targets[$key];

        return [
            'id' => $key,
            'posted' => $anchor['posted'],
            'label' => $anchor['label'],
            'replyTo' => $anchor['parent'],
            'persona' => StudioPlanFormat::author($people->get($anchor['writer'])),
            'body' => Str::limit((string) $anchor['body'], 180),
            'at' => '+'.StudioPlanDiscussionEditor::relative((int) $anchor['offset']),
            'from' => $boost ? 'the start' : 'the post',
            ...$target,
            'chips' => [
                'first' => self::chips(StudioPlanPostVotesEditor::FIRST_CHOICES, [$target['first']]),
                'spread' => self::chips(StudioPlanPostVotesEditor::SPREAD_CHOICES, [$target['spread']]),
            ],
            'window' => self::window((int) $anchor['offset'], $target, self::on($shown, $key)),
            'changed' => $this->summary[$key]['changed'] ?? false,
            'problem' => $this->summary[$key]['problem'] ?? null,
            'waiting' => $this->drafted() && $this->preview === null,
            'votes' => $this->rows(self::on($shown, $key), $people, $anchors, $problems),
        ];
    }

    /**
     * The tree's Timing tab: every comment, reply and vote on them in the order
     * they come after the post — a comment before the votes at its moment —
     * each with who, what it comes after and when, and its moment to change:
     * a comment with its votes as set here, a vote with whether it is not
     * saved and what keeps it from being cast. A boost's comments already
     * under its post are among them at their own moments — fixed, never
     * moved here — with the votes prepared on them.
     *
     * @param  array<int|string, array<string, mixed>>  $anchors  the comments votes are prepared on, by key (anchors())
     * @param  list<array<string, mixed>>  $shown
     * @param  list<array<string, mixed>>  $saved
     * @param  Collection<int, User>  $people
     * @param  array<int, string>  $problems
     * @return list<array<string, mixed>>
     */
    private function timing(array $anchors, array $shown, array $saved, Collection $people, array $problems, bool $boost): array
    {
        $kept = array_flip(array_map(fn (array $vote): string => implode('|', [$vote['personaUserId'], self::voteKey($vote), $vote['voteType'], (int) $vote['offsetSeconds']]), $saved));
        $rows = [];

        foreach ($anchors as $key => $anchor) {
            $reply = $anchor['parent'] !== null;

            $rows[] = [
                'kind' => $reply ? 'reply' : 'comment',
                'key' => 'node-'.$key,
                'node' => $key,
                'posted' => $anchor['posted'],
                'persona' => null,
                'action' => ($anchor['posted'] ? ($reply ? 'Existing reply ' : 'Existing comment ') : ($reply ? 'Reply ' : 'Comment ')).$anchor['label'],
                'who' => StudioPlanFormat::author($people->get($anchor['writer'])),
                'parent' => $reply ? $anchor['parent'] : 'Post',
                'seconds' => (int) $anchor['offset'],
                'after' => $reply && $anchor['parentOffset'] !== null ? '+'.StudioPlanDiscussionEditor::relative(max(0, (int) $anchor['offset'] - (int) $anchor['parentOffset'])) : null,
                'dependency' => match (true) {
                    $anchor['posted'] => 'Already posted',
                    $reply => 'After '.$anchor['parent'].' at +'.StudioPlanDiscussionEditor::relative((int) $anchor['parentOffset']),
                    default => $boost ? 'After the start' : 'After the post',
                },
                'votes' => [$this->summary[$key]['up'] ?? 0, $this->summary[$key]['down'] ?? 0],
                'window' => self::window((int) $anchor['offset'], $this->targets[$key] ?? self::emptyTarget(self::TIMING[0], self::TIMING[1]), self::on($shown, $key)),
                'vote' => null,
                'changed' => $this->summary[$key]['changed'] ?? false,
                'problem' => $this->summary[$key]['problem'] ?? null,
                'order' => 0,
            ];
        }

        foreach ($shown as $vote) {
            $key = self::voteKey($vote);
            $anchor = $anchors[$key] ?? null;

            if ($anchor === null) {
                continue;
            }

            $rows[] = [
                'kind' => 'vote',
                'key' => 'vote-'.$key.'-'.$vote['personaUserId'],
                'node' => $key,
                'posted' => $anchor['posted'],
                'persona' => (int) $vote['personaUserId'],
                'action' => $vote['voteType'] === 'up' ? 'Vote up' : 'Vote down',
                'who' => StudioPlanFormat::author($people->get($vote['personaUserId'])),
                'parent' => $anchor['label'],
                'seconds' => (int) $vote['offsetSeconds'],
                'after' => '+'.StudioPlanDiscussionEditor::relative((int) $vote['offsetSeconds'] - (int) $anchor['offset']),
                'dependency' => 'After '.$anchor['label'].' at +'.StudioPlanDiscussionEditor::relative((int) $anchor['offset']),
                'votes' => null,
                'window' => null,
                'vote' => $vote['voteType'],
                'changed' => $this->unsaved && ! isset($kept[implode('|', [$vote['personaUserId'], $key, $vote['voteType'], (int) $vote['offsetSeconds']])]),
                'problem' => $vote['id'] !== null ? ($problems[(int) $vote['id']] ?? null) : null,
                'order' => 1,
            ];
        }

        // By moment; a comment of the plan's own before one already there at the same moment, which comes before the votes.
        usort($rows, fn (array $a, array $b): int => [$a['seconds'], $a['order']] <=> [$b['seconds'], $b['order']]);

        return $rows;
    }

    /**
     * What is not saved, comment by comment, for the step's question before
     * leaving: each changed comment's votes as set here and as saved, or what
     * stands in the way of saving them.
     *
     * @param  array<int|string, array<string, mixed>>  $anchors
     * @param  list<array<string, mixed>>  $saved
     * @return list<array{label: string, text: string, problem: bool}>
     */
    private function changes(array $anchors, array $saved): array
    {
        $changes = [];

        foreach ($anchors as $key => $anchor) {
            $entry = $this->summary[$key] ?? null;

            if ($entry === null || (! $entry['changed'] && $entry['problem'] === null)) {
                continue;
            }

            $savedOn = self::on($saved, $key);
            $up = count(array_filter($savedOn, fn (array $vote): bool => $vote['voteType'] === 'up'));
            $now = '+'.$entry['up'].' / −'.$entry['down'];
            $was = '+'.$up.' / −'.(count($savedOn) - $up);

            $changes[] = [
                'label' => $anchor['label'],
                'text' => $entry['problem'] ?? ($now === $was ? $now.' · other voters or moments than saved' : $now.' · saved '.$was),
                'problem' => $entry['problem'] !== null,
            ];
        }

        return $changes;
    }

    /**
     * The votes on one comment: one of the plan's own by its id, one already
     * under the post by `p{comment}`.
     *
     * @param  list<array<string, mixed>>  $votes
     * @return list<array<string, mixed>>
     */
    private static function on(array $votes, int|string $node): array
    {
        return array_values(array_filter($votes, fn (array $vote): bool => self::voteKey($vote) === $node));
    }

    /**
     * What a vote is on, as the targets key it: its comment's id, or
     * `p{comment}` for one already under the post.
     *
     * @param  array<string, mixed>  $vote
     */
    private static function voteKey(array $vote): int|string
    {
        return ($vote['commentId'] ?? null) !== null ? 'p'.$vote['commentId'] : (int) $vote['discussionNodeId'];
    }

    /** A target as a request names it: a comment's id, or `p{comment}` for one already under the post; none for anything else. */
    private static function targetKey(mixed $key): int|string|null
    {
        return match (true) {
            is_int($key) && $key > 0 => $key,
            is_string($key) && preg_match('/^[1-9]\d{0,18}$/', $key) === 1 => (int) $key,
            is_string($key) && preg_match('/^p[1-9]\d{0,18}$/', $key) === 1 => $key,
            default => null,
        };
    }

    /**
     * The plan's own comments' votes as set here: what the totals add up and
     * share out.
     *
     * @return array<int, array{up: int, down: int, priority: string, first: int, spread: int, moments: array<int, int>}>
     */
    private function nodeTargets(): array
    {
        return array_filter($this->targets, is_int(...), ARRAY_FILTER_USE_KEY);
    }

    /** @return array{up: int, down: int, priority: string, first: int, spread: int, moments: array<int, int>} */
    private static function emptyTarget(int $first, int $spread): array
    {
        return ['up' => 0, 'down' => 0, 'priority' => 'normal', 'first' => $first, 'spread' => $spread, 'moments' => []];
    }

    /**
     * Every comment votes are prepared on here, by its key, in the order the
     * tree draws them: the plan's own — C1, C2, … at their moments after the
     * post — then, for a boost, each comment already under its post the post
     * still shows and the plan did not write itself (StudioBoostThread::shownFor(),
     * writtenBy()): the latest, and every one with votes prepared on it,
     * however old — E1, E2, … as the tree names them (postedLabels()), at its
     * own moment after the start, never before it
     * (BuildStudioDiscussionVotesData::postedMoment()). Each with its writer,
     * who never votes on it, the others who never do — a Persona that voted on
     * a comment already there on the site, or that another approved or running
     * plan of the post is still to vote on it with (StudioBoostCastVotes) —
     * and that comment's score on the site now.
     *
     * @param  list<StudioDiscussionNode>|null  $nodes  the plan's comments in the tree's order, when already read
     * @return array<int|string, array{key: int|string, posted: bool, label: string, writer: int, offset: int, body: string, parent: string|null, parentOffset: int|null, leftOut: list<int>, score: int}>
     */
    private function anchors(StudioPlan $plan, ?array $nodes = null): array
    {
        $nodes ??= $this->orderedNodes();
        $labels = StudioPlanDiscussionEditor::labels(StudioPlanDiscussionEditor::ordered(array_map(fn (StudioDiscussionNode $node): array => self::nodeRow($node), $nodes)));
        $byId = [];
        $anchors = [];

        foreach ($nodes as $node) {
            $byId[(int) $node->id] = $node;
        }

        foreach ($nodes as $node) {
            $parent = $node->parent_id !== null ? ($byId[(int) $node->parent_id] ?? null) : null;

            $anchors[(int) $node->id] = [
                'key' => (int) $node->id,
                'posted' => false,
                'label' => $labels[(int) $node->id] ?? '',
                'writer' => (int) $node->persona_user_id,
                'offset' => (int) $node->offset_seconds,
                'body' => (string) $node->body,
                'parent' => $parent !== null ? ($labels[(int) $parent->id] ?? '') : null,
                'parentOffset' => $parent !== null ? (int) $parent->offset_seconds : null,
                'leftOut' => [(int) $node->persona_user_id],
                'score' => 0,
            ];
        }

        $post = $plan->isBoost() && $plan->target_post_id !== null ? Post::query()->find($plan->target_post_id) : null;

        if ($post === null || ! $post->canReceiveComments()) {
            return $anchors;
        }

        $thread = StudioBoostThread::shownFor($post, $plan);
        $written = StudioBoostThread::writtenBy($plan);
        $names = $thread->postedLabels($written);
        $voted = StudioBoostCastVotes::commentVoters($plan, withScheduled: true);
        $scores = Comment::query()->whereKey(array_column($thread->comments, 'id'))->get(['id', 'upvotes_count', 'downvotes_count'])
            ->mapWithKeys(fn (Comment $comment): array => [(int) $comment->id => (int) $comment->upvotes_count - (int) $comment->downvotes_count])->all();
        $moments = array_column(array_map(fn (array $comment): array => [$comment['id'], BuildStudioDiscussionVotesData::postedMoment($plan, $comment['created_at'])], $thread->comments), 1, 0);

        foreach ($thread->comments as $comment) {
            if (isset($written[$comment['id']])) {
                continue;
            }

            $anchors['p'.$comment['id']] = [
                'key' => 'p'.$comment['id'],
                'posted' => true,
                'label' => $names[$comment['id']] ?? '',
                'writer' => $comment['user_id'],
                'offset' => $moments[$comment['id']],
                'body' => $comment['body'],
                // Under a comment already there, or under one the plan wrote: named, and timed, as its own.
                'parent' => $comment['parent_id'] !== null ? ($names[$comment['parent_id']] ?? $anchors[$written[$comment['parent_id']] ?? 0]['label'] ?? null) : null,
                'parentOffset' => $comment['parent_id'] !== null ? (isset($names[$comment['parent_id']]) ? ($moments[$comment['parent_id']] ?? null) : ($anchors[$written[$comment['parent_id']] ?? 0]['offset'] ?? null)) : null,
                'leftOut' => array_values(array_unique([$comment['user_id'], ...$voted[$comment['id']] ?? []])),
                'score' => $scores[$comment['id']] ?? 0,
            ];
        }

        return $anchors;
    }

    /**
     * Votes on one comment as its counts compare them: who, which way, when.
     *
     * @param  list<array<string, mixed>>  $votes
     * @return list<array<int, mixed>>
     */
    private static function moments(array $votes): array
    {
        $rows = array_map(fn (array $vote): array => [$vote['personaUserId'], $vote['voteType'], (int) $vote['offsetSeconds']], $votes);
        sort($rows);

        return $rows;
    }

    /**
     * A comment's votes in time: when the first and the last come after the
     * post, and after the comment — as they stand, or as asked while they
     * can't be made.
     *
     * @param  array{up: int, down: int, priority: string, first: int, spread: int, moments: array<int, int>}  $target
     * @param  list<array<string, mixed>>  $votes  the votes on it as they stand
     */
    private static function window(int $comment, array $target, array $votes): string
    {
        $count = $target['up'] + $target['down'];
        $moments = $votes !== []
            ? array_map(fn (array $vote): int => (int) $vote['offsetSeconds'], $votes)
            : [$comment + $target['first'], $comment + $target['first'] + ($count > 1 ? $target['spread'] : 0)];

        if ($count === 0 && $votes === []) {
            return 'No votes';
        }

        [$first, $last] = [min($moments), max($moments)];

        return '+'.StudioPlanDiscussionEditor::relative($first).($last > $first ? ' → +'.StudioPlanDiscussionEditor::relative($last) : '')
            .' after the post · from '.StudioPlanDiscussionEditor::relative($first - $comment).' after the comment';
    }

    /**
     * The moments offered, and the ones the comments have: on when every
     * comment has it.
     *
     * @param  array<int, string>  $offered
     * @param  list<int>  $values
     * @return list<array{seconds: int, label: string, on: bool}>
     */
    private static function chips(array $offered, array $values): array
    {
        foreach ($values as $value) {
            $offered[$value] ??= StudioPlanDiscussionEditor::relative((int) $value);
        }

        ksort($offered);

        return array_map(fn (int $seconds, string $label): array => ['seconds' => $seconds, 'label' => $label, 'on' => $values === [$seconds]], array_keys($offered), $offered);
    }

    /** @return Collection<int, User> the active Personas listed to choose, matching the search, in the post language's tiers */
    private function personaList(): Collection
    {
        $language = $this->planId !== 0 ? StudioPlan::query()->whereKey($this->planId)->value('language') : null;

        return app(PersonasQuery::class)->activeChoices(mb_substr(trim($this->voterSearch), 0, 100), self::PERSONA_LIST, is_string($language) ? $language : null);
    }

    /** A count as a field holds it: a whole number, none at least, never more than a plan may prepare. */
    private static function count(int $value): int
    {
        return max(0, min(StudioVoteValidationRules::MOST_VOTES, $value));
    }

    /** The plan to write to while this editor may write: one deleted meanwhile is refused as gone. */
    private function writablePlan(): ?StudioPlan
    {
        if (! $this->writable()) {
            return null;
        }

        $plan = StudioPlan::query()->find($this->planId);

        if ($plan === null) {
            $this->refuse(CannotManageStudioPlanException::becausePlanIsGone());
        }

        return $plan;
    }

    private function writable(): bool
    {
        return $this->planId !== 0 && ! $this->gone && ! $this->closed && ! $this->conflict;
    }

    /** What a refusal leaves this editor — gone, closed or in conflict — said as both vote editors say it (StudioPlanRefusal). */
    private function refuse(CannotManageStudioPlanException $exception): void
    {
        match (true) {
            $exception->isGone() => $this->gone = true,
            $exception->isNotDraft() => $this->closed = true,
            $exception->isStale() => $this->conflict = true,
            default => null,
        };

        $this->toast(StudioPlanRefusal::votesMessage($exception));
    }

    private function admin(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function toast(string $message, string $tone = 'error'): void
    {
        $this->dispatch('rg-admin-toast', message: $message, tone: $tone);
    }
}
