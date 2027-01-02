<?php

namespace App\Filament\Resources\StudioPlans;

use App\Data\Studio\PlannedStudioAction;
use App\Enums\StudioActionFailure;
use App\Enums\StudioActionStatus;
use App\Enums\StudioActionType;
use App\Enums\StudioPlanPublicationMode;
use App\Enums\UserRole;
use App\Filament\Support\AdminTimeZone;
use App\Livewire\Admin\StudioPlanDiscussionEditor;
use App\Models\Comment;
use App\Models\Post;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\StudioAction;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Models\User;
use App\Queries\Studio\StudioActionsQuery;
use App\Support\Studio\StudioBoostThread;
use App\Support\Studio\StudioPlanSchedule;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

/**
 * A plan's Action plan as the Publication step shows it: every action of the
 * plan with when it happens, the part of the plan it belongs to, what it does
 * and after what, who does it, when it runs and how it stands — over a
 * timeline of the post's part and the discussion's.
 *
 * Before approval it is a preview: exactly the set approval would write now
 * (StudioPlanSchedule), drawn from the saved plan, with nothing written and
 * nothing sent. Once approved it is the plan's own rows of the business queue,
 * as they stand. Either way 25 a page, narrowed to the post's part or the
 * discussion's on the server.
 */
final class StudioActionPlan
{
    /** The parts of a plan an Action plan can be narrowed to, and the kinds of action each holds. */
    public const PARTS = [
        'post' => [StudioActionType::CreatePost, StudioActionType::VotePost, StudioActionType::VoteRating],
        'discussion' => [StudioActionType::CreateComment, StudioActionType::CreateReply, StudioActionType::VoteComment],
    ];

    /** How long a comment's text runs in a row before it is cut. */
    private const EXCERPT = 70;

    /** The most marks a lane draws: actions planned close together share one. */
    private const MARK_STEPS = 200;

    public function __construct(
        private readonly StudioPlanSchedule $schedule,
        private readonly StudioActionsQuery $actions,
    ) {}

    /**
     * What approving the plan now would write, and how it would run: the
     * figures the Publication step, its overdue notice and the confirmation
     * show.
     *
     * @return array{total: int, overdue: int, future: int, comments: int, replies: int, postUp: int, postDown: int, answers: int, postVoters: int, commentVotes: int, commentVoters: int, past: bool, editorial: ?string}
     */
    public function summary(StudioPlan $plan, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC')->startOfSecond();
        $planned = $this->schedule->of($plan, $now);
        $count = fn (callable $matching): int => count(array_filter($planned, $matching));
        $voters = fn (StudioActionType ...$types): int => count(array_unique(array_map(
            fn (PlannedStudioAction $item): ?int => $item->actorId,
            array_filter($planned, fn (PlannedStudioAction $item): bool => in_array($item->type, $types, true)),
        )));
        $way = fn (StudioActionType $type, string $way): int => $count(fn (PlannedStudioAction $item): bool => $item->type === $type && ($item->payload['vote_type'] ?? null) === $way);
        // The post's moment — or, for a boost, the start its comments are timed from.
        [$start] = StudioPlanSchedule::moments($plan, $now);

        return [
            'total' => count($planned),
            'overdue' => $count(fn (PlannedStudioAction $item): bool => self::overdue($plan, $item->key, $item->occursAt, $now)),
            'future' => $count(fn (PlannedStudioAction $item): bool => $item->runAfter->greaterThan($now)),
            'comments' => $count(fn (PlannedStudioAction $item): bool => $item->type === StudioActionType::CreateComment),
            'replies' => $count(fn (PlannedStudioAction $item): bool => $item->type === StudioActionType::CreateReply),
            'postUp' => $way(StudioActionType::VotePost, 'up'),
            'postDown' => $way(StudioActionType::VotePost, 'down'),
            'answers' => $count(fn (PlannedStudioAction $item): bool => $item->type === StudioActionType::VoteRating),
            'postVoters' => $voters(StudioActionType::VotePost, StudioActionType::VoteRating),
            'commentVotes' => $count(fn (PlannedStudioAction $item): bool => $item->type === StudioActionType::VoteComment),
            'commentVoters' => $voters(StudioActionType::VoteComment),
            'past' => $plan->publication_mode === StudioPlanPublicationMode::AtDate && $start->lessThan($now),
            'editorial' => $plan->publication_mode === StudioPlanPublicationMode::AtDate && $plan->publish_at !== null ? self::at($start) : null,
        ];
    }

