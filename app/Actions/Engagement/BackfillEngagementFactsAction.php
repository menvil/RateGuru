<?php

namespace App\Actions\Engagement;

use App\Enums\CommentStatus;
use App\Enums\EngagementFilter;
use App\Enums\EngagementSignal;
use App\Enums\GameAnswerOutcome;
use App\Enums\GameDuelStatus;
use App\Enums\PostStatus;
use App\Enums\ReportStatus;
use App\Enums\UserRole;
use App\Enums\VoteType;
use App\Models\Comment;
use App\Models\CommentVote;
use App\Models\EngagementFact;
use App\Models\Follow;
use App\Models\GameAnswer;
use App\Models\GameAttempt;
use App\Models\GameDuel;
use App\Models\GameVersion;
use App\Models\GameVersionPost;
use App\Models\Post;
use App\Models\PostSave;
use App\Models\PostVote;
use App\Models\RatingVote;
use App\Models\Report;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\UserActivityDay;
use App\Support\Engagement\BackfillWriter;
use App\Support\Engagement\EngagementDay;
use App\Support\Engagement\EngagementSubject;
use App\Support\Engagement\SiteFacts;
use App\Support\Games\Snapshot\GameVersionSnapshot;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Brings the site's history into the journal Engagement reads
 * (docs/architecture/engagement.md, "The history"): the facts the site would
 * have recorded had Engagement been there all along — accounts, votes,
 * answers, replies, comments kept, posts, saves, follows, upheld reports,
 * games, duels, active days and members' pictures in games — each dated when
 * it happened, on the member's own day. Read in batches by primary key, and
 * written once: run again, it adds only what is new. Only members' facts, and
 * only for what members did; it sends no notification.
 *
 * What the site never kept cannot be brought in: the days a member opened the
 * site without doing anything, the returns after days away, the posts that
 * were once on the first page of Hot, and a guest's games.
 */
final class BackfillEngagementFactsAction
{
    /** The parts of the history, in the order they are read. */
    public const array SOURCES = ['accounts', 'social', 'votes', 'ratings', 'comments', 'replies', 'kept', 'upvotes', 'posts', 'saves', 'follows', 'reports', 'games', 'rounds', 'duels', 'days', 'pictures'];

    private const int CHUNK = 1000;

    /** @var array<int, GameVersionSnapshot|null> */
    private array $snapshots = [];

    /**
     * @param  list<string>  $only  the parts to read; all of them when empty
     * @param  (Closure(string, int): void)|null  $progress  told each part's new facts as it finishes
     * @return array<string, int> the new facts each part wrote
     */
    public function handle(CarbonImmutable $now, array $only = [], ?Closure $progress = null): array
    {
        $written = [];

        foreach (self::SOURCES as $source) {
            if ($only !== [] && ! in_array($source, $only, true)) {
                continue;
            }

            $writer = new BackfillWriter;
            match ($source) {
                'accounts' => $this->accounts($writer, $now),
                'social' => $this->social($writer),
                'votes' => $this->votes($writer),
                'ratings' => $this->ratings($writer),
                'comments' => $this->comments($writer),
                'replies' => $this->replies($writer),
                'kept' => $this->kept($writer, $now),
                'upvotes' => $this->upvotes($writer),
                'posts' => $this->posts($writer),
                'saves' => $this->saves($writer),
                'follows' => $this->follows($writer),
                'reports' => $this->reports($writer),
                'games' => $this->games($writer),
                'rounds' => $this->rounds($writer),
                'duels' => $this->duels($writer),
                'days' => $this->days($writer),
                'pictures' => $this->pictures($writer),
            };
            $written[$source] = $writer->flush();

            if ($progress !== null) {
                $progress($source, $written[$source]);
            }
        }

        return $written;
    }

