<?php

namespace App\Livewire\Admin;

use App\Actions\Studio\ApplyStudioDiscussionGenerationAction;
use App\Actions\Studio\KeepStudioDiscussionAction;
use App\Actions\Studio\RequestStudioDiscussionGenerationAction;
use App\Actions\Studio\RetimeStudioBoostDiscussionAction;
use App\Actions\Studio\SaveStudioDiscussionTreeAction;
use App\Data\Studio\SavedStudioDiscussion;
use App\Data\Studio\StudioDiscussionData;
use App\Data\Studio\StudioDiscussionGenerationData;
use App\Data\Studio\StudioDiscussionNodeData;
use App\Enums\CommentStatus;
use App\Enums\StudioActionType;
use App\Enums\StudioDiscussionGenerationError;
use App\Enums\StudioDiscussionGenerationMode;
use App\Enums\StudioDiscussionGenerationStatus;
use App\Enums\StudioPlanPublicationMode;
use App\Enums\StudioThreadMood;
use App\Enums\UserRole;
use App\Enums\VoteType;
use App\Exceptions\Studio\CannotApplyStudioDiscussionGenerationException;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Exceptions\Studio\CannotRequestStudioDiscussionGenerationException;
use App\Filament\Resources\StudioPlans\StudioPlanFormat;
use App\Filament\Support\AdminTimeZone;
use App\Models\Comment;
use App\Models\Post;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Models\StudioPlanDiscussionGeneration;
use App\Models\StudioPlanVote;
use App\Models\User;
use App\Queries\Personas\PersonasQuery;
use App\Queries\Studio\StudioFlaggedCommentsQuery;
use App\Queries\Studio\StudioPlanThreadQuery;
use App\Support\Studio\StudioBoostThread;
use App\Support\Studio\StudioDiscussionValidationRules;
use App\Support\Studio\StudioThreadTimeline;
use App\Support\StudioAi\StudioDiscussionContext;
use App\Support\StudioAi\StudioLanguage;
use App\Support\StudioAi\StudioPostTextContext;
use App\Support\StudioAi\StudioPostWriter;
use App\Support\StudioAi\StudioThreadWriter;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * The editor's Discussion step (docs/architecture/studio-plans.md, "The
 * editor"), working as the prototype's does: Discussion settings — how many
 * comments, and the thread's mood, drawn at random unless one is pinned;
 * which Persona writes which comment is the generation's to decide —
 * Generate tree under them, and the discussion tree: each comment with
 * Reply, Edit, Regenerate and Delete. The votes on the comments are
 * StudioPlanDiscussionVotesEditor's: this editor keeps the places it draws
 * in — its cards beside the settings, a comment's breakdown beside the tree,
 * the tree's Voters tab, and its Timing tab, where the comments and the votes
 * on them come in one list and a comment moved there is moved here
 * (OFFSET_EVENT) — and each comment's votes, drawn as saved and then as that
 * editor sets them. The settings are the next tree's, not the plan's: they are
 * kept in the session for the plan (SETTINGS_SESSION), and with none kept they
 * are the ones the last whole tree was asked with.
 *
 * Every change is written to the plan at once, as the Post step's photo is:
 * a comment saved from its dialog, deleted, or given another moment, through
 * SaveStudioDiscussionTreeAction — the one way a discussion is written. What
 * AI writes is taken in through ApplyStudioDiscussionGenerationAction the
 * moment it is ready: a whole tree, which replaces a discussion with comments
 * only once that is confirmed, or one comment written again. Delete and
 * Regenerate can be undone from their toast — the comments deleted come
 * back, the comment written again gets its text back — until the discussion
 * is written or read again. A tree written for an earlier title or
 * description, or in another language than the post's now, says so, until it
 * is generated again or kept as is — one in another language nobody changed
 * since it was taken in giving way to the thread the Post step writes again
 * in the post's (StudioPlanThreadQuery::untouched()), and a thread on its
 * way in the language before, ended for it, settling as no failure; a
 * comment whose text the generation's checks still turned down is marked
 * (StudioFlaggedCommentsQuery). Nothing is published.
 *
 * Generations run on the queue, one at a time for a plan. What this page
 * waits for is the generation its request returned — read from that one
 * alone, a whole tree or the comment it names, since it may be one another tab
 * or administrator asked for earlier (follow()). While it is on its way the
 * component is read again every few seconds until it settles — also while
 * the step is hidden, so a thread the Post step's Generate post asked for is
 * taken in there — the whole tree drawn as placeholders, or the comment being
 * written again faded; one that finished while no page waited for it is taken
 * in when the step opens (resume()). It lives as long as the plan's editor
 * page does, hidden on the other steps.
 *
 * Comments for a published post (a boost) are drawn among the comments
 * already under it — E1, E2, … fixed at their own moments, members' and
 * Personas' alike, never edited, moved or written again here — each comment
 * on the post with Reply, which answers it from the start on, never before
 * it. A moment is then after the start, and shown in the administrator's
 * time zone too. Re-time places every comment of the plan again around
 * them (StudioThreadTimeline). For a member's post, Generate tree always asks
 * first, with whether the administrator checked that everyone shown is an
 * adult — unchecked every time it asks, and what that one request is
 * written with.
 *
 * One version for the whole plan: every write here or in the editor around
 * it raises it, and each says so with `studio-plan-version-moved` — the plan,
 * the version it was written from and the one it left. Such a move is taken
 * only when the plan is at that version now and its discussion is still the
 * one this page last read or wrote (`treeFingerprint`): what the browser says
 * is never enough. Any other — another administrator's save — is not, and
 * Reload is asked for; a Reload of either editor is said to the other with
 * `studio-plan-reloaded`. Every request checks the viewer may still manage
 * plans.
 */
final class StudioPlanDiscussionEditor extends Component
{
    /** What the two editors of a plan say a write of theirs moved its version with. */
    public const VERSION_EVENT = 'studio-plan-version-moved';

    /** What the two editors of a plan say a Reload of theirs drew the plan at. */
    public const RELOAD_EVENT = 'studio-plan-reloaded';

    /** Said by the Timing tab, drawn by the votes editor, with a comment and the moment it is moved to. */
    public const OFFSET_EVENT = 'studio-discussion-offset';

    /**
     * Said by the plan's editor once it saved the post for Generate tree,
     * clicked while the post had changes: the generation goes on from the
     * post as saved. Said `confirmed` by Generate post and Write the thread
     * again on the Post step, which asked before replacing any comment.
     */
    public const GENERATE_EVENT = 'studio-discussion-generate';

    /** Said once a generation is asked for here, so the Post step shows the thread on its way. */
    public const ASKED_EVENT = 'studio-discussion-asked';

    /**
     * Where the plan's editor keeps, by plan, its word that the thread it
     * asks for — Generate post's, or Write the thread again — may replace the
     * discussion without asking here: asked already on the Post step, or with
     * nothing to replace there and then — for the discussion as it was then
     * (discussionFingerprint()), and no other. Taken once (generateSaved()).
     */
    public const CONFIRMED_SESSION = 'rg-admin-studio-thread-confirmed';

    /** Said by the plan's editor when the Discussion step comes on screen again. */
    public const SHOWN_EVENT = 'studio-discussion-shown';

    /** Seconds between reads while a generation is on its way. */
    public const POLL_SECONDS = 3;

    /** The units a moment after the post is given in, in seconds. */
    public const UNITS = ['min' => 60, 'h' => 3600, 'd' => 86400];

    /**
     * Where the Discussion settings as last set here — the count and the
     * mood — are kept in the session, by plan: they
     * outlive the page, opened again or by a save of a new publication, whose
     * editor opens anew and generates there when Generate tree asked for the
     * save.
     */
    public const SETTINGS_SESSION = 'rg-admin-studio-discussion-settings';

    /** The most Personas offered in a comment's dialog. */
    private const DIALOG_PERSONAS = 12;

    #[Locked]
    public int $planId = 0;

    /** The plan's lock_version as this page last read or wrote it. */
    #[Locked]
    public int $lockVersion = 0;

    /** The discussion as this page last read or wrote it, in one value (fingerprintOf()). */
    #[Locked]
    public string $treeFingerprint = '';

    /** Whether the plan moved to a version this page did not write, so nothing here is written until Reload. */
    #[Locked]
    public bool $conflict = false;

    /** Whether the plan was deleted meanwhile. */
    #[Locked]
    public bool $gone = false;

    /** Whether the plan is past its Draft. */
    #[Locked]
    public bool $closed = false;

    /** How many comments and replies a whole tree is to have; none is no discussion. */
    public int $totalCount = 15;

    /** The mood a whole tree is pinned to (StudioThreadMood); none draws one at random for each tree. */
    public string $mood = '';

    /** The discussion tree's tab on screen: its comments, their voters, or their timing. */
    public string $tab = 'tree';

    /** The generation this page waits for, to take in the moment it is ready. */
    #[Locked]
    public ?int $awaiting = null;

    /** The comment that generation writes again, when it writes one. */
    #[Locked]
    public ?int $rewriting = null;

    /** Why the last whole tree asked for was not taken in. */
    #[Locked]
    public ?string $failure = null;

    /** Whether Generate is asking before it replaces the discussion — or, for a member's post, before it writes any. */
    #[Locked]
    public bool $confirmingGenerate = false;

    /**
     * For a member's post: whether the administrator checked that everyone
     * shown is an adult, for the tree Generate asks for now. Unchecked every
     * time it asks.
     */
    public bool $adultsChecked = false;

    /** The comment Delete is asking about. */
    #[Locked]
    public ?int $deleting = null;

    /**
     * The comment dialog: what it does — edit a comment, reply to one, reply
     * to a comment already under a boost's post, or write a new one on the
     * post — the comment it edits, the comment it replies to, and the
     * comment already there it answers.
     *
     * @var array{mode: string, id: int|null, parentId: int|null, postedId?: int|null}|null
     */
    #[Locked]
    public ?array $dialog = null;

    /** Who writes the comment in the dialog. */
    #[Locked]
    public ?int $dialogPersona = null;