    /**
     * The preview of a Draft: what approving it now would write.
     *
     * @return array<string, mixed>
     */
    public function preview(StudioPlan $plan, string $part, int $page): array
    {
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $planned = $this->schedule->of($plan, $now);
        $labels = $this->labels($plan, array_map(fn (PlannedStudioAction $item): array => ['actorId' => $item->actorId, 'payload' => $item->payload], $planned));
        // A boost's final timeline: the comments already under its post, which never move, among its own.
        $posted = $this->posted($plan, $labels);
        $order = array_flip([...array_map(fn (array $comment): string => $comment['key'], $posted), ...array_map(fn (PlannedStudioAction $item): string => $item->key, $planned)]);
        $entries = [...$posted, ...$planned];

        // By when each happens, then the comments already there, then as approval writes them.
        usort($entries, fn (array|PlannedStudioAction $a, array|PlannedStudioAction $b): int => [self::momentOf($a)->getTimestamp(), $order[self::keyOf($a)]] <=> [self::momentOf($b)->getTimestamp(), $order[self::keyOf($b)]]);

        $timeline = array_map(fn (array|PlannedStudioAction $item): array => is_array($item) ? [
            'part' => 'discussion',
            'at' => $item['at'],
            'tone' => 'done',
            'title' => self::short($item['at'], $now).' · '.$item['action'],
        ] : [
            'part' => self::partOf($item->type),
            'at' => $item->occursAt,
            'tone' => self::overdue($plan, $item->key, $item->occursAt, $now) ? 'overdue' : ($item->runAfter->greaterThan($now) ? 'scheduled' : 'ready'),
            'title' => self::short($item->occursAt, $now).' · '.$this->what($item->type, $item->payload, $labels)['action'],
        ], $entries);

        $shown = array_values(array_filter($entries, fn (array|PlannedStudioAction $item): bool => $part === 'all' || (is_array($item) ? 'discussion' : self::partOf($item->type)) === $part));
        [$page, $paginator] = self::page($shown, $page);

        $rows = array_map(function (array|PlannedStudioAction $item) use ($plan, $labels, $now): array {
            if (is_array($item)) {
                return [
                    'key' => $item['key'],
                    'planned' => self::short($item['at'], $now),
                    'overdue' => false,
                    'flag' => false,
                    ...self::part(StudioActionType::CreateComment),
                    'icon' => $item['reply'] ? 'reply' : 'message-square',
                    'action' => $item['action'],
                    'title' => $item['text'],
                    'strong' => false,
                    'after' => $item['after'],
                    'executor' => $item['by'],
                    'runs' => 'Already posted',
                    'runsNote' => null,
                    'state' => ['label' => 'Existing', 'tone' => 'neutral', 'dot' => false],
                    'reason' => null,
                    'links' => [],
                ];
            }

            $what = $this->what($item->type, $item->payload, $labels);
            $ready = ! $item->runAfter->greaterThan($now);

            $overdue = self::overdue($plan, $item->key, $item->occursAt, $now);

            return [
                'key' => $item->key,
                'planned' => self::short($item->occursAt, $now),
                'overdue' => $overdue,
                // Marked on the row and under its state, as the prototype marks it, for what follows the post only.
                'flag' => $overdue && $item->type !== StudioActionType::CreatePost,
                ...self::part($item->type),
                ...$what,
                'after' => $this->after($plan, $item->key, $item->type, $item->payload, $labels, $item->occursAt, $now),
                'executor' => $this->executor($item->actorId, $labels),
                'runs' => $ready ? 'On approval' : self::short($item->runAfter, $now),
                'runsNote' => null,
                'state' => $ready ? ['label' => 'Ready to run', 'tone' => 'info', 'dot' => false] : ['label' => 'Scheduled', 'tone' => 'neutral', 'dot' => false],
                'reason' => null,
                'links' => [],
            ];
        }, $paginator->items());

        $overdue = count(array_filter($timeline, fn (array $mark): bool => $mark['tone'] === 'overdue'));

        return [
            'preview' => true,
            'meta' => 'Calculated '.self::at($now).($plan->isBoost()
                ? ' · from the start and the times set on the Discussion step, among the comments already under the post'
                : ' · from the post’s date and the times set on the Post and Discussion steps'),
            'stats' => [
                ['label' => 'Total actions', 'value' => count($planned), 'tone' => null],
                ['label' => 'Overdue', 'value' => $overdue, 'tone' => $overdue > 0 ? 'due' : null],
                ['label' => 'In the future', 'value' => count(array_filter($timeline, fn (array $mark): bool => $mark['tone'] === 'scheduled')), 'tone' => null],
                ...($plan->isBoost() ? [['label' => 'Already posted', 'value' => count($posted), 'tone' => null]] : []),
            ],
            'legend' => [
                ['label' => 'Scheduled', 'tone' => 'scheduled'], ['label' => 'Ready to run', 'tone' => 'ready'], ['label' => 'Overdue', 'tone' => 'overdue'],
                ...($plan->isBoost() ? [['label' => 'Already posted', 'tone' => 'done']] : []),
            ],
            ...$this->timeline($timeline, $now),
            'parts' => self::parts($entries, $part, fn (array|PlannedStudioAction $item): StudioActionType => is_array($item) ? StudioActionType::CreateComment : $item->type),
            'part' => $part,
            'rows' => $rows,
            'paginator' => $paginator,
            'note' => 'Preview of the plan, from the saved draft. Nothing is queued until the publication is approved; the queue then records when each action really ran.',
        ];
    }