    /** Signed up, confirmed, a profile completed — when its avatar came — and every anniversary passed, on its date. */
    private function accounts(BackfillWriter $facts, CarbonImmutable $now): void
    {
        $query = User::query()
            ->where('users.role', UserRole::User->value)
            ->whereNull('users.anonymized_at')
            ->leftJoin('media_assets', 'media_assets.id', '=', 'users.avatar_asset_id');

        $this->read($query, ['users.id', 'users.created_at', 'users.email_verified_at', 'users.email_first_verified_at', 'users.avatar_asset_id', 'users.display_name', 'users.bio', 'users.timezone', 'users.visit_country', 'users.signup_country', 'media_assets.created_at as avatar_at'], function (User $user) use ($facts, $now): void {
            $id = (int) $user->id;
            $signedUp = self::at($user->created_at);

            if ($signedUp === null) {
                return;
            }

            $facts->add($id, EngagementSignal::AccountRegistered, EngagementSubject::once(), $signedUp);

            $confirmed = self::at($user->email_first_verified_at ?? $user->email_verified_at);

            if ($confirmed !== null) {
                $facts->add($id, EngagementSignal::AccountEmailConfirmed, EngagementSubject::once(), $confirmed);
            }

            // Complete once its last part came: the avatar, the one part that keeps the moment it was added.
            if ($user->avatar_asset_id !== null && filled($user->display_name) && filled($user->bio)) {
                $facts->add($id, EngagementSignal::AccountProfileCompleted, EngagementSubject::once(), self::at($user->getAttribute('avatar_at')) ?? $signedUp);
            }

            // On the date of each year in the member's own zone, as the live recorder finds it — 29 February kept on 28
            // February in other years.
            $local = $signedUp->setTimezone(EngagementDay::zoneOf($user));

            for ($years = 1; $local->addYearsNoOverflow($years)->lessThanOrEqualTo($now); $years++) {
                $facts->add($id, EngagementSignal::AccountAnniversary, EngagementSubject::of('year', $years), $local->addYearsNoOverflow($years)->utc(), $years);
            }
        }, 'users.id');
    }

    private function social(BackfillWriter $facts): void
    {
        $query = self::byMembers(SocialAccount::query(), 'social_accounts.user_id');

        $this->read($query, ['social_accounts.id', 'social_accounts.user_id', 'social_accounts.provider', 'social_accounts.created_at'], function (SocialAccount $row) use ($facts): void {
            $facts->add((int) $row->user_id, EngagementSignal::AccountSocialLinked, EngagementSubject::of('provider', self::value($row->provider)), self::at($row->created_at) ?? CarbonImmutable::now());
        }, 'social_accounts.id');
    }

    /** A member's vote on a post — their day active — and the author's for it. */
    private function votes(BackfillWriter $facts): void
    {
        $query = self::byMembers(PostVote::query(), 'post_votes.user_id')->join('posts', 'posts.id', '=', 'post_votes.post_id');

        $this->read($query, ['post_votes.id', 'post_votes.user_id', 'post_votes.post_id', 'post_votes.created_at', 'posts.user_id as author_id', 'posts.category_id'], function (PostVote $row) use ($facts): void {
            $at = self::at($row->created_at) ?? CarbonImmutable::now();
            $filters = self::category($row->getAttribute('category_id'));
            $authorId = (int) $row->getAttribute('author_id');

            $facts->add((int) $row->user_id, EngagementSignal::VoteCast, EngagementSubject::post((int) $row->post_id), $at, null, $filters);
            $facts->add((int) $row->user_id, EngagementSignal::DayActive, EngagementSubject::theDay(), $at);

            if ($authorId !== (int) $row->user_id) {
                $facts->add($authorId, EngagementSignal::MyPostVoted, EngagementSubject::of('post', (int) $row->post_id, 'user', (int) $row->user_id), $at, null, $filters);
            }
        }, 'post_votes.id');
    }

    private function ratings(BackfillWriter $facts): void
    {
        $query = self::byMembers(RatingVote::query(), 'rating_votes.user_id')->join('posts', 'posts.id', '=', 'rating_votes.post_id');

        $this->read($query, ['rating_votes.id', 'rating_votes.user_id', 'rating_votes.post_id', 'rating_votes.rating_group_id', 'rating_votes.created_at', 'posts.category_id'], function (RatingVote $row) use ($facts): void {
            $at = self::at($row->created_at) ?? CarbonImmutable::now();

            $facts->add((int) $row->user_id, EngagementSignal::RatingAnswered, EngagementSubject::of('post', (int) $row->post_id, 'question', (int) $row->rating_group_id), $at, null, self::category($row->getAttribute('category_id')));
            $facts->add((int) $row->user_id, EngagementSignal::DayActive, EngagementSubject::theDay(), $at);
        }, 'rating_votes.id');
    }