    public string $dialogBody = '';

    /** When the comment in the dialog comes, in seconds after the post. */
    public int $dialogSeconds = 0;

    /** The unit that moment is given in: min, h or d. */
    public string $dialogUnit = 'min';

    /** The search over the Personas offered in the dialog. */
    public string $dialogSearch = '';

    /**
     * What Undo puts back: the comments the last change took or wrote again,
     * as they were before it, and the token its toast's Undo carries. Gone
     * once the discussion is written or read again.
     *
     * @var array{token: string, rows: list<array<string, mixed>>}|null
     */
    #[Locked]
    public ?array $undo = null;

    /**
     * Whether the step was last drawn before the photo's analysis was
     * complete, so Generate tree waited for it: looked at again when the step
     * comes on screen, and every few seconds on it while the analysis runs.
     */
    #[Locked]
    public bool $waitsForAnalysis = false;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage-studio-plans'), 403);
    }

    /**
     * Keeps the plan's editor's word that its thread may replace the
     * discussion unasked — the discussion as it is now, which a comment
     * saved before the thread is asked for makes another — and returns it to
     * say with the request. Given only because nobody changed the discussion
     * since it was taken in (`whileUntouched`), it holds only while that
     * stays true: the thread asked for on it is taken in only then
     * (`while_untouched`, ApplyStudioDiscussionGenerationAction).
     */
    public static function confirmFor(int $planId, bool $whileUntouched = false): string
    {
        $token = Str::random(32);
        session()->put(self::CONFIRMED_SESSION.'.'.$planId, ['token' => $token, 'discussion' => self::discussionFingerprint($planId), 'whileUntouched' => $whileUntouched]);

        return $token;
    }

    /**
     * Whether a move said with VERSION_EVENT is the writes of one editor in
     * a row and nothing else: one, or — media kept with the language chosen
     * for it (EditsStudioPlan::keepChosenLanguage()) — two the plan's editor
     * made one after the other in one request, each from the version the one
     * before it left, and said once, at the end. Never more.
     */
    public static function isOneMove(int $previous, int $current, mixed $writes = 1): bool
    {
        $writes = is_numeric($writes) ? max(1, min(2, (int) $writes)) : 1;

        return $current === $previous + $writes;
    }

    /** The word kept for the plan's thread, while it is not taken. */
    public static function confirmationFor(int $planId): ?string
    {
        $kept = session(self::CONFIRMED_SESSION.'.'.$planId);
        $token = is_array($kept) ? ($kept['token'] ?? null) : null;

        return is_string($token) && $token !== '' ? $token : null;
    }

    /** The plan's discussion as it is saved now, in one value: what a word given to replace it was given for. */
    public static function discussionFingerprint(int $planId): string
    {
        return self::fingerprintOf(StudioDiscussionNode::query()->where('studio_plan_id', $planId)->get());
    }

    public function mount(int $planId = 0): void
    {
        $this->planId = $planId;

        if ($planId === 0) {
            return;
        }

        $this->load();

        $this->totalCount = self::defaultComments();

        // The settings the last whole tree was asked with.
        $last = StudioPlanDiscussionGeneration::query()
            ->where('studio_plan_id', $planId)
            ->where('mode', StudioDiscussionGenerationMode::FullDiscussion)
            ->latest('id')
            ->first();

        if ($last !== null) {
            $asked = $last->parameters['comments_asked'] ?? null;
            $this->totalCount = is_int($asked) && $asked > 0 ? $asked : $this->totalCount;
            $this->mood = StudioThreadMood::tryFrom((string) ($last->parameters['mood_asked'] ?? ''))->value ?? '';
        }

        // Unless they were set here since, as the session keeps them.
        $this->restoreSettings();
        $this->boundCounts();

        // A generation on its way, or one finished while nobody was here to take it in.
        $this->resume();
    }

    // ------------------------------------------------------------------
    // Discussion settings
    // ------------------------------------------------------------------

    public function updatedTotalCount(): void
    {
        $this->boundCounts();
        $this->rememberSettings();
    }

    public function updatedMood(): void
    {
        $this->mood = $this->chosenMood()->value ?? '';
        $this->rememberSettings();
    }

    public function updatedTab(): void
    {
        $this->tab = in_array($this->tab, ['voters', 'timing'], true) ? $this->tab : 'tree';
    }

    // ------------------------------------------------------------------
    // Generate tree, and Regenerate
    // ------------------------------------------------------------------

    /**
     * Generate tree, or Regenerate tree: asks first when the discussion has
     * comments, since the new tree replaces them all. Nothing is asked while
     * the post has unsaved changes — the discussion is written from what is
     * saved — or while a generation is on its way.
     */
    public function generateTree(mixed $postChanges = 0): void
    {
        $this->boundCounts();

        if (! $this->readyToGenerate($postChanges)) {
            return;
        }

        $plan = StudioPlan::query()->find($this->planId);

        // A member's post: asked every time, with whether everyone shown was checked to be an adult.
        if ($plan !== null && ($plan->discussionNodes()->exists() || $plan->targetsMemberPost())) {
            $this->adultsChecked = false;
            $this->confirmingGenerate = true;

            return;
        }

        $this->startGeneration();
    }

    /**
     * Generate tree, clicked while the post had changes, once the plan's
     * editor has saved them — or the thread of Generate post, or Write the
     * thread again, asked for from the Post step (`confirmed`): that one
     * asked already before it replaces the discussion, so nothing is asked
     * here, hidden as the step is — but only on the word the page kept on the
     * server for it (confirmFor()), taken once; what the browser says is
     * never enough, and without that word Generate tree's own question is
     * asked. With no comments planned, Generate post writes no thread, and
     * empties nothing.
     */
    #[On(self::GENERATE_EVENT)]
    public function generateSaved(mixed $planId, mixed $confirmed = false): void
    {
        if (! is_numeric($planId) || (int) $planId !== $this->planId) {
            return;
        }

        $key = self::CONFIRMED_SESSION.'.'.$this->planId;
        $kept = session($key);
        $sent = is_string($confirmed) && $confirmed !== '' && is_array($kept) && is_string($kept['token'] ?? null) && hash_equals($kept['token'], $confirmed);

        // Taken by the request it was given to alone: a word the browser makes up leaves it be.
        if ($sent) {
            session()->forget($key);
        }

        // The word given, for the discussion as it is still: a comment saved since asks again. A member's
        // post is asked about every time, here, whatever word the page kept: the adults question is this step's.
        if (! $sent || ! is_string($kept['discussion'] ?? null) || ! hash_equals($kept['discussion'], self::discussionFingerprint($this->planId))
            || StudioPlan::query()->find($this->planId)?->targetsMemberPost() === true) {
            $this->generateTree(0);

            return;
        }

        $this->boundCounts();

        if ($this->totalCount === 0) {
            $this->toast('No comments are planned on the Discussion step, so no thread was written.', 'info');

            return;
        }

        // A generation waited for that has ended since without a proposal — one in the language the post had,
        // ended as the post was written again in its own — is settled first, and so is one whose proposal is in
        // a language the post no longer has, which could never be taken in: neither stands in the way of the
        // thread asked for now, its word already taken. One with a proposal in the post's language is taken in
        // as ever, never replaced on a word given before it was.
        $awaited = $this->awaiting !== null ? StudioPlanDiscussionGeneration::query()->where('studio_plan_id', $this->planId)->whereKey($this->awaiting)->first() : null;

        if ($awaited !== null && $awaited->status === StudioDiscussionGenerationStatus::Failed) {
            $this->check();
        } elseif ($awaited !== null && $awaited->status === StudioDiscussionGenerationStatus::Completed && $awaited->applied_at === null
            && $awaited->writtenInOtherLanguage((string) StudioPlan::query()->whereKey($this->planId)->value('language'))) {
            $this->awaiting = null;
            $this->rewriting = null;
        }

        if ($this->readyToGenerate(0)) {
            $this->startGeneration(whileUntouched: ($kept['whileUntouched'] ?? false) === true);
        }
    }

    /** The answer to the question Generate asked, and only that: never a way around it. */
    public function confirmGenerate(mixed $postChanges = 0): void
    {
        if (! $this->confirmingGenerate) {
            return;
        }

        $this->confirmingGenerate = false;

        if ($this->readyToGenerate($postChanges)) {
            $this->startGeneration();
        }
    }

    public function closeConfirmation(): void
    {
        $this->confirmingGenerate = false;
        $this->deleting = null;
    }

    /**
     * Regenerate: writes one comment's text again, by the same Persona, in
     * its place and at its time — taken in the moment it is ready, with Undo.
     */
    public function regenerate(mixed $id, mixed $postChanges = 0): void
    {
        $node = is_numeric($id) ? $this->savedNode((int) $id) : null;

        if ($node === null || ! $this->readyToGenerate($postChanges)) {
            return;
        }

        $asked = new StudioDiscussionGenerationData(
            mode: $node->isReply() ? StudioDiscussionGenerationMode::RegenerateReply : StudioDiscussionGenerationMode::RegenerateComment,
            expectedLockVersion: $this->lockVersion,
            targetNodeId: (int) $node->id,
        );
        $generation = $this->request($asked);

        if ($generation !== null) {
            $this->follow($generation, $asked);
        }
    }

    /**
     * Keep as is: the discussion stays, written for an earlier title or
     * description, and is no longer said to be — until they change again.
     */
    public function keepDiscussion(): void
    {
        $plan = $this->writablePlan();

        if ($plan === null) {
            return;
        }

        try {
            app(KeepStudioDiscussionAction::class)->handle($this->admin(), $plan, $this->lockVersion);
        } catch (CannotManageStudioPlanException $exception) {
            $this->refuse($exception);
        }
    }

    /**
     * Read again every few seconds while a generation is on its way: once it
     * has settled, what it wrote is taken in — or why it was not, said.
     */
    public function check(): void
    {
        if ($this->awaiting === null) {
            return;
        }

        $generation = StudioPlanDiscussionGeneration::query()->where('studio_plan_id', $this->planId)->whereKey($this->awaiting)->first();
        $now = CarbonImmutable::now();

        if ($generation !== null && $generation->isUnderway($now)) {
            return;
        }

        $this->awaiting = null;
        $this->rewriting = null;

        if ($generation === null) {
            return;
        }

        // What it writes is read from the generation, never from what was clicked.
        $rewriting = $generation->mode->isTargeted() ? $generation->targetNodeId() : null;

        if ($generation->status !== StudioDiscussionGenerationStatus::Completed) {
            // Written in a language the post no longer has: not a failure to report — the post's thread is
            // written in its language now, or is the administrator's to ask for.
            if ($generation->error_code === StudioDiscussionGenerationError::StaleContext && $generation->writtenInOtherLanguage((string) StudioPlan::query()->whereKey($this->planId)->value('language'))) {
                return;
            }

            $this->failed($generation->isStale($now) ? 'The generation did not finish. Try again.' : ($generation->error_code ?? StudioDiscussionGenerationError::UnexpectedFailure)->message(), $generation->mode->isTargeted());

            return;
        }

        if ($generation->applied_at !== null) {
            // Taken in already, from another page of this plan: drawn again
            // here, and the page's other editors told, as Reload does.
            $this->load();

            if (! $this->gone) {
                $this->dispatch(self::RELOAD_EVENT, planId: $this->planId, current: $this->lockVersion, source: 'discussion');
            }

            return;
        }

        $plan = $this->writablePlan();

        if ($plan === null) {
            return;
        }

        $before = $this->savedRows($plan);

        try {
            $saved = app(ApplyStudioDiscussionGenerationAction::class)->handle($this->admin(), $plan, (int) $generation->id, $this->lockVersion);
        } catch (CannotManageStudioPlanException $exception) {
            $this->refuse($exception);

            return;
        } catch (CannotApplyStudioDiscussionGenerationException $exception) {
            $this->failed($exception->error->message(), $generation->mode->isTargeted());

            return;
        } catch (ValidationException $exception) {
            $this->failed('What was written no longer fits the discussion’s rules: '.collect($exception->errors())->flatten()->first(), $generation->mode->isTargeted());

            return;
        }

        $this->settle($saved);

        // A whole tree replaced the discussion: nothing of it to undo here.
        if ($generation->mode->isTargeted()) {
            $after = $this->savedRows($plan);
            $label = self::labels(self::ordered($after))[$rewriting] ?? 'the comment';
            $bodies = array_column($after, 'body', 'id');
            // Undo gives the comments it wrote again their texts back, and changes nothing else.
            $rewritten = array_values(array_filter($before, fn (array $row): bool => array_key_exists($row['id'], $bodies) && $bodies[$row['id']] !== $row['body']));

            if ($rewritten !== []) {
                $this->remember($rewritten);
            }

            $this->toast("New text for {$label} · same author and time", 'success', undoable: true);
        }
    }

    // ------------------------------------------------------------------
    // A comment: new, a reply, or edited
    // ------------------------------------------------------------------

    /** + Comment: a new comment on the post, twenty minutes after the last one. */
    public function openNew(): void
    {
        $plan = $this->writablePlan();

        if ($plan === null) {
            return;
        }

        $roots = array_filter($this->savedRows($plan), fn (array $row): bool => $row['parentId'] === null);
        $last = max([0, ...array_map(fn (array $row): int => (int) $row['offsetSeconds'], $roots)]);

        $this->openDialog(['mode' => 'new', 'id' => null, 'parentId' => null], $this->teamPersonas()[0] ?? null, '', $last + 20 * 60);
    }

    /**
     * Reply, on a comment already under a boost's post: an answer to it, a
     * few minutes after it — never before it, and never before the start —
     * by a Persona that has not commented on the post. Its own writer is
     * offered too, once somebody else answered it (ownBranchWriter()), but
     * never chosen first.
     */
    public function openReplyPosted(mixed $commentId): void
    {
        $plan = $this->writablePlan();
        $thread = $plan !== null ? $this->postedThread($plan) : null;
        $comment = $thread !== null && is_numeric($commentId) ? $thread->comment((int) $commentId) : null;

        if ($plan === null || $thread === null || $comment === null || ! $comment['repliable']) {
            return;
        }

        $since = max(0, (int) self::startOf($plan)->diffInSeconds($comment['created_at'], false));
        $taking = $thread->personasTakingPart($plan->id);
        $persona = collect($this->teamPersonas())->first(fn (int $persona): bool => ! in_array($persona, $taking, true));
        $this->openDialog(['mode' => 'reply-posted', 'id' => null, 'parentId' => null, 'postedId' => (int) $comment['id']], $persona, '', $since + random_int(60, 600));
    }

    /**
     * Re-time: every comment of a boost placed again from its start, around
     * the comments already under the post — which never move — each reply
     * after what it answers (RetimeStudioBoostDiscussionAction), and written
     * at once, its votes moving with it. Never while a generation is on its
     * way; a thread that would not fit is said so, and left as it is.
     */
    public function retime(): void
    {
        $plan = $this->writablePlan();

        if ($plan === null || $this->awaiting !== null) {
            return;
        }

        try {
            $saved = app(RetimeStudioBoostDiscussionAction::class)->handle($this->admin(), $plan, $this->lockVersion);
        } catch (CannotManageStudioPlanException $exception) {
            $this->refuse($exception);

            return;
        } catch (ValidationException $exception) {
            $this->toast((string) collect($exception->errors())->flatten()->first());

            return;
        }

        $this->settle($saved);
        $this->toast('Comments re-timed from the start, around the comments already under the post.', 'success');
    }

    /** Reply: an answer to a comment on the post, ten minutes after it, by somebody else. */
    public function openReply(mixed $id): void
    {
        $parent = is_numeric($id) ? $this->savedNode((int) $id) : null;

        if ($parent === null || $parent->isReply() || $this->writablePlan() === null) {
            return;
        }

        $persona = collect($this->teamPersonas())->first(fn (int $persona): bool => $persona !== $parent->personaUserId) ?? $parent->personaUserId;
        $this->openDialog(['mode' => 'reply', 'id' => null, 'parentId' => (int) $parent->id], $persona, '', $parent->offsetSeconds + 10 * 60);
    }

    public function openEdit(mixed $id): void
    {
        $node = is_numeric($id) ? $this->savedNode((int) $id) : null;

        if ($node === null || $this->writablePlan() === null) {
            return;
        }

        $this->openDialog(['mode' => 'edit', 'id' => (int) $node->id, 'parentId' => $node->parentId, 'postedId' => $node->replyToCommentId], $node->personaUserId, $node->body, $node->offsetSeconds);
    }

    public function closeDialog(): void
    {
        $this->dialog = null;
        $this->dialogPersona = null;
        $this->dialogBody = '';
        $this->dialogSearch = '';
        $this->resetErrorBag();
    }

    /** Who writes it: an active Persona — or, for a comment edited, the one who wrote it, whatever its status now. */
    public function choosePersona(mixed $id): void
    {
        if ($this->dialog === null) {
            return;
        }

        $id = is_numeric($id) ? (int) $id : null;
        $author = $this->dialog['id'] !== null ? $this->savedNode($this->dialog['id'])?->personaUserId : null;

        if ($id === null || ($id !== $author && app(PersonasQuery::class)->active($id) === null)) {
            $this->addError('dialogPersona', 'Choose an active persona.');

            return;
        }

        $this->dialogPersona = $id;
        $this->resetErrorBag('dialogPersona');
    }

    /** Replies to: a comment on the post, or none — a comment with replies stays on the post. */
    public function chooseParent(mixed $id): void
    {
        if ($this->dialog === null) {
            return;
        }

        $parent = is_numeric($id) ? $this->savedNode((int) $id) : null;
        $editing = $this->dialog['id'];

        // A reply to a comment already under the post stays its.
        if (($this->dialog['postedId'] ?? null) !== null) {
            return;
        }

        if ($parent === null) {
            $this->dialog['parentId'] = null;

            return;
        }

        $hasReplies = $editing !== null && collect($this->savedRowsNow())->contains(fn (array $row): bool => $row['parentId'] === $editing);

        if (! $parent->isReply() && (int) $parent->id !== $editing && ! $hasReplies) {
            $this->dialog['parentId'] = (int) $parent->id;
        }
    }

    /** Save: the comment is written to the plan at once, its errors kept in the dialog. */
    public function saveDialog(): void
    {
        if ($this->dialog === null) {
            return;
        }

        $body = trim($this->dialogBody);

        if ($body === '') {
            $this->addError('dialogBody', 'Write the comment first.');

            return;
        }

        $dialog = $this->dialog;
        $persona = $this->dialogPersona;
        $seconds = max(0, $this->dialogSeconds);

        $saved = $this->write(function (array $rows) use ($dialog, $persona, $body, $seconds): array {
            if ($dialog['mode'] === 'edit') {
                return array_map(fn (array $row): array => $row['id'] === $dialog['id']
                    ? [...$row, 'parentId' => $dialog['parentId'], 'personaUserId' => $persona, 'body' => $body, 'offsetSeconds' => $seconds]
                    : $row, $rows);
            }

            return [...$rows, self::row(null, $dialog['parentId'], $persona, $body, $seconds, key: 'new', replyToCommentId: $dialog['postedId'] ?? null)];
        }, focus: $dialog['mode'] === 'edit' ? 'n'.$dialog['id'] : 'new');

        if ($saved !== null) {
            $this->closeDialog();
        }
    }

    // ------------------------------------------------------------------
    // Delete, timing, undo
    // ------------------------------------------------------------------

    public function askDelete(mixed $id): void
    {
        $node = is_numeric($id) ? $this->savedNode((int) $id) : null;
        $this->deleting = $node !== null && $this->writable() ? (int) $node->id : null;
    }

    /** Delete comment, or Delete branch: a comment's replies go with it. */
    public function confirmDelete(): void
    {
        $id = $this->deleting;
        $this->deleting = null;
        $plan = $this->writablePlan();

        if ($id === null || $plan === null || $this->savedNode($id) === null) {
            return;
        }

        $rows = $this->savedRows($plan);
        $label = self::labels(self::ordered($rows))[$id] ?? 'the comment';
        $taken = array_values(array_filter($rows, fn (array $row): bool => $row['id'] === $id || $row['parentId'] === $id));

        $saved = $this->write(fn (array $rows): array => array_values(array_filter($rows, fn (array $row): bool => $row['id'] !== $id && $row['parentId'] !== $id)));

        if ($saved !== null) {
            // Undo brings back what was deleted, and changes nothing else.
            $this->remember($taken);
            $this->toast((count($taken) > 1 ? 'Branch ' : 'Comment ').$label.' deleted', 'success', undoable: true);
        }
    }

    /**
     * Timing: a comment given another moment after the post, written at once,
     * its votes moving with it — never while a generation is on its way.
     */
    #[On(self::OFFSET_EVENT)]
    public function setOffset(mixed $id, mixed $seconds): void
    {
        if ($this->awaiting !== null || ! is_numeric($id) || ! is_numeric($seconds) || $this->savedNode((int) $id) === null) {
            return;
        }

        [$id, $seconds] = [(int) $id, max(0, (int) round((float) $seconds))];

        $this->write(fn (array $rows): array => array_map(
            fn (array $row): array => $row['id'] === $id ? [...$row, 'offsetSeconds' => $seconds] : $row,
            $rows,
        ));
    }

    /**
     * Undo, from the toast of a deletion or a comment written again: the
     * comments deleted come back, the comment written again gets its text
     * back — nothing else of the discussion changes. Only the last change's
     * toast can: a write or a read since leaves nothing to undo.
     */
    #[On('undo-studio-discussion')]
    public function undoChange(mixed $token = null): void
    {
        $undo = $this->undo;

        if ($undo === null || ! is_string($token) || ! hash_equals($undo['token'], $token)) {
            return;
        }

        $this->undo = null;
        $this->write(fn (array $rows): array => self::restored($undo['rows'], $rows));
    }

    /**
     * Reload discussion: draws the discussion as it is saved now, with the
     * plan's version, and says so to the editor around it, which takes that
     * version too when the post is still as it holds it.
     */
    #[On('reload-studio-discussion')]
    public function reload(): void
    {
        $this->load();
        $this->resume();

        if (! $this->gone) {
            $this->dispatch(self::RELOAD_EVENT, planId: $this->planId, current: $this->lockVersion, source: 'discussion');
        }
    }

    /**
     * The editor around this one drew the plan again — Reload, or Discard —
     * at the version it says: the discussion is drawn again too, unless it
     * holds that version already. Nothing here is unsaved, so nothing is lost.
     */
    #[On(self::RELOAD_EVENT)]
    public function followReload(mixed $planId, mixed $current, mixed $source = null): void
    {
        if ($source === 'discussion' || ! is_numeric($planId) || (int) $planId !== $this->planId || $this->planId === 0) {
            return;
        }

        if (is_numeric($current) && (int) $current === $this->lockVersion && ! $this->conflict && ! $this->gone) {
            return;
        }

        $this->load();
        $this->resume();
    }

    /**
     * The other editor of this plan on the page — the post's, the photo's —
     * moved its version with a write of its own: taken, when it was written
     * from the version this page holds, the plan is at the version it says
     * now, and its discussion is still the one this page last read or wrote.
     * Any other move is somebody else's — or not one at all. Only the post's
     * own save is drawn again here — its title and photo are what Generate
     * waits for; the votes' saves change nothing this editor draws, the tree
     * reading each comment's votes from the `rgCommentVotes` store.
     */
    #[On(self::VERSION_EVENT)]
    #[Renderless]
    public function followVersion(mixed $planId, mixed $previous, mixed $current, mixed $source = null, mixed $writes = 1, mixed $language = false): void
    {
        if ($source === 'discussion' || ! is_numeric($planId) || (int) $planId !== $this->planId || ! is_numeric($previous) || ! is_numeric($current)) {
            return;
        }

        [$previous, $current] = [(int) $previous, (int) $current];

        if ($current === $this->lockVersion) {
            return;
        }

        if ($previous === $this->lockVersion && self::isOneMove($previous, $current, $writes) && $this->holdsSavedAt($current, $language === true)) {
            $this->lockVersion = $current;

            if (! in_array($source, [StudioPlanPostVotesEditor::SOURCE, StudioPlanDiscussionVotesEditor::SOURCE], true)) {
                $this->forceRender();
            }

            return;
        }

        $this->conflict = true;
        $this->forceRender();
    }

    /** The administrator's time zone became known: the moments shown are drawn again in it. */
    #[On(AdminTimeZone::EVENT)]
    public function zoned(): void {}

    /** The step on screen again: drawn again if it was waiting for the photo's analysis, which may be complete now. */
    #[On(self::SHOWN_EVENT)]
    #[Renderless]
    public function shown(mixed $planId = null): void
    {
        if ($this->waitsForAnalysis && is_numeric($planId) && (int) $planId === $this->planId) {
            $this->forceRender();
        }
    }

    /**
     * A field set on a request that also carries another editor's write is
     * drawn too: the listeners above are renderless (#[Renderless]), which
     * Livewire honours only when a request carries nothing else.
     */
    public function updated(): void
    {
        $this->forceRender();
    }

    public function render(): View
    {
        $plan = $this->planId !== 0 ? StudioPlan::query()->with('imageAnalysis')->find($this->planId) : null;
        $rows = $plan !== null ? $this->savedRows($plan) : [];
        $ordered = self::ordered($rows);
        $labels = self::labels($ordered);
        $votes = $plan !== null ? self::savedVotes($plan) : [];
        $picked = $plan !== null ? $this->pickedForTree($plan) : [];
        $personaIds = array_values(array_unique(array_filter([
            ...array_column($rows, 'personaUserId'),
            ...$picked,
            $this->dialogPersona,
        ])));
        $people = User::query()->whereKey($personaIds)->with('avatarAsset.variants')->get()->keyBy('id');
        $media = $plan?->analysedImageAssetId();
        $context = $plan !== null ? StudioPostTextContext::of($media, $plan->imageAnalysis) : null;
        $this->waitsForAnalysis = $plan !== null && ($context === null || ! $context->complete);
        $tree = $plan !== null && $rows !== [] ? StudioPlanDiscussionGeneration::lastTreeTakenIn($plan->id) : null;
        $flagged = $plan !== null && $rows !== [] ? array_flip(app(StudioFlaggedCommentsQuery::class)->for($plan)) : [];
        $thread = $plan !== null ? $this->postedThread($plan) : null;
        // The comments the plan wrote once it ran, drawn as its own; the others named E1, E2, … with no gap left by them.
        $written = $plan !== null && $thread !== null ? StudioBoostThread::writtenBy($plan) : [];
        $postedNames = $thread?->postedLabels($written) ?? [];
        $displayed = array_map(fn (array $entry): array => [...$this->displayRow($entry, $labels, $rows, $people, $votes, $thread, $postedNames), 'flagged' => isset($flagged[$entry['row']['id']])], $ordered);

        return view('livewire.admin.studio-plan-discussion-editor', [
            'editable' => $this->writable(),
            'busy' => $this->awaiting !== null && $this->rewriting === null,
            'underway' => $this->awaiting !== null,
            'pollSeconds' => self::POLL_SECONDS,
            'configured' => app(StudioThreadWriter::class)->isConfigured(),
            'hasTitle' => $plan !== null && ($plan->isBoost() || trim((string) $plan->title) !== ''),
            'zone' => AdminTimeZone::current(),
            // Comments for a published post: the comments already under it, among the plan's own.
            'boost' => $plan !== null && $plan->isBoost() ? [
                'member' => $plan->targetsMemberPost(),
                'available' => $thread !== null,
                'start' => $plan->publication_mode === StudioPlanPublicationMode::AtDate && $plan->publish_at !== null
                    ? 'the start, '.$plan->publish_at->setTimezone(AdminTimeZone::current())->format('d M Y, H:i').' '.AdminTimeZone::current()
                    : 'the start, when the plan is approved',
                'posted' => count($postedNames),
                // Every comment the post shows but those the plan wrote, counted as `posted` is: more than the tree draws
                // only past StudioBoostThread::MOST_SHOWN.
                'shows' => $thread !== null ? Comment::query()->where('post_id', $thread->postId)->where('status', CommentStatus::Visible)->whereKeyNot(array_keys($written))->count() : 0,
            ] : null,
            'analysed' => $context !== null && $context->complete,
            // The photo's analysis on its way: read again until it is there.
            // On its way, not merely marked so: one whose worker died is not
            // waited for, and is said to have stopped.
            'analysing' => $plan?->imageAnalysis !== null && $plan->imageAnalysis->isFor($media) && $plan->imageAnalysis->isUnderway(CarbonImmutable::now()),
            'analysisStalled' => $plan?->imageAnalysis !== null && $plan->imageAnalysis->isFor($media) && $plan->imageAnalysis->status->isInProgress() && $plan->imageAnalysis->isStale(CarbonImmutable::now()),
            'mostNodes' => $this->mostNodes(),
            'moods' => ['' => 'Random', ...array_combine(
                array_map(fn (StudioThreadMood $mood): string => $mood->value, StudioThreadMood::cases()),
                array_map(fn (StudioThreadMood $mood): string => $mood->label(), StudioThreadMood::cases()),
            )],
            'chosenMood' => $this->chosenMood(),
            'available' => app(PersonasQuery::class)->activeCount(),
            'pickedNames' => array_values(array_filter(array_map(fn (int $id): ?string => StudioPlanFormat::author($people->get($id))['name'] ?? null, $picked))),
            'staleTexts' => $tree?->writtenForOtherTexts(StudioDiscussionContext::textFingerprint($plan?->title, $plan?->description)) ?? false,
            // The language the tree was written in, while the post is now in another.
            'staleLanguage' => $plan !== null && $tree?->writtenInOtherLanguage($plan->language) === true
                ? StudioLanguage::name((string) $tree->parameters['language'])
                : null,
            'language' => $plan !== null ? StudioLanguage::name($plan->language) : null,
            // A tree in another language nobody changed since it was taken in: replaced unasked by the thread
            // the Post step writes again in the post's language — said so only while that post is on its way, both
            // requests configured; otherwise it is the administrator's to write again.
            'untouched' => $plan !== null && $tree?->writtenInOtherLanguage($plan->language) === true && app(StudioPlanThreadQuery::class)->untouched($plan),
            'replacing' => $plan?->imageAnalysis !== null && $plan->imageAnalysis->isFor($media) && $plan->imageAnalysis->isUnderway(CarbonImmutable::now())
                && app(StudioPostWriter::class)->isConfigured() && app(StudioThreadWriter::class)->isConfigured(),
            'flaggedCount' => count($flagged),
            'rows' => $plan !== null && $thread !== null ? $this->amongPosted($plan, $thread, $displayed, $votes, $written, $postedNames) : $displayed,
            'rootTotal' => count(array_filter($rows, fn (array $row): bool => $row['parentId'] === null && $row['replyToCommentId'] === null)),
            'dialogData' => $this->dialog !== null ? $this->dialogData($this->dialog, $rows, $labels, $people, $plan, $thread, $postedNames) : null,
            'deletingRow' => $this->deleting !== null ? $this->deletingData($rows, $ordered, $labels, $people) : null,
        ]);
    }

    // ------------------------------------------------------------------

    /** Reads the plan as it is now: its version, and whether it can be written. */
    private function load(): void
    {
        $plan = StudioPlan::query()->find($this->planId);
        $this->resetErrorBag();
        $this->conflict = false;
        $this->dialog = null;
        $this->deleting = null;
        $this->confirmingGenerate = false;
        $this->undo = null;

        if ($plan === null) {
            $this->gone = true;

            return;
        }

        $this->lockVersion = $plan->lock_version;
        $this->treeFingerprint = self::fingerprintOf($plan->discussionNodes()->get());
        $this->closed = ! $plan->isDraft();
    }

    /**
     * Takes the version a write left, with the discussion as it wrote it, and
     * says it to the editor around this one. What Undo would put back belongs
     * to an earlier change, so it goes: putting it back now could undo this
     * write too.
     */
    private function settle(SavedStudioDiscussion $saved): void
    {
        $previous = $this->lockVersion;
        $this->lockVersion = $saved->lockVersion;
        $this->treeFingerprint = self::fingerprintOf($saved->nodes);
        $this->failure = null;
        $this->undo = null;

        $this->dispatch(self::VERSION_EVENT, planId: $this->planId, previous: $previous, current: $this->lockVersion, source: 'discussion');
    }

    /**
     * Writes the discussion as the change leaves it — every comment in its
     * place among its siblings by time — through the one action that writes
     * discussions. What it refuses is said in the dialog when it is about the
     * dialog's comment (`focus`), and in a toast otherwise.
     *
     * @param  Closure(list<array<string, mixed>>): list<array<string, mixed>>  $change
     */
    private function write(Closure $change, ?string $focus = null): ?SavedStudioDiscussion
    {
        $plan = $this->writablePlan();

        if ($plan === null) {
            return null;
        }

        [$data, $order] = self::data($change($this->savedRows($plan)));

        try {
            $saved = app(SaveStudioDiscussionTreeAction::class)->handle($this->admin(), $plan, $data, $this->lockVersion);
        } catch (CannotManageStudioPlanException $exception) {
            $this->refuse($exception);

            return null;
        } catch (ValidationException $exception) {
            $this->showErrors($exception, $order, $focus);

            return null;
        }

        $this->settle($saved);

        return $saved;
    }

    /**
     * Puts each message by the field of the dialog it is about, when it is
     * about the dialog's comment, and says the first other one in the dialog
     * or a toast.
     *
     * @param  list<string>  $order
     */
    private function showErrors(ValidationException $exception, array $order, ?string $focus): void
    {
        $fields = ['body' => 'dialogBody', 'personaUserId' => 'dialogPersona', 'offsetSeconds' => 'dialogSeconds', 'parentId' => 'dialogParent', 'parentKey' => 'dialogParent'];
        $other = null;

        foreach ($exception->errors() as $field => $messages) {
            $message = (string) ($messages[0] ?? '');

            if ($focus !== null && preg_match('/^nodes\.(\d+)\.(\w+)$/', $field, $match) === 1 && ($order[(int) $match[1]] ?? null) === $focus && isset($fields[$match[2]])) {
                $this->addError($fields[$match[2]], $message);

                continue;
            }

            $other ??= $message;
        }

        if ($other === null) {
            return;
        }

        if ($focus !== null && $this->dialog !== null) {
            $this->addError('dialog', $other);

            return;
        }

        $this->toast($other);
    }

    /** Asks for a generation; says what stands in its way when something does. */
    private function request(StudioDiscussionGenerationData $data): ?StudioPlanDiscussionGeneration
    {
        $plan = $this->writablePlan();

        if ($plan === null) {
            return null;
        }

        try {
            $generation = app(RequestStudioDiscussionGenerationAction::class)->handle($this->admin(), $plan, $data);
        } catch (CannotManageStudioPlanException $exception) {
            $this->refuse($exception);

            return null;
        } catch (CannotRequestStudioDiscussionGenerationException $exception) {
            $this->toast($exception->error->message());

            return null;
        } catch (ValidationException $exception) {
            $this->toast((string) collect($exception->errors())->flatten()->first());

            return null;
        }

        $this->failure = null;
        $this->dispatch(self::ASKED_EVENT, planId: $this->planId);

        return $generation;
    }

    /** A whole tree as the settings ask: none planned empties the discussion, with no request at all. */
    private function startGeneration(bool $whileUntouched = false): void
    {
        if ($this->totalCount === 0) {
            $this->write(fn (array $rows): array => []);

            return;
        }

        $plan = StudioPlan::query()->find($this->planId);
        $asked = new StudioDiscussionGenerationData(
            mode: StudioDiscussionGenerationMode::FullDiscussion,
            expectedLockVersion: $this->lockVersion,
            commentCount: $this->totalCount,
            mood: $this->chosenMood(),
            // A member's post: the administrator's word, for this tree alone.
            adultsConfirmed: $plan?->targetsMemberPost() === true ? $this->adultsChecked : null,
            // Replacing a discussion nobody changed since it was taken in: taken in only while that stays true.
            whileUntouched: $whileUntouched,
        );
        $this->adultsChecked = false;
        $generation = $this->request($asked);

        if ($generation !== null) {
            $this->follow($generation, $asked);
        }
    }

    /**
     * Waits for this generation, whatever was asked for: what it writes is
     * read from the generation alone — a whole tree, or the comment it names
     * written again — so the page shows that, and takes it in as that. One
     * that is not the operation asked for — another tab's or another
     * administrator's, asked for earlier — is said to be so, never taken for
     * the one asked. One that has finished already is taken in at once.
     */
    private function follow(StudioPlanDiscussionGeneration $generation, ?StudioDiscussionGenerationData $asked = null): void
    {
        $this->awaiting = (int) $generation->id;
        $this->rewriting = $generation->mode->isTargeted() ? $generation->targetNodeId() : null;
        $underway = $generation->isUnderway(CarbonImmutable::now());

        if ($asked !== null && ! self::isAsked($generation, $asked)) {
            $what = $this->rewriting !== null
                ? 'the new text for '.(self::labels(self::ordered($this->savedRowsNow()))[$this->rewriting] ?? 'a comment')
                : 'a new discussion tree';

            $this->toast($underway
                ? "A generation asked for earlier is still on its way, so nothing new was asked for: {$what} is taken in once it’s ready."
                : "A generation asked for earlier has finished, so nothing new was asked for: {$what} is taken in now.", 'info');
        }

        if (! $underway) {
            $this->check();
        }
    }

    /**
     * Picks up the plan's last generation while this page waits for none: one
     * on its way is waited for; one finished with a proposal the plan could
     * still take in — asked for on a page closed since — is taken in now, the
     * one way a proposal is. One the plan can no longer take in stays as
     * history, as does every earlier one; nothing new is asked for.
     */
    private function resume(): void
    {
        if ($this->awaiting !== null || ! $this->writable()) {
            return;
        }

        $plan = StudioPlan::query()->find($this->planId);
        $last = $plan !== null ? StudioPlanDiscussionGeneration::query()->where('studio_plan_id', $plan->id)->latest('id')->first() : null;

        if ($plan !== null && $last !== null
            && ($last->isUnderway(CarbonImmutable::now()) || app(ApplyStudioDiscussionGenerationAction::class)->fits($plan, $last))) {
            $this->follow($last);
        }
    }

    /** Whether a generation is the operation asked for: the same mode and comment, or a whole tree of as many comments in the same mood. */
    private static function isAsked(StudioPlanDiscussionGeneration $generation, StudioDiscussionGenerationData $asked): bool
    {
        if ($generation->mode !== $asked->mode) {
            return false;
        }

        if ($asked->mode->isTargeted()) {
            return $generation->targetNodeId() === $asked->targetNodeId;
        }

        return (int) ($generation->parameters['comments_asked'] ?? -1) === $asked->commentCount
            && ($generation->parameters['mood_asked'] ?? null) === $asked->mood?->value;
    }

    /** Whether a generation may be asked for now: a draft this page may write, the post saved, and none on its way. */
    private function readyToGenerate(mixed $postChanges): bool
    {
        if ($this->writablePlan() === null) {
            return false;
        }

        if (is_numeric($postChanges) && (int) $postChanges > 0) {
            $this->toast('Save the post first: the discussion is written from the saved title and description.');

            return false;
        }

        if ($this->awaiting !== null) {
            $this->toast('A generation is already on its way. Wait for it before asking for another.');

            return false;
        }

        return true;
    }

    /** A generation that settled without anything taken in: said over the tree, or of a comment in a toast. */
    private function failed(string $message, bool $rewriting): void
    {
        if ($rewriting) {
            $this->toast("The comment wasn’t written again: {$message}");

            return;
        }

        $this->failure = $message;
    }

    /** Says why nothing was written. */
    private function refuse(CannotManageStudioPlanException $exception): void
    {
        match (true) {
            $exception->isStale() => $this->conflict = true,
            $exception->isGone() => $this->gone = true,
            $exception->isNotDraft() => $this->closed = true,
            default => null,
        };

        $this->dialog = null;
        $this->toast(match (true) {
            $exception->isStale() => 'Someone changed this draft after you opened it, so nothing was saved. Reload to see their version.',
            $exception->isGone() => 'This draft was deleted, so nothing was saved.',
            $exception->isNotDraft() => 'This plan is no longer a draft, so nothing was saved.',
            default => 'You can’t manage publication plans any more, so nothing was saved.',
        });
    }

    /** @param list<array<string, mixed>> $rows the comments a change just written took or wrote again, as they were */
    private function remember(array $rows): void
    {
        $this->undo = ['token' => Str::random(16), 'rows' => $rows];
    }

    /** @param array{mode: string, id: int|null, parentId: int|null} $dialog */
    private function openDialog(array $dialog, ?int $persona, string $body, int $seconds): void
    {
        $this->resetErrorBag();
        $this->dialog = $dialog;
        $this->dialogPersona = $persona;
        $this->dialogBody = $body;
        $this->dialogSeconds = min(StudioDiscussionValidationRules::LATEST_OFFSET_SECONDS, max(0, $seconds));
        $this->dialogUnit = self::unitFor($this->dialogSeconds);
        $this->dialogSearch = '';
    }

    /**
     * The Personas a new comment is offered to first: the active ones of the
     * current tree, or any active one — one whose own language the post's is
     * first, then one that writes it besides (PersonasQuery::activeChoices()).
     *
     * @return list<int>
     */
    private function teamPersonas(): array
    {
        $plan = StudioPlan::query()->find($this->planId);
        $team = $plan !== null ? $this->pickedForTree($plan) : [];
        $team = array_values(array_filter($team, fn (int $id): bool => app(PersonasQuery::class)->active($id) !== null));

        return $team !== [] ? $team : array_values(app(PersonasQuery::class)->activeChoices('', 2, $plan?->language)->map(fn (User $persona): int => (int) $persona->id)->all());
    }

    /**
     * The Personas the current tree was written by — the last whole tree
     * taken in, while the discussion has comments — or the one on its way.
     *
     * @return list<int>
     */
    private function pickedForTree(StudioPlan $plan): array
    {
        $generation = StudioPlanDiscussionGeneration::query()
            ->where('studio_plan_id', $plan->id)
            ->where('mode', StudioDiscussionGenerationMode::FullDiscussion)
            ->where(fn ($query) => $query->whereNotNull('applied_at')->when($this->awaiting !== null, fn ($query) => $query->orWhere('id', $this->awaiting)))
            ->latest('id')
            ->first();

        if ($generation === null || ((int) $generation->id !== $this->awaiting && ! $plan->discussionNodes()->exists())) {
            return [];
        }

        return array_map('intval', $generation->persona_user_ids);
    }

    /**
     * The discussion as saved, a row a comment.
     *
     * @return list<array<string, mixed>>
     */
    private function savedRows(StudioPlan $plan): array
    {
        return array_map(
            fn (StudioDiscussionNodeData $node): array => self::row((int) $node->id, $node->parentId, $node->personaUserId, $node->body, $node->offsetSeconds, sortOrder: $node->sortOrder, replyToCommentId: $node->replyToCommentId),
            StudioDiscussionData::of($plan)->nodes,
        );
    }

    /** @return list<array<string, mixed>> */
    private function savedRowsNow(): array
    {
        $plan = StudioPlan::query()->find($this->planId);

        return $plan !== null ? $this->savedRows($plan) : [];
    }

    private function savedNode(int $id): ?StudioDiscussionNodeData
    {
        $plan = StudioPlan::query()->find($this->planId);

        return $plan !== null
            ? collect(StudioDiscussionData::of($plan)->nodes)->first(fn (StudioDiscussionNodeData $node): bool => (int) $node->id === $id)
            : null;
    }

    /**
     * Whether the plan is at this version now with the discussion this page
     * last read or wrote — or, for a language save (`$ahead`), past it: the
     * page may save its language again before this move is heard of, a later
     * write said on its own or found as a conflict when this page writes.
     * What a move said by the editor around it is taken on, never on the
     * browser's word alone.
     */
    private function holdsSavedAt(int $version, bool $ahead = false): bool
    {
        $plan = StudioPlan::query()->find($this->planId);

        return $plan !== null
            && ($plan->lock_version === $version || ($ahead && $plan->lock_version > $version))
            && hash_equals($this->treeFingerprint, self::fingerprintOf($plan->discussionNodes()->get()));
    }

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

    /**
     * What a row of the tree shows: with its moment, the votes the plan has
     * saved on it, up and down (the Comment votes editor's).
     *
     * @param  array{row: array<string, mixed>, depth: int}  $entry
     * @param  array<int, string>  $labels
     * @param  list<array<string, mixed>>  $rows
     * @param  Collection<int, User>  $people
     * @param  array<int|string, array{up: int, down: int}>  $votes
     * @param  array<int, string>  $postedNames  the comments already under the post, as the tree names them (StudioBoostThread::postedLabels())
     * @return array<string, mixed>
     */
    private function displayRow(array $entry, array $labels, array $rows, Collection $people, array $votes, ?StudioBoostThread $thread = null, array $postedNames = []): array
    {
        $row = $entry['row'];
        $parent = $row['parentId'] !== null ? collect($rows)->firstWhere('id', $row['parentId']) : null;
        $posted = $row['replyToCommentId'] !== null ? $thread?->comment((int) $row['replyToCommentId']) : null;

        return [
            'id' => $row['id'],
            'label' => $labels[$row['id']] ?? '',
            'reply' => $parent !== null || $row['replyToCommentId'] !== null,
            'replyTo' => match (true) {
                $parent !== null => ($labels[$parent['id']] ?? '').' · '.self::nameOf($people, $parent['personaUserId']),
                $posted !== null => ($postedNames[$posted['id']] ?? '').' · a comment already under the post',
                $row['replyToCommentId'] !== null => 'a comment the post no longer shows',
                default => null,
            },
            // The comment already under the post it answers, by id.
            'postedParent' => $row['replyToCommentId'],
            'seconds' => (int) $row['offsetSeconds'],
            'persona' => StudioPlanFormat::author($people->get($row['personaUserId'])),
            'body' => $row['body'],
            'offset' => '+'.self::relative((int) $row['offsetSeconds']),
            'up' => $votes[$row['id']]['up'] ?? 0,
            'down' => $votes[$row['id']]['down'] ?? 0,
            'rewriting' => $this->rewriting === $row['id'],
        ];
    }

    /**
     * The votes the plan has saved on its comments, up and down, by comment —
     * as they are cast once it runs: a comment of its discussion by its id,
     * one already under a boost's post as `p{comment}`. Read again on every
     * drawing, so a save of the Comment votes editor shows here with the
     * version it moves.
     *
     * @return array<int|string, array{up: int, down: int}>
     */
    private static function savedVotes(StudioPlan $plan): array
    {
        return StudioPlanVote::query()
            ->where('studio_plan_id', $plan->getKey())
            ->where('type', StudioActionType::VoteComment)
            ->get(['discussion_node_id', 'comment_id', 'vote_type'])
            ->groupBy(fn (StudioPlanVote $vote): int|string => $vote->comment_id !== null ? 'p'.$vote->comment_id : (int) $vote->discussion_node_id)
            ->map(fn (EloquentCollection $votes): array => [
                'up' => $votes->where('vote_type', VoteType::Up)->count(),
                'down' => $votes->where('vote_type', VoteType::Down)->count(),
            ])
            ->all();
    }

    /**
     * @param  array{mode: string, id: int|null, parentId: int|null, postedId?: int|null}  $dialog
     * @param  list<array<string, mixed>>  $rows
     * @param  array<int, string>  $labels
     * @param  Collection<int, User>  $people
     * @param  array<int, string>  $postedNames  the comments already under the post, as the tree names them (StudioBoostThread::postedLabels())
     * @return array<string, mixed>
     */
    private function dialogData(array $dialog, array $rows, array $labels, Collection $people, ?StudioPlan $plan = null, ?StudioBoostThread $thread = null, array $postedNames = []): array
    {
        $byId = collect($rows)->keyBy('id');
        $parent = $dialog['parentId'] !== null ? $byId->get($dialog['parentId']) : null;
        $posted = ($dialog['postedId'] ?? null) !== null ? $thread?->comment((int) $dialog['postedId']) : null;
        $start = $plan !== null && $plan->isBoost() ? self::startOf($plan) : null;
        $hasReplies = $dialog['id'] !== null && collect($rows)->contains(fn (array $row): bool => $row['parentId'] === $dialog['id']);
        // Active Personas for a new choice, in the post language's tiers; the one chosen is shown whatever its status now.
        $offered = app(PersonasQuery::class)->activeChoices(mb_substr(trim($this->dialogSearch), 0, 100), self::DIALOG_PERSONAS, $plan?->language);
        $chosen = $this->dialogPersona !== null ? $people->get($this->dialogPersona) : null;
        // A reply to a comment on the post may be its own writer's, answering in its branch once somebody else did.
        $writer = $posted !== null && $plan !== null && $dialog['mode'] === 'reply-posted'
            ? $this->ownBranchWriter($rows, $plan, $thread, (int) $posted['id'])
            : null;

        if ($writer !== null && trim($this->dialogSearch) === '' && ! $offered->contains('id', $writer->id)) {
            $offered->prepend($writer);
        }

        if ($chosen !== null && ! $offered->contains('id', $chosen->id)) {
            $offered->prepend($chosen);
        }

        // Comments on the post alone: a reply to one already there is a reply, never a parent.
        $roots = array_values(array_filter(self::ordered($rows), fn (array $entry): bool => $entry['row']['parentId'] === null
            && ($entry['row']['replyToCommentId'] ?? null) === null && $entry['row']['id'] !== $dialog['id']));

        if ($posted !== null && $start !== null) {
            $name = $postedNames[$posted['id']] ?? '';

            return [
                'title' => $dialog['mode'] === 'edit' ? 'Edit '.($labels[$dialog['id']] ?? 'comment') : 'Reply to '.$name,
                'personas' => $offered->map(fn (User $persona): array => [
                    ...(StudioPlanFormat::author($persona) ?? []),
                    'on' => (int) $persona->id === $this->dialogPersona,
                    'ownBranch' => $writer !== null && (int) $persona->id === (int) $writer->id,
                ])->values()->all(),
                'parentLabel' => $name.' · already under the post · '.$posted['body'],
                // The comment it answers, in seconds after the start: a reply comes no earlier.
                'parentOffset' => max(0, (int) $start->diffInSeconds($posted['created_at'], false)),
                'parentRef' => $name,
                'parents' => [],
                'hasReplies' => false,
                'fixedParent' => true,
                'after' => 'the start',
            ];
        }

        return [
            'title' => match ($dialog['mode']) {
                'edit' => 'Edit '.($labels[$dialog['id']] ?? 'comment'),
                'reply' => 'Reply to '.($labels[$dialog['parentId']] ?? 'comment'),
                default => 'New top-level comment',
            },
            'fixedParent' => false,
            'after' => $start !== null ? 'the start' : 'the post',
            'personas' => $offered->map(fn (User $persona): array => [...(StudioPlanFormat::author($persona) ?? []), 'on' => (int) $persona->id === $this->dialogPersona])->values()->all(),
            'parentLabel' => $parent !== null
                ? ($labels[$parent['id']] ?? '').' · '.self::nameOf($people, $parent['personaUserId']).' · '.$parent['body']
                : 'No parent · top-level comment',
            'parentOffset' => $parent !== null ? (int) $parent['offsetSeconds'] : null,
            'parentRef' => $parent !== null ? ($labels[$parent['id']] ?? '') : null,
            'parents' => $hasReplies ? [] : array_map(fn (array $entry): array => [
                'id' => $entry['row']['id'],
                'label' => ($labels[$entry['row']['id']] ?? '').' · '.self::nameOf($people, $entry['row']['personaUserId']),
                'sub' => $entry['row']['body'],
                'on' => $entry['row']['id'] === $dialog['parentId'],
            ], $roots),
            'hasReplies' => $hasReplies,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array{row: array<string, mixed>, depth: int}>  $ordered
     * @param  array<int, string>  $labels
     * @param  Collection<int, User>  $people
     * @return array<string, mixed>|null
     */
    private function deletingData(array $rows, array $ordered, array $labels, Collection $people): ?array
    {
        $row = collect($rows)->firstWhere('id', $this->deleting);

        if ($row === null) {
            return null;
        }

        $branch = array_values(array_filter($ordered, fn (array $entry): bool => $entry['row']['id'] === $row['id'] || $entry['row']['parentId'] === $row['id']));

        return [
            'label' => $labels[$row['id']] ?? '',
            'replies' => count($branch) - 1,
            'body' => $row['body'],
            'meta' => self::nameOf($people, $row['personaUserId']).' · +'.self::relative((int) $row['offsetSeconds']),
            'labels' => implode(', ', array_map(fn (array $entry): string => $labels[$entry['row']['id']] ?? '', $branch)),
        ];
    }

    /**
     * The writer of a comment on a boost's post, offered for a reply to it
     * when that reply may be its own (StudioBoostThread::ownBranchWriterOf()):
     * somebody else answered it already, under the post or in this plan, and
     * it is still an active Persona.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function ownBranchWriter(array $rows, StudioPlan $plan, StudioBoostThread $thread, int $commentId): ?User
    {
        $repliedBy = array_values(array_map(
            fn (array $row): ?int => $row['personaUserId'] !== null ? (int) $row['personaUserId'] : null,
            array_filter($rows, fn (array $row): bool => ($row['replyToCommentId'] ?? null) === $commentId),
        ));
        $writer = $thread->ownBranchWriterOf($commentId, (int) $plan->id, $repliedBy);

        return $writer !== null ? app(PersonasQuery::class)->active($writer) : null;
    }

    /**
     * The comments already under a boost's post, as they are now — every
     * one the post shows, not only the latest a request carries
     * (StudioBoostThread::shownFor()); none for a publication, or a boost
     * whose post no longer takes comments.
     */
    private function postedThread(StudioPlan $plan): ?StudioBoostThread
    {
        if (! $plan->isBoost() || $plan->target_post_id === null) {
            return null;
        }

        $post = Post::query()->find($plan->target_post_id);

        return $post !== null && $post->canReceiveComments() ? StudioBoostThread::shownFor($post, $plan) : null;
    }

    /**
     * A boost's start as it stands: its date, or — published on approval —
     * now, the earliest it can be.
     */
    private static function startOf(StudioPlan $plan): CarbonImmutable
    {
        return $plan->publication_mode === StudioPlanPublicationMode::AtDate && $plan->publish_at !== null
            ? $plan->publish_at->utc()
            : CarbonImmutable::now('UTC');
    }

    /**
     * A boost's tree: the comments already under its post — E1, E2, … fixed
     * at their own moments, each saying whether a member or a Persona wrote
     * it, and whether that is the post's author, with its up and down votes
     * as the site counts them now and the votes the plan prepares on it — and
     * the plan's own among them, each comment on the post by when it comes,
     * each followed by the replies under it by theirs: the comments already
     * there answering it, and the plan's.
     *
     * Once the plan ran, the comments it wrote are under the post too: each
     * is drawn once, as the plan's own (StudioBoostThread::writtenBy()), with
     * the votes the site counts on it now, and a comment already there
     * answering it is drawn under it.
     *
     * @param  list<array<string, mixed>>  $displayed  the plan's own comments, as displayRow() draws them
     * @param  array<int|string, array{up: int, down: int}>  $votes  the votes the plan prepares, by comment (savedVotes())
     * @param  array<int, int>  $written  the comments the plan wrote, by the comment of its discussion each was written from (StudioBoostThread::writtenBy())
     * @param  array<int, string>  $names  the others, as the tree names them (StudioBoostThread::postedLabels())
     * @return list<array<string, mixed>>
     */
    private function amongPosted(StudioPlan $plan, StudioBoostThread $thread, array $displayed, array $votes, array $written, array $names): array
    {
        $start = self::startOf($plan);
        $zone = AdminTimeZone::current();
        $users = User::query()->whereKey(array_values(array_unique(array_column($thread->comments, 'user_id'))))->with('avatarAsset.variants')->get()->keyBy('id');
        $at = fn (int $seconds): CarbonImmutable => $start->addSeconds($seconds);
        $node = fn (int $comment): ?int => $written[$comment] ?? null;
        // A comment the plan wrote is named as its own: a reply already there under it says so.
        $own = array_column($displayed, 'label', 'id');
        $nameOf = fn (int $comment): string => $names[$comment] ?? ($node($comment) !== null ? ($own[$node($comment)] ?? '') : '');
        // Their up and down votes as the site counts them now.
        $live = Comment::query()->whereKey(array_column($thread->comments, 'id'))->get(['id', 'upvotes_count', 'downvotes_count'])
            ->mapWithKeys(fn (Comment $comment): array => [(int) $comment->id => [(int) $comment->upvotes_count, (int) $comment->downvotes_count]])->all();
        $livePlan = [];
        $roots = [];
        $under = [];

        foreach ($thread->comments as $comment) {
            if ($node($comment['id']) !== null) {
                $livePlan[$node($comment['id'])] = $live[$comment['id']] ?? [0, 0];

                continue;
            }

            $row = [
                'posted' => true,
                'id' => 'p'.$comment['id'],
                'commentId' => $comment['id'],
                'label' => $names[$comment['id']] ?? '',
                'reply' => $comment['parent_id'] !== null,
                'replyTo' => $comment['parent_id'] !== null ? $nameOf($comment['parent_id']) : null,
                'persona' => StudioPlanFormat::author($users->get($comment['user_id'])),
                // Who wrote it: a member — anybody who is not a Persona, the post's author among them — or a Persona.
                'writer' => $users->get($comment['user_id'])?->role === UserRole::Persona ? 'persona' : 'member',
                'poster' => $comment['user_id'] === $thread->postAuthorId,
                'body' => $comment['body'],
                'offset' => self::signed((int) $start->diffInSeconds($comment['created_at'], false)),
                'when' => $comment['created_at']->setTimezone($zone)->format('d M Y, H:i'),
                'repliable' => $comment['repliable'],
                'flagged' => false,
                // The votes the site counts on it now, and those the plan prepares on it besides.
                'live' => $live[$comment['id']] ?? [0, 0],
                'up' => $votes['p'.$comment['id']]['up'] ?? 0,
                'down' => $votes['p'.$comment['id']]['down'] ?? 0,
                'rewriting' => false,
            ];

            if ($comment['parent_id'] !== null) {
                // Under the comment it answers: one already there, or one the plan wrote.
                $parent = $node($comment['parent_id']);
                $under[$parent !== null ? 'n'.$parent : 'p'.$comment['parent_id']][] = [$comment['created_at']->getTimestamp(), $row];
            } else {
                $roots[] = [$comment['created_at']->getTimestamp(), $row];
            }
        }

        $root = null;

        foreach ($displayed as $row) {
            $row = [...$row, 'posted' => false, 'when' => $at((int) $row['seconds'])->setTimezone($zone)->format('d M Y, H:i'), 'live' => $livePlan[$row['id']] ?? null];

            if (! $row['reply']) {
                $root = 'n'.$row['id'];
                $roots[] = [$at((int) $row['seconds'])->getTimestamp(), $row];
            } elseif ($row['postedParent'] !== null && $thread->comment((int) $row['postedParent']) !== null) {
                $under['p'.$row['postedParent']][] = [$at((int) $row['seconds'])->getTimestamp(), $row];
            } elseif ($row['postedParent'] !== null) {
                // Answering a comment the post no longer shows: drawn on its own, saying so.
                $roots[] = [$at((int) $row['seconds'])->getTimestamp(), $row];
            } else {
                $under[$root][] = [$at((int) $row['seconds'])->getTimestamp(), $row];
            }
        }

        usort($roots, fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $tree = [];

        foreach ($roots as [, $row]) {
            $tree[] = $row;
            $replies = $under[$row['posted'] ? $row['id'] : 'n'.$row['id']] ?? [];
            usort($replies, fn (array $a, array $b): int => $a[0] <=> $b[0]);
            array_push($tree, ...array_column($replies, 1));
        }

        return $tree;
    }

    /** A moment before or after the start, as it is read: `−2 h`, `+8 min`. */
    private static function signed(int $seconds): string
    {
        return ($seconds < 0 ? '−' : '+').self::relative(abs($seconds));
    }

    private function admin(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function toast(string $message, string $tone = 'error', bool $undoable = false): void
    {
        if ($undoable && $this->undo !== null) {
            $this->dispatch('rg-admin-toast', message: $message, tone: $tone, action: ['label' => 'Undo', 'event' => 'undo-studio-discussion', 'params' => ['token' => $this->undo['token']]]);

            return;
        }

        $this->dispatch('rg-admin-toast', message: $message, tone: $tone);
    }

    private function mostNodes(): int
    {
        return max(1, min(app(StudioThreadWriter::class)->maxNodes(), StudioDiscussionValidationRules::MOST_NODES));
    }

    /** How many comments a tree has until an administrator sets another number. */
    private static function defaultComments(): int
    {
        $count = config('content_studio.discussion_generation.default_comments');

        return is_int($count) && $count > 0 ? $count : 15;
    }

    /** Total comments within bounds. */
    private function boundCounts(): void
    {
        $this->totalCount = max(0, min($this->mostNodes(), $this->totalCount));
    }

    /** The Discussion settings as the session keeps them for this plan (SETTINGS_SESSION), when it does. */
    private function restoreSettings(): void
    {
        $kept = session(self::SETTINGS_SESSION.'.'.$this->planId);

        if (! is_array($kept) || $this->closed) {
            return;
        }

        if (is_int($kept['total'] ?? null)) {
            $this->totalCount = $kept['total'];
        }

        if (is_string($kept['mood'] ?? null) && ($kept['mood'] === '' || StudioThreadMood::tryFrom($kept['mood']) !== null)) {
            $this->mood = $kept['mood'];
        }
    }

    /** The Discussion settings as set now, kept in the session for this plan. */
    private function rememberSettings(): void
    {
        if ($this->planId === 0 || $this->gone || $this->closed) {
            return;
        }

        session()->put(self::SETTINGS_SESSION.'.'.$this->planId, [
            'total' => $this->totalCount,
            'mood' => $this->mood,
        ]);
    }

    /** The mood pinned, or none — drawn at random for each tree — for anything that is no mood. */
    private function chosenMood(): ?StudioThreadMood
    {
        return StudioThreadMood::tryFrom($this->mood);
    }

    /** @param Collection<int, User> $people */
    private static function nameOf(Collection $people, mixed $id): string
    {
        return StudioPlanFormat::author(is_numeric($id) ? $people->get((int) $id) : null)['name'] ?? 'A persona';
    }

    /**
     * One comment as this component handles it.
     *
     * @return array<string, mixed>
     */
    private static function row(?int $id, ?int $parentId, ?int $personaUserId, string $body, int $offsetSeconds, ?string $key = null, ?string $parentKey = null, int $sortOrder = 0, ?int $replyToCommentId = null): array
    {
        return ['id' => $id, 'key' => $key, 'parentId' => $parentId, 'parentKey' => $parentKey, 'replyToCommentId' => $replyToCommentId, 'personaUserId' => $personaUserId, 'body' => $body, 'offsetSeconds' => $offsetSeconds, 'sortOrder' => $sortOrder];
    }

    /**
     * The comments as the action takes them, each in its place among its
     * siblings by time, and which comment each index is: `n12` for the saved
     * comment 12, its key for a new one.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: StudioDiscussionData, 1: list<string>}
     */
    private static function data(array $rows): array
    {
        $groups = [];

        foreach ($rows as $index => $row) {
            $groups[$row['parentId'] ?? match (true) {
                $row['parentKey'] !== null => 'k:'.$row['parentKey'],
                ($row['replyToCommentId'] ?? null) !== null => 'c:'.$row['replyToCommentId'],
                default => 'post',
            }][] = $index;
        }

        $places = [];

        foreach ($groups as $indexes) {
            usort($indexes, fn (int $a, int $b): int => [$rows[$a]['offsetSeconds'], $rows[$a]['sortOrder'], $rows[$a]['id'] ?? PHP_INT_MAX] <=> [$rows[$b]['offsetSeconds'], $rows[$b]['sortOrder'], $rows[$b]['id'] ?? PHP_INT_MAX]);

            foreach ($indexes as $place => $index) {
                $places[$index] = $place;
            }
        }

        $nodes = [];
        $order = [];

        foreach ($rows as $index => $row) {
            $order[] = $row['id'] !== null ? 'n'.$row['id'] : (string) $row['key'];
            $nodes[] = new StudioDiscussionNodeData(
                id: $row['id'],
                key: $row['id'] === null ? $row['key'] : null,
                parentId: $row['parentId'],
                parentKey: $row['parentId'] === null ? $row['parentKey'] : null,
                personaUserId: $row['personaUserId'],
                body: (string) $row['body'],
                sortOrder: $places[$index] ?? 0,
                offsetSeconds: (int) $row['offsetSeconds'],
                replyToCommentId: $row['replyToCommentId'] ?? null,
            );
        }

        return [new StudioDiscussionData($nodes), $order];
    }

    /**
     * What Undo puts back into the discussion there is now, and nothing else:
     * a comment taken that is still there gets its text back — one written
     * again — and one gone comes back as a new one, under its comment when
     * that is still there or comes back with it.
     *
     * @param  list<array<string, mixed>>  $taken  the comments as they were before the change
     * @param  list<array<string, mixed>>  $current
     * @return list<array<string, mixed>>
     */
    private static function restored(array $taken, array $current): array
    {
        $before = array_column($taken, 'body', 'id');
        $there = array_flip(array_map(fn (array $row): int => (int) $row['id'], $current));
        $rows = array_map(fn (array $row): array => array_key_exists($row['id'], $before) ? [...$row, 'body' => $before[$row['id']]] : $row, $current);

        foreach ($taken as $row) {
            if (isset($there[(int) $row['id']])) {
                continue;
            }

            $parentThere = $row['parentId'] === null || isset($there[(int) $row['parentId']]);
            $rows[] = [
                ...$row,
                'id' => null,
                'key' => 'u'.$row['id'],
                'parentId' => $parentThere ? $row['parentId'] : null,
                'parentKey' => $parentThere ? null : 'u'.$row['parentId'],
            ];
        }

        return $rows;
    }

    /**
     * A discussion in one value (StudioDiscussionNode::fingerprintOf()) —
     * what tells whether the plan still has the discussion this page last
     * read or wrote.
     *
     * @param  iterable<StudioDiscussionNode>  $nodes
     */
    private static function fingerprintOf(iterable $nodes): string
    {
        return StudioDiscussionNode::fingerprintOf($nodes);
    }

    /**
     * The comments in the order the tree shows them: each comment on the post
     * by its time, each followed by its replies by theirs — the order the
     * Comment votes editor lists and labels them in too.
     *
     * @param  list<array<string, mixed>>  $rows  each with its `id`, `parentId`, `offsetSeconds` and `sortOrder`
     * @return list<array{row: array<string, mixed>, depth: int}>
     */
    public static function ordered(array $rows): array
    {
        $byTime = fn (array $a, array $b): int => [$a['offsetSeconds'], $a['sortOrder'], $a['id']] <=> [$b['offsetSeconds'], $b['sortOrder'], $b['id']];
        $roots = array_values(array_filter($rows, fn (array $row): bool => $row['parentId'] === null));
        usort($roots, $byTime);
        $ordered = [];

        foreach ($roots as $root) {
            $ordered[] = ['row' => $root, 'depth' => 0];
            $replies = array_values(array_filter($rows, fn (array $row): bool => $row['parentId'] === $root['id']));
            usort($replies, $byTime);

            foreach ($replies as $reply) {
                $ordered[] = ['row' => $reply, 'depth' => 1];
            }
        }

        return $ordered;
    }

    /**
     * Each comment's label in the order the tree shows them: C1, C2, …
     *
     * @param  list<array{row: array<string, mixed>, depth: int}>  $ordered
     * @return array<int, string>
     */
    public static function labels(array $ordered): array
    {
        $labels = [];

        foreach ($ordered as $index => $entry) {
            $labels[(int) $entry['row']['id']] = 'C'.($index + 1);
        }

        return $labels;
    }

    /** The unit a moment reads best in: whole days, whole hours, or minutes. */
    public static function unitFor(int $seconds): string
    {
        return match (true) {
            $seconds >= 86400 && $seconds % 86400 === 0 => 'd',
            $seconds >= 3600 && $seconds % 3600 === 0 => 'h',
            default => 'min',
        };
    }

    /** A time after the post as it is read: `8 min`, `2 h 15 min`, `1 d 3 h`. */
    public static function relative(int $seconds): string
    {
        $minutes = (int) round($seconds / 60);

        if ($minutes < 60) {
            return $minutes.' min';
        }

        if ($minutes < 1440) {
            return intdiv($minutes, 60).' h'.($minutes % 60 > 0 ? ' '.($minutes % 60).' min' : '');
        }

        return intdiv($minutes, 1440).' d'.(intdiv($minutes % 1440, 60) > 0 ? ' '.intdiv($minutes % 1440, 60).' h' : '');
    }
}