    /**
     * An approved plan's own actions, as they stand.
     *
     * @return array<string, mixed>
     */
    public function actual(StudioPlan $plan, string $part, int $page): array
    {
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $all = $this->actions->timelineOf($plan->id);
        $types = $part === 'all' ? null : self::PARTS[$part];
        $paginator = $this->actions->forPlan($plan->id, $types, $page);

        if ($paginator->currentPage() > $paginator->lastPage()) {
            $paginator = $this->actions->forPlan($plan->id, $types, $paginator->lastPage());
        }

        /** @var list<StudioAction> $shown */
        $shown = $paginator->items();
        $labels = $this->labels($plan, array_map(fn (StudioAction $action): array => ['actorId' => $action->actor_user_id, 'payload' => $action->payload], $shown));
        $byId = $all->keyBy('id');

        $timeline = array_values($all->map(fn (StudioAction $action): array => [
            'part' => self::partOf($action->type),
            'at' => $action->occurs_at,
            'tone' => self::tone($action, $now),
            'title' => self::short($action->occurs_at, $now).' · '.$action->status->name,
        ])->all());

        $rows = array_map(function (StudioAction $action) use ($plan, $labels, $now, $byId): array {
            $failure = StudioActionFailure::tryFrom((string) $action->failure_code);
            $parent = $action->parent_action_id !== null ? $byId->get($action->parent_action_id) : null;

            $overdue = $action->status === StudioActionStatus::Pending && $action->occurs_at->lessThan($now);

            return [
                'key' => 'action:'.$action->id,
                'id' => (int) $action->id,
                'planned' => self::short($action->occurs_at, $now),
                'overdue' => $overdue,
                'flag' => $overdue && $action->type !== StudioActionType::CreatePost,
                ...self::part($action->type),
                ...$this->what($action->type, $action->payload, $labels),
                'after' => $this->after($plan, $action->type === StudioActionType::CreatePost ? 'post' : 'action', $action->type, $action->payload, $labels, $action->occurs_at, $now)
                    .($parent !== null ? ' · #'.$parent->id : ''),
                'executor' => $this->executor($action->actor_user_id, $labels),
                ...self::runs($action, $now, short: true),
                'state' => self::state($action->status),
                'reason' => $failure !== null && $action->status !== StudioActionStatus::Done ? $failure->description() : null,
                'links' => self::links($action),
            ];
        }, $shown);

        $count = fn (StudioActionStatus ...$statuses): int => $all->filter(fn (StudioAction $action): bool => in_array($action->status, $statuses, true))->count();

        return [
            'preview' => false,
            'meta' => 'As it stands '.self::at($now).' · each action’s planned time, and when it really ran',
            'stats' => [
                ['label' => 'Done', 'value' => $count(StudioActionStatus::Done), 'tone' => null],
                ['label' => 'Waiting', 'value' => $count(StudioActionStatus::Pending, StudioActionStatus::Dispatched, StudioActionStatus::Running), 'tone' => null],
                ['label' => 'Need attention', 'value' => $count(StudioActionStatus::Held, StudioActionStatus::Failed), 'tone' => $count(StudioActionStatus::Held, StudioActionStatus::Failed) > 0 ? 'danger' : null],
                ['label' => 'Cancelled', 'value' => $count(StudioActionStatus::Cancelled), 'tone' => null],
            ],
            'legend' => [['label' => 'Pending', 'tone' => 'scheduled'], ['label' => 'Overdue', 'tone' => 'overdue'], ['label' => 'Running', 'tone' => 'ready'], ['label' => 'Done', 'tone' => 'done'], ['label' => 'Held or failed', 'tone' => 'error'], ['label' => 'Cancelled', 'tone' => 'cancelled']],
            ...$this->timeline($timeline, $now),
            'parts' => self::parts($all->all(), $part, fn (StudioAction $action): StudioActionType => $action->type),
            'part' => $part,
            'rows' => $rows,
            'paginator' => $paginator,
            'note' => 'Planned times are the plan’s own — a past date stays the date of what is written. When each action really ran is kept apart.',
            'active' => $count(StudioActionStatus::Pending, StudioActionStatus::Dispatched, StudioActionStatus::Running) > 0,
        ];
    }