    /**
     * A member's reply to someone else's comment, and that comment's author's for it — a reply deleted since
     * included: undoing what one did keeps its fact.
     */
    /**
     * Every comment and reply a member posted, when they posted it — whatever became of it since, as a comment counts
     * the moment it is posted (SiteFacts::commented()): a day of the member's streak where the rules count comments.
     */
    private function comments(BackfillWriter $facts): void
    {
        $this->read(self::byMembers(Comment::withTrashed(), 'comments.user_id'), ['comments.id', 'comments.user_id', 'comments.created_at'], function (Comment $row) use ($facts): void {
            $facts->add((int) $row->user_id, EngagementSignal::CommentPosted, EngagementSubject::comment((int) $row->id), self::at($row->created_at) ?? CarbonImmutable::now());
        }, 'comments.id');
    }

    private function replies(BackfillWriter $facts): void
    {
        $query = self::byMembers(Comment::withTrashed()->from('comments as replies'), 'replies.user_id')
            ->join('comments as parents', 'parents.id', '=', 'replies.parent_id')
            ->whereColumn('parents.user_id', '!=', 'replies.user_id');

        $this->read($query, ['replies.id', 'replies.user_id', 'replies.parent_id', 'replies.created_at', 'parents.user_id as parent_author_id'], function (Comment $row) use ($facts): void {
            $at = self::at($row->created_at) ?? CarbonImmutable::now();

            $facts->add((int) $row->user_id, EngagementSignal::CommentReplied, EngagementSubject::comment((int) $row->parent_id), $at);
            $facts->add((int) $row->getAttribute('parent_author_id'), EngagementSignal::MyCommentReplied, EngagementSubject::of('comment', (int) $row->parent_id, 'user', (int) $row->user_id), $at);
        }, 'replies.id');
    }

    /** A member's top-level comment visible 48 hours on, never removed nor deleted, on a post still published. */
    private function kept(BackfillWriter $facts, CarbonImmutable $now): void
    {
        $query = self::byMembers(Comment::query(), 'comments.user_id')
            ->join('posts', 'posts.id', '=', 'comments.post_id')
            ->whereNull('comments.parent_id')
            ->whereNull('comments.moderation_removed_at')
            ->where('comments.status', CommentStatus::Visible->value)
            ->where('comments.created_at', '<=', $now->subHours(RecordKeptCommentsAction::KEPT_HOURS))
            ->where('posts.status', PostStatus::Published->value)
            ->whereNull('posts.deleted_at');

        $this->read($query, ['comments.id', 'comments.user_id', 'comments.created_at', 'posts.category_id'], function (Comment $row) use ($facts): void {
            $at = (self::at($row->created_at) ?? CarbonImmutable::now())->addHours(RecordKeptCommentsAction::KEPT_HOURS);

            $facts->add((int) $row->user_id, EngagementSignal::CommentKept, EngagementSubject::comment((int) $row->id), $at, null, self::category($row->getAttribute('category_id')));
        }, 'comments.id');
    }

    /** A member's upvote on someone else's comment, for its author. */
    private function upvotes(BackfillWriter $facts): void
    {
        $query = self::byMembers(CommentVote::query(), 'comment_votes.user_id')
            ->join('comments', 'comments.id', '=', 'comment_votes.comment_id')
            ->where('comment_votes.type', VoteType::Up->value)
            ->whereColumn('comments.user_id', '!=', 'comment_votes.user_id');

        $this->read($query, ['comment_votes.id', 'comment_votes.user_id', 'comment_votes.comment_id', 'comment_votes.created_at', 'comments.user_id as author_id'], function (CommentVote $row) use ($facts): void {
            $facts->add((int) $row->getAttribute('author_id'), EngagementSignal::MyCommentUpvoted, EngagementSubject::of('comment', (int) $row->comment_id, 'user', (int) $row->user_id), self::at($row->created_at) ?? CarbonImmutable::now());
        }, 'comment_votes.id');
    }