    /**
     * The comments already under a boost's post, as its final timeline shows
     * them: each fixed at its own moment, named as the Discussion step names
     * it (E1, E2, …), with its writer and its text.
     *
     * @param  array{users: array<int, User>, nodes: array<int, string>, bodies: array<int, string>, parents: array<int, int>, posted: array<int, string>, groups: array<int, string>, options: array<int, string>}  $labels
     * @return list<array{key: string, at: CarbonImmutable, reply: bool, action: string, text: string, after: string, by: string}>
     */
    private function posted(StudioPlan $plan, array $labels): array
    {
        $post = $plan->isBoost() && $plan->target_post_id !== null ? Post::query()->find($plan->target_post_id) : null;

        if ($post === null) {
            return [];
        }

        $thread = StudioBoostThread::shownFor($post, $plan);
        $users = User::query()->whereKey(array_values(array_unique(array_column($thread->comments, 'user_id'))))->get()->keyBy('id');

        return array_map(fn (array $comment): array => [
            'key' => 'posted:'.$comment['id'],
            'at' => $comment['created_at'],
            'reply' => $comment['parent_id'] !== null,
            'action' => ($comment['parent_id'] !== null ? 'Existing reply · ' : 'Existing comment · ').($labels['posted'][$comment['id']] ?? ''),
            'text' => Str::limit(trim($comment['body']), self::EXCERPT),
            'after' => $comment['parent_id'] !== null ? 'Under '.($labels['posted'][$comment['parent_id']] ?? 'its comment') : 'Already on the post',
            // Who wrote it, and whether a member or a Persona.
            'by' => $this->executor($comment['user_id'], ['users' => $users->all()] + $labels)
                .($users->get($comment['user_id'])?->role === UserRole::Persona ? ' · Persona' : ' · Member'),
        ], array_values(array_filter($thread->comments, fn (array $comment): bool => isset($labels['posted'][$comment['id']]))));
    }

    /**
     * When an entry of a final timeline happens.
     *
     * @param  array{key: string, at: CarbonImmutable}|PlannedStudioAction  $item  a comment already on the post (posted()) or a planned action
     */
    private static function momentOf(array|PlannedStudioAction $item): CarbonImmutable
    {
        return is_array($item) ? $item['at'] : $item->occursAt;
    }

    /** @param  array{key: string, at: CarbonImmutable}|PlannedStudioAction  $item  a comment already on the post (posted()) or a planned action */
    private static function keyOf(array|PlannedStudioAction $item): string
    {
        return is_array($item) ? $item['key'] : $item->key;
    }

    /** A moment as the Action queue and the Publication step's notes show it, in the administrator's time zone. */
    public static function at(CarbonInterface $at): string
    {
        return $at->copy()->setTimezone(AdminTimeZone::current())->format('d M Y, H:i');
    }

    /**
     * A moment as the Action plan's table shows it, as the prototype's does:
     * Today, Yesterday or Tomorrow with the time, or the day and month — the
     * year only when it is not this one — in the administrator's time zone.
     */
    public static function short(CarbonInterface $at, CarbonInterface $now): string
    {
        $zone = AdminTimeZone::current();
        $at = CarbonImmutable::instance($at)->setTimezone($zone);
        $today = CarbonImmutable::instance($now)->setTimezone($zone)->startOfDay();
        $days = (int) $today->diffInDays($at->startOfDay(), false);

        return match ($days) {
            0 => 'Today',
            -1 => 'Yesterday',
            1 => 'Tomorrow',
            default => $at->format($at->year === $today->year ? 'd M' : 'd M Y'),
        }.' '.$at->format('H:i');
    }

    /** The part of the plan an action belongs to: the post's — itself, its votes and its rating answers — or the discussion's. */
    public static function partOf(StudioActionType $type): string
    {
        return in_array($type, self::PARTS['post'], true) ? 'post' : 'discussion';
    }

    /**
     * An action's state as a badge shows it — the business queue's own
     * states, by their own names.
     *
     * @return array{label: string, tone: string, dot: bool}
     */
    public static function state(StudioActionStatus $status): array
    {
        return match ($status) {
            StudioActionStatus::Pending => ['label' => 'Pending', 'tone' => 'outline', 'dot' => false],
            StudioActionStatus::Held => ['label' => 'Held', 'tone' => 'warning', 'dot' => false],
            StudioActionStatus::Dispatched => ['label' => 'Dispatched', 'tone' => 'info', 'dot' => false],
            StudioActionStatus::Running => ['label' => 'Running', 'tone' => 'info', 'dot' => true],
            StudioActionStatus::Done => ['label' => 'Done', 'tone' => 'success', 'dot' => false],
            StudioActionStatus::Failed => ['label' => 'Failed', 'tone' => 'danger', 'dot' => false],
            StudioActionStatus::Cancelled => ['label' => 'Cancelled', 'tone' => 'neutral', 'dot' => false],
        };
    }

    /**
     * When an action runs, or ran, and what is worth saying about it.
     *
     * @return array{runs: string, runsNote: ?string}
     */
    public static function runs(StudioAction $action, CarbonImmutable $now, bool $short = false): array
    {
        // A moment after a word reads on in lower case: “Ran today 19:23”.
        $at = fn (CarbonInterface $at): string => $short ? lcfirst(self::short($at, $now)) : self::at($at);

        return match ($action->status) {
            StudioActionStatus::Pending => [
                'runs' => $action->run_after->greaterThan($now) ? ($short ? self::short($action->run_after, $now) : self::at($action->run_after)) : 'Due now',
                'runsNote' => $action->deferrals > 0 ? 'Held back by its persona’s limit '.$action->deferrals.' '.Str::plural('time', $action->deferrals) : null,
            ],
            StudioActionStatus::Held => ['runs' => 'Waits to be resumed', 'runsNote' => null],
            StudioActionStatus::Dispatched => ['runs' => 'Sent '.$at($action->dispatched_at ?? $now), 'runsNote' => 'Attempt '.$action->attempts],
            StudioActionStatus::Running => ['runs' => 'Since '.$at($action->claimed_at ?? $now), 'runsNote' => 'Attempt '.$action->attempts],
            StudioActionStatus::Done => ['runs' => 'Ran '.$at($action->finished_at ?? $now), 'runsNote' => null],
            StudioActionStatus::Failed => ['runs' => 'Failed '.$at($action->finished_at ?? $now), 'runsNote' => 'After '.$action->attempts.' '.Str::plural('attempt', $action->attempts)],
            StudioActionStatus::Cancelled => ['runs' => 'Not run', 'runsNote' => null],
        };
    }

    /** Whether an action of this kind writes something of its own onto the site, which links() can lead to. */
    public static function writes(StudioActionType $type): bool
    {
        return in_array($type, [StudioActionType::CreatePost, StudioActionType::CreateComment, StudioActionType::CreateReply], true);
    }

    /**
     * Where what an action wrote can be seen on the site: the post, or the
     * comment on it — while the site shows it.
     *
     * @return list<array{label: string, url: string}>
     */
    public static function links(StudioAction $action): array
    {
        if ($action->status !== StudioActionStatus::Done || $action->result_id === null) {
            return [];
        }

        return match ($action->type) {
            StudioActionType::CreatePost => ($post = Post::query()->find($action->result_id)) !== null && $post->canReceiveComments()
                ? [['label' => 'Open post', 'url' => route('posts.show', $post)]]
                : [],
            StudioActionType::CreateComment, StudioActionType::CreateReply => ($comment = Comment::query()->with('post')->find($action->result_id)) !== null
                && $comment->post !== null && $comment->post->canReceiveComments() && $comment->canReceiveVotes()
                ? [['label' => 'Open comment', 'url' => route('posts.show', $comment->post).'#comment-'.$comment->id]]
                : [],
            default => [],
        };
    }