    /**
     * Every post a member sent, when they sent it — published at once, or for moderation, whatever became of it since,
     * as a post counts the moment it is sent (SiteFacts::posted()) — and the ones published, when they were.
     */
    private function posts(BackfillWriter $facts): void
    {
        $query = self::byMembers(Post::query()->withTrashed(), 'posts.user_id');

        $this->read($query, ['posts.id', 'posts.user_id', 'posts.created_at', 'posts.published_at', 'posts.category_id'], function (Post $row) use ($facts): void {
            $facts->add((int) $row->user_id, EngagementSignal::PostSubmitted, EngagementSubject::post((int) $row->id), self::at($row->created_at) ?? CarbonImmutable::now(), null, self::category($row->category_id));

            if ($row->published_at !== null) {
                $facts->add((int) $row->user_id, EngagementSignal::PostPublished, EngagementSubject::post((int) $row->id), self::at($row->published_at) ?? CarbonImmutable::now(), null, self::category($row->category_id));
            }
        }, 'posts.id');
    }

    private function saves(BackfillWriter $facts): void
    {
        $this->read(self::byMembers(PostSave::query(), 'post_saves.user_id'), ['post_saves.id', 'post_saves.user_id', 'post_saves.post_id', 'post_saves.created_at'], function (PostSave $row) use ($facts): void {
            $facts->add((int) $row->user_id, EngagementSignal::PostSaved, EngagementSubject::post((int) $row->post_id), self::at($row->created_at) ?? CarbonImmutable::now());
        }, 'post_saves.id');
    }

    /** A member following someone, and the author's new follower. */
    private function follows(BackfillWriter $facts): void
    {
        $this->read(self::byMembers(Follow::query(), 'follows.follower_id'), ['follows.id', 'follows.follower_id', 'follows.author_id', 'follows.created_at'], function (Follow $row) use ($facts): void {
            $at = self::at($row->created_at) ?? CarbonImmutable::now();

            $facts->add((int) $row->follower_id, EngagementSignal::AuthorFollowed, EngagementSubject::user((int) $row->author_id), $at);
            $facts->add((int) $row->author_id, EngagementSignal::FollowerGained, EngagementSubject::user((int) $row->follower_id), $at);
        }, 'follows.id');
    }

    private function reports(BackfillWriter $facts): void
    {
        $query = self::byMembers(Report::query(), 'reports.reporter_id')->where('reports.status', ReportStatus::Resolved->value);

        $this->read($query, ['reports.id', 'reports.reporter_id', 'reports.resolved_at', 'reports.updated_at'], function (Report $row) use ($facts): void {
            $facts->add((int) $row->reporter_id, EngagementSignal::ReportUpheld, EngagementSubject::of('report', (int) $row->id), self::at($row->resolved_at ?? $row->updated_at) ?? CarbonImmutable::now());
        }, 'reports.id');

        // A decision taken back while the history was read — a report reopened as its fact was on its way — takes its fact
        // with it, as a reopening does. Only a report there and no longer resolved: one deleted since, with the post it
        // was about, was decided all the same, and its fact stays.
        $facts->flush();
        $upheld = EngagementFact::query()->where('signal', EngagementSignal::ReportUpheld->value)->pluck('subject', 'id');
        $reopened = Report::query()->whereIn('id', $upheld->map(fn (string $subject): int => (int) substr($subject, strlen('report:')))->values())
            ->where('status', '!=', ReportStatus::Resolved->value)->pluck('id')->map(fn (mixed $id): string => 'report:'.$id)->all();
        EngagementFact::query()->whereKey($upheld->filter(fn (string $subject): bool => in_array($subject, $reopened, true))->keys())->delete();
    }