    /**
     * The persona's handles, the comments' labels and the rating questions'
     * and options' names the rows need, each read once.
     *
     * @param  list<array{actorId: ?int, payload: array<string, mixed>}>  $items
     * @return array{users: array<int, User>, nodes: array<int, string>, bodies: array<int, string>, parents: array<int, int>, posted: array<int, string>, groups: array<int, string>, options: array<int, string>}
     */
    private function labels(StudioPlan $plan, array $items): array
    {
        $nodes = StudioDiscussionNode::query()->where('studio_plan_id', $plan->id)->get(['id', 'parent_id', 'offset_seconds', 'sort_order', 'body']);
        $ordered = StudioPlanDiscussionEditor::ordered(array_values($nodes->map(fn (StudioDiscussionNode $node): array => [
            'id' => (int) $node->id,
            'parentId' => $node->parent_id !== null ? (int) $node->parent_id : null,
            'offsetSeconds' => (int) $node->offset_seconds,
            'sortOrder' => (int) $node->sort_order,
        ])->all()));
        $ids = fn (string $field): array => array_values(array_unique(array_filter(array_map(fn (array $item): mixed => $item['payload'][$field] ?? null, $items), is_int(...))));

        return [
            'users' => User::query()->whereKey(array_values(array_unique(array_filter(array_map(fn (array $item): ?int => $item['actorId'], $items), is_int(...)))))->get()->keyBy('id')->all(),
            'nodes' => StudioPlanDiscussionEditor::labels($ordered),
            'bodies' => $nodes->mapWithKeys(fn (StudioDiscussionNode $node): array => [(int) $node->id => (string) $node->body])->all(),
            'parents' => $nodes->whereNotNull('parent_id')->mapWithKeys(fn (StudioDiscussionNode $node): array => [(int) $node->id => (int) $node->parent_id])->all(),
            // A boost's comments already under its post, as the Discussion step names them.
            'posted' => self::postedLabels($plan),
            'groups' => RatingGroup::query()->whereKey($ids('rating_group_id'))->get()->mapWithKeys(fn (RatingGroup $group): array => [(int) $group->id => $group->translatedLabel()])->all(),
            'options' => RatingOption::query()->whereKey($ids('rating_option_id'))->get()->mapWithKeys(fn (RatingOption $option): array => [(int) $option->id => $option->translatedLabel()])->all(),
        ];
    }

    /**
     * The names the Discussion step gives the comments already under a
     * boost's post — E1, E2, … in the order they came, none for a comment
     * the plan wrote itself (StudioBoostThread::postedLabels()) — by id.
     *
     * @return array<int, string>
     */
    public static function postedLabels(StudioPlan $plan): array
    {
        $post = $plan->isBoost() && $plan->target_post_id !== null ? Post::query()->find($plan->target_post_id) : null;

        return $post === null ? [] : StudioBoostThread::shownFor($post, $plan)->postedLabels(StudioBoostThread::writtenBy($plan));
    }

    /**
     * What an action does, in the prototype's words — Publish post, Comment ·
     * C1, Reply to C1 · C2, Upvote C1, Answer · the question · the option —
     * with its icon, and a comment's own text to show when it is pointed at.
     *
     * @param  array<string, mixed>  $payload
     * @param  array{users: array<int, User>, nodes: array<int, string>, bodies: array<int, string>, parents: array<int, int>, posted: array<int, string>, groups: array<int, string>, options: array<int, string>}  $labels
     * @return array{icon: string, action: string, title: ?string, strong: bool}
     */
    private function what(StudioActionType $type, array $payload, array $labels): array
    {
        $node = is_int($payload['discussion_node_id'] ?? null) ? $payload['discussion_node_id'] : null;
        $label = $node !== null ? ($labels['nodes'][$node] ?? 'a removed comment') : null;
        $posted = is_int($payload['reply_to_comment_id'] ?? null) ? ($labels['posted'][$payload['reply_to_comment_id']] ?? 'a comment on the post') : null;
        // A vote on a comment already under a boost's post, named as the Discussion step names it.
        $voted = is_int($payload['comment_id'] ?? null) ? ($labels['posted'][$payload['comment_id']] ?? 'a comment on the post') : null;
        $parent = $posted ?? ($node !== null && isset($labels['parents'][$node]) ? ($labels['nodes'][$labels['parents'][$node]] ?? 'its comment') : 'its comment');
        $up = ($payload['vote_type'] ?? null) === 'up';
        $text = fn (): ?string => ($body = $payload['body'] ?? ($node !== null ? $labels['bodies'][$node] ?? null : null)) !== null ? Str::limit(trim((string) $body), self::EXCERPT) : null;

        return match ($type) {
            StudioActionType::CreatePost => ['icon' => 'newspaper', 'action' => 'Publish post', 'title' => null, 'strong' => true],
            StudioActionType::CreateComment => ['icon' => 'message-square', 'action' => 'Comment · '.$label, 'title' => $text(), 'strong' => false],
            StudioActionType::CreateReply => ['icon' => 'reply', 'action' => 'Reply to '.$parent.' · '.$label, 'title' => $text(), 'strong' => false],
            StudioActionType::VotePost => ['icon' => $up ? 'thumbs-up' : 'thumbs-down', 'action' => ($up ? 'Upvote' : 'Downvote').' the post', 'title' => null, 'strong' => false],
            StudioActionType::VoteComment => ['icon' => $up ? 'thumbs-up' : 'thumbs-down', 'action' => ($up ? 'Upvote ' : 'Downvote ').($voted ?? $label), 'title' => null, 'strong' => false],
            StudioActionType::VoteRating => [
                'icon' => 'star',
                'action' => 'Answer · '.($labels['groups'][(int) ($payload['rating_group_id'] ?? 0)] ?? 'a removed question').' · '.($labels['options'][(int) ($payload['rating_option_id'] ?? 0)] ?? 'a removed option'),
                'title' => null,
                'strong' => false,
            ],
        };
    }

    /**
     * What an action waits for, in words.
     *
     * @param  array<string, mixed>  $payload
     * @param  array{users: array<int, User>, nodes: array<int, string>, bodies: array<int, string>, parents: array<int, int>, posted: array<int, string>, groups: array<int, string>, options: array<int, string>}  $labels
     */
    private function after(StudioPlan $plan, string $key, StudioActionType $type, array $payload, array $labels, CarbonImmutable $occursAt, CarbonImmutable $now): string
    {
        if ($type === StudioActionType::CreatePost) {
            return $plan->publication_mode === StudioPlanPublicationMode::AtDate && $occursAt->lessThan($now)
                ? 'Starts the plan · keeps its past date'
                : 'Starts the plan';
        }

        if ($type === StudioActionType::CreateReply) {
            if (is_int($payload['reply_to_comment_id'] ?? null)) {
                return 'After '.($labels['posted'][$payload['reply_to_comment_id']] ?? 'the comment it answers');
            }

            $parent = $labels['parents'][(int) ($payload['discussion_node_id'] ?? 0)] ?? null;

            return 'After '.($parent !== null ? ($labels['nodes'][$parent] ?? 'its comment') : 'its comment');
        }

        // A boost writes no post: its comments come after its start.
        if ($plan->isBoost() && $type !== StudioActionType::VoteComment) {
            return $plan->publication_mode === StudioPlanPublicationMode::AtDate && $occursAt->lessThan($now)
                ? 'After the start · keeps its past date'
                : 'After the start';
        }

        if ($type === StudioActionType::VoteComment && is_int($payload['comment_id'] ?? null)) {
            return 'After '.($labels['posted'][$payload['comment_id']] ?? 'the comment it is on');
        }

        if ($type === StudioActionType::VoteComment) {
            return 'After '.($labels['nodes'][(int) ($payload['discussion_node_id'] ?? 0)] ?? 'its comment');
        }

        return 'After the post';
    }

    /** @param  array{users: array<int, User>, nodes: array<int, string>, bodies: array<int, string>, parents: array<int, int>, posted: array<int, string>, groups: array<int, string>, options: array<int, string>}  $labels */
    private function executor(?int $actorId, array $labels): string
    {
        $user = $actorId !== null ? ($labels['users'][$actorId] ?? null) : null;

        return match (true) {
            $actorId === null => 'No author selected',
            $user === null || $user->isTombstoned() => User::TOMBSTONE_DISPLAY_NAME,
            default => '@'.$user->username,
        };
    }

    /**
     * Whether an action's moment is past by the time the plan would be
     * approved now — a post published at once never is.
     */
    private static function overdue(StudioPlan $plan, string $key, CarbonImmutable $occursAt, CarbonImmutable $now): bool
    {
        if ($key === 'post' && $plan->publication_mode !== StudioPlanPublicationMode::AtDate) {
            return false;
        }

        return $occursAt->lessThan($now);
    }