    /**
     * A member's games: started — their day active — and, played through, completed with its points, perfect when
     * every scored round was right.
     */
    private function games(BackfillWriter $facts): void
    {
        $query = self::byMembers(GameAttempt::query(), 'game_attempts.user_id');

        $this->read($query, ['game_attempts.id', 'game_attempts.user_id', 'game_attempts.game_id', 'game_attempts.version_id', 'game_attempts.matches', 'game_attempts.score', 'game_attempts.max_score', 'game_attempts.started_at', 'game_attempts.completed_at', 'game_attempts.created_at'], function (GameAttempt $row) use ($facts): void {
            $user = (int) $row->user_id;
            $subject = EngagementSubject::of('attempt', (int) $row->id);
            $game = [EngagementFilter::Game->value => (string) $row->game_id];
            $started = self::at($row->started_at ?? $row->created_at) ?? CarbonImmutable::now();

            $facts->add($user, EngagementSignal::GameStarted, $subject, $started, null, $game);
            $facts->add($user, EngagementSignal::DayActive, EngagementSubject::theDay(), $started);

            $completed = self::at($row->completed_at);

            if ($completed === null) {
                return;
            }

            $score = (int) $row->score;
            $facts->add($user, EngagementSignal::GameCompleted, $subject, $completed, SiteFacts::share($score, (int) $row->max_score), $game);
            $facts->add($user, EngagementSignal::GamePoints, $subject, $completed, $score, $game);
            $scored = $this->snapshot((int) $row->version_id)?->scoredRoundCount() ?? 0;

            if ($scored > 0 && (int) $row->matches === $scored) {
                $facts->add($user, EngagementSignal::GamePerfect, $subject, $completed, $score, $game);
            }
        }, 'game_attempts.id');
    }

    /** Each round a member answered: its kind, and for a scored round whether it came out right. */
    private function rounds(BackfillWriter $facts): void
    {
        $query = self::byMembers(GameAnswer::query()->join('game_attempts', 'game_attempts.id', '=', 'game_answers.attempt_id'), 'game_attempts.user_id');

        $this->read($query, ['game_answers.id', 'game_answers.attempt_id', 'game_answers.round_index', 'game_answers.outcome', 'game_answers.answered_at', 'game_answers.created_at', 'game_attempts.user_id', 'game_attempts.game_id', 'game_attempts.version_id'], function (GameAnswer $row) use ($facts): void {
            $filters = [EngagementFilter::Game->value => (string) $row->getAttribute('game_id')];
            $mode = $this->snapshot((int) $row->getAttribute('version_id'))?->round((int) $row->round_index)?->mode;

            if ($mode !== null) {
                $filters[EngagementFilter::RoundType->value] = $mode->value;
            }

            $outcome = self::value($row->outcome);

            if ($outcome !== GameAnswerOutcome::Neutral->value) {
                $filters[EngagementFilter::Outcome->value] = $outcome === GameAnswerOutcome::Correct->value ? 'right' : 'wrong';
            }

            $facts->add((int) $row->getAttribute('user_id'), EngagementSignal::RoundAnswered, EngagementSubject::of('attempt', (int) $row->attempt_id, 'round', (int) $row->round_index), self::at($row->answered_at ?? $row->created_at) ?? CarbonImmutable::now(), null, $filters);
        }, 'game_answers.id');
    }

    /** A member's duels fought to their end, and a ladder completed with its last win. */
    private function duels(BackfillWriter $facts): void
    {
        $query = self::byMembers(GameDuel::query()->join('game_attempts', 'game_attempts.id', '=', 'game_duels.attempt_id'), 'game_attempts.user_id')
            ->whereIn('game_duels.status', [GameDuelStatus::Won->value, GameDuelStatus::Lost->value]);

        $this->read($query, ['game_duels.id', 'game_duels.attempt_id', 'game_duels.rung', 'game_duels.status', 'game_duels.completed_at', 'game_duels.updated_at', 'game_attempts.user_id', 'game_attempts.game_id', 'game_attempts.version_id'], function (GameDuel $row) use ($facts): void {
            $user = (int) $row->getAttribute('user_id');
            $game = [EngagementFilter::Game->value => (string) $row->getAttribute('game_id')];
            $at = self::at($row->completed_at ?? $row->updated_at) ?? CarbonImmutable::now();
            $won = self::value($row->status) === GameDuelStatus::Won->value;

            $facts->add($user, $won ? EngagementSignal::DuelWon : EngagementSignal::DuelLost, EngagementSubject::of('duel', (int) $row->id), $at, null, $game);

            $rungs = count($this->snapshot((int) $row->getAttribute('version_id'))->duel->rungs ?? []);

            if ($won && $rungs > 0 && (int) $row->rung === $rungs - 1) {
                $facts->add($user, EngagementSignal::DuelLadderCompleted, EngagementSubject::of('attempt', (int) $row->attempt_id), $at, null, $game);
            }
        }, 'game_duels.id');
    }

    /**
     * The rest of a member's active days, as the site counts them: every comment and every post they made — deleted
     * since or not — besides the votes, answers and games read above, and the days Analytics kept.
     */
    private function days(BackfillWriter $facts): void
    {
        $active = fn (Model $row) => ($at = self::at($row->getAttribute('created_at'))) === null ? null : $facts->add((int) $row->getAttribute('user_id'), EngagementSignal::DayActive, EngagementSubject::theDay(), $at);

        $this->read(self::byMembers(Comment::withTrashed(), 'comments.user_id'), ['comments.id', 'comments.user_id', 'comments.created_at'], $active, 'comments.id');
        $this->read(self::byMembers(Post::withTrashed(), 'posts.user_id'), ['posts.id', 'posts.user_id', 'posts.created_at'], $active, 'posts.id');
        $this->read(self::byMembers(UserActivityDay::query(), 'user_activity_days.user_id'), ['user_activity_days.id', 'user_activity_days.user_id', 'user_activity_days.first_at as created_at'], $active, 'user_activity_days.id');
    }

    /** A member's post whose picture a published game version used, once a post and game: read version by version. */
    private function pictures(BackfillWriter $facts): void
    {
        GameVersion::query()->whereNotNull('published_at')->select(['id', 'game_id', 'published_at'])->chunkById(100, function ($versions) use ($facts): void {
            foreach ($versions as $version) {
                $gameId = (int) $version->game_id;
                $at = self::at($version->published_at) ?? CarbonImmutable::now();

                self::byMembers(GameVersionPost::query()->join('posts', 'posts.id', '=', 'game_version_posts.post_id'), 'posts.user_id')
                    ->where('game_version_posts.version_id', $version->id)
                    ->get(['game_version_posts.post_id', 'posts.user_id'])
                    ->each(function (GameVersionPost $row) use ($facts, $gameId, $at): void {
                        $postId = (int) $row->getAttribute('post_id');

                        $facts->add((int) $row->getAttribute('user_id'), EngagementSignal::MyPostInGame, EngagementSubject::of('post', $postId, 'game', $gameId), $at, null, [EngagementFilter::Game->value => (string) $gameId]);
                    });
            }
        });
    }

    /**
     * A query narrowed to rows of members — no Persona, staff or deleted account — by the column naming the person.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private static function byMembers(Builder $query, string $column): Builder
    {
        return $query->join('users as members', 'members.id', '=', $column)
            ->where('members.role', UserRole::User->value)
            ->whereNull('members.anonymized_at');
    }

    /**
     * Every row of a query in batches by its key, each handed on as the query's model — a column a join brought in read
     * by its name.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<string>  $columns
     * @param  Closure(TModel): void  $each
     */
    private function read(Builder $query, array $columns, Closure $each, string $key = 'id'): void
    {
        $query->select($columns)->chunkById(self::CHUNK, function ($rows) use ($each): void {
            foreach ($rows as $row) {
                $each($row);
            }
        }, $key, str_contains($key, '.') ? substr($key, (int) strrpos($key, '.') + 1) : $key);
    }

    private function snapshot(int $versionId): ?GameVersionSnapshot
    {
        if (! array_key_exists($versionId, $this->snapshots)) {
            $this->snapshots[$versionId] = GameVersion::query()->find($versionId)?->read();
        }

        return $this->snapshots[$versionId];
    }

    private static function at(mixed $value): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::parse($value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s') : (string) $value, 'UTC');
    }

    /** A column's value as stored, whether the model reads it as an enum or not. */
    private static function value(mixed $value): string
    {
        return $value instanceof BackedEnum ? (string) $value->value : (string) $value;
    }

    /** @return array<string, string> */
    private static function category(mixed $categoryId): array
    {
        return $categoryId === null ? [] : [EngagementFilter::Category->value => (string) $categoryId];
    }
}