    /** How a mark of an approved plan's timeline is drawn. */
    private static function tone(StudioAction $action, CarbonImmutable $now): string
    {
        return match ($action->status) {
            StudioActionStatus::Done => 'done',
            StudioActionStatus::Held, StudioActionStatus::Failed => 'error',
            StudioActionStatus::Cancelled => 'cancelled',
            StudioActionStatus::Dispatched, StudioActionStatus::Running => 'ready',
            StudioActionStatus::Pending => $action->occurs_at->lessThan($now) ? 'overdue' : 'scheduled',
        };
    }

    /**
     * @return array{part: string, partKey: string}
     */
    private static function part(StudioActionType $type): array
    {
        $part = self::partOf($type);

        return ['part' => $part === 'post' ? 'Post' : 'Discussion', 'partKey' => $part];
    }

    /**
     * The post's lane and the discussion's, each mark where its action falls
     * between the first and the last, and where now is when it falls between.
     *
     * @param  list<array{part: string, at: CarbonImmutable, tone: string, title: string}>  $marks
     * @return array{lanes: list<array{label: string, marks: list<array{left: string, tone: string, title: string}>}>, axis: list<string>, now: ?string}
     */
    private function timeline(array $marks, CarbonImmutable $now): array
    {
        if ($marks === []) {
            return ['lanes' => [], 'axis' => [], 'now' => null];
        }

        $times = array_map(fn (array $mark): int => $mark['at']->getTimestamp(), $marks);
        $first = min($times);
        $span = max(1, max($times) - $first);
        // Kept a step in from either end, so a mark at the first or the last moment is drawn whole.
        $position = fn (int $at): float => 0.01 + 0.98 * max(0.0, min(1.0, ($at - $first) / $span));
        $lanes = [];

        foreach (['post' => 'Post', 'discussion' => 'Discussion'] as $part => $label) {
            $drawn = [];

            foreach ($marks as $mark) {
                if ($mark['part'] !== $part) {
                    continue;
                }

                $step = (int) round($position($mark['at']->getTimestamp()) * self::MARK_STEPS);
                $drawn[$step.':'.$mark['tone']] ??= ['left' => number_format($step / self::MARK_STEPS * 100, 2, '.', '').'%', 'tone' => $mark['tone'], 'title' => $mark['title']];
            }

            $count = count(array_filter($marks, fn (array $mark): bool => $mark['part'] === $part));
            $lanes[] = ['label' => $label.' · '.$count, 'marks' => array_values($drawn)];
        }

        $nowAt = $now->getTimestamp();
        $short = fn (int $at): string => self::short(CarbonImmutable::createFromTimestamp($at, 'UTC'), $now);

        return [
            'lanes' => $lanes,
            'axis' => [$short($first), $short($first + intdiv($span, 2)), $short($first + $span)],
            'now' => $nowAt > $first && $nowAt < $first + $span ? number_format($position($nowAt) * 100, 2, '.', '').'%' : null,
        ];
    }

    /**
     * All, the post's part and the discussion's, each with how many it holds.
     *
     * @template T
     *
     * @param  array<int, T>  $items
     * @param  callable(T): StudioActionType  $typeOf
     * @return list<array{value: string, label: string}>
     */
    private static function parts(array $items, string $part, callable $typeOf): array
    {
        $count = fn (string $of): int => count(array_filter($items, fn (mixed $item): bool => $of === 'all' || self::partOf($typeOf($item)) === $of));

        return [
            ['value' => 'all', 'label' => 'All · '.$count('all')],
            ['value' => 'post', 'label' => 'Post · '.$count('post')],
            ['value' => 'discussion', 'label' => 'Discussion · '.$count('discussion')],
        ];
    }

    /**
     * One page of a preview — the last there is for a page past the end.
     *
     * @param  list<PlannedStudioAction|array<string, mixed>>  $items  the planned actions, and a boost's comments already there
     * @return array{0: int, 1: LengthAwarePaginatorContract<int, PlannedStudioAction|array<string, mixed>>}
     */
    private static function page(array $items, int $page): array
    {
        $last = max(1, (int) ceil(count($items) / StudioActionsQuery::PER_PAGE));
        $page = min(max(1, $page), $last);

        return [$page, new LengthAwarePaginator(
            array_slice($items, ($page - 1) * StudioActionsQuery::PER_PAGE, StudioActionsQuery::PER_PAGE),
            count($items),
            StudioActionsQuery::PER_PAGE,
            $page,
        )];
    }
}
