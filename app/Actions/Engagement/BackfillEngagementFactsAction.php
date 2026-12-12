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
use App\Support\Engagement\EngagementSubject;
use App\Support\Games\Snapshot\GameVersionSnapshot;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;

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
    public const array SOURCES = ['accounts', 'social', 'votes', 'ratings', 'replies', 'kept', 'upvotes', 'posts', 'saves', 'follows', 'reports', 'games', 'rounds', 'duels', 'days', 'pictures'];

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

    /** Signed up, confirmed, a profile completed, and every anniversary passed. */
    private function accounts(BackfillWriter $facts, CarbonImmutable $now): void
    {
        $this->members()->select(['id', 'created_at', 'email_verified_at', 'email_first_verified_at', 'avatar_asset_id', 'display_name', 'bio', 'updated_at'])
            ->chunkById(self::CHUNK, function ($users) use ($facts, $now): void {
                foreach ($users as $user) {
                    $id = (int) $user->id;
                    $signedUp = self::at($user->created_at);

                    if ($signedUp === null) {
                        continue;
                    }

                    $facts->add($id, EngagementSignal::AccountRegistered, EngagementSubject::once(), $signedUp);

                    $confirmed = self::at($user->email_first_verified_at ?? $user->email_verified_at);

                    if ($confirmed !== null) {
                        $facts->add($id, EngagementSignal::AccountEmailConfirmed, EngagementSubject::once(), $confirmed);
                    }

                    if ($user->avatar_asset_id !== null && filled($user->display_name) && filled($user->bio)) {
                        $facts->add($id, EngagementSignal::AccountProfileCompleted, EngagementSubject::once(), self::at($user->updated_at) ?? $signedUp);
                    }

                    for ($years = 1; $signedUp->addYears($years)->lessThanOrEqualTo($now); $years++) {
                        $facts->add($id, EngagementSignal::AccountAnniversary, EngagementSubject::of('year', $years), $signedUp->addYears($years), $years);
                    }
                }
            });
    }

    private function social(BackfillWriter $facts): void
    {
        $this->read(SocialAccount::query(), ['id', 'user_id', 'provider', 'created_at'], function (object $row) use ($facts): void {
            $facts->add((int) $row->user_id, EngagementSignal::AccountSocialLinked, EngagementSubject::of('provider', self::value($row->provider)), self::at($row->created_at) ?? CarbonImmutable::now());
        });
    }

    /** A member's vote on a post, and the author's for it. */
    private function votes(BackfillWriter $facts): void
    {
        $query = PostVote::query()
            ->join('posts', 'posts.id', '=', 'post_votes.post_id')
            ->join('users as voters', 'voters.id', '=', 'post_votes.user_id')
            ->where('voters.role', UserRole::User->value);

        $this->read($query, ['post_votes.id', 'post_votes.user_id', 'post_votes.post_id', 'post_votes.created_at', 'posts.user_id as author_id', 'posts.category_id'], function (object $row) use ($facts): void {
            $at = self::at($row->created_at) ?? CarbonImmutable::now();
            $filters = self::category($row->category_id);

            $facts->add((int) $row->user_id, EngagementSignal::VoteCast, EngagementSubject::post((int) $row->post_id), $at, null, $filters);

            if ((int) $row->author_id !== (int) $row->user_id) {
                $facts->add((int) $row->author_id, EngagementSignal::MyPostVoted, EngagementSubject::of('post', (int) $row->post_id, 'user', (int) $row->user_id), $at, null, $filters);
            }
        }, 'post_votes.id');
    }

    private function ratings(BackfillWriter $facts): void
    {
        $query = RatingVote::query()->join('posts', 'posts.id', '=', 'rating_votes.post_id');

        $this->read($query, ['rating_votes.id', 'rating_votes.user_id', 'rating_votes.post_id', 'rating_votes.rating_group_id', 'rating_votes.created_at', 'posts.category_id'], function (object $row) use ($facts): void {
            $facts->add((int) $row->user_id, EngagementSignal::RatingAnswered, EngagementSubject::of('post', (int) $row->post_id, 'question', (int) $row->rating_group_id), self::at($row->created_at) ?? CarbonImmutable::now(), null, self::category($row->category_id));
        }, 'rating_votes.id');
    }

    /** A member's reply to someone else's comment, and that comment's author's for it. */
    private function replies(BackfillWriter $facts): void
    {
        $query = Comment::query()->from('comments as replies')
            ->join('comments as parents', 'parents.id', '=', 'replies.parent_id')
            ->join('users as repliers', 'repliers.id', '=', 'replies.user_id')
            ->where('repliers.role', UserRole::User->value)
            ->whereColumn('parents.user_id', '!=', 'replies.user_id');

        $this->read($query, ['replies.id', 'replies.user_id', 'replies.parent_id', 'replies.created_at', 'parents.user_id as parent_author_id'], function (object $row) use ($facts): void {
            $at = self::at($row->created_at) ?? CarbonImmutable::now();

            $facts->add((int) $row->user_id, EngagementSignal::CommentReplied, EngagementSubject::comment((int) $row->parent_id), $at);
            $facts->add((int) $row->parent_author_id, EngagementSignal::MyCommentReplied, EngagementSubject::of('comment', (int) $row->parent_id, 'user', (int) $row->user_id), $at);
        }, 'replies.id');
    }

    /** A top-level comment visible 48 hours on, never removed nor deleted, on a post still published. */
    private function kept(BackfillWriter $facts, CarbonImmutable $now): void
    {
        $query = Comment::query()
            ->join('posts', 'posts.id', '=', 'comments.post_id')
            ->whereNull('comments.parent_id')
            ->whereNull('comments.deleted_at')
            ->whereNull('comments.moderation_removed_at')
            ->where('comments.status', CommentStatus::Visible->value)
            ->where('comments.created_at', '<=', $now->subHours(RecordKeptCommentsAction::KEPT_HOURS))
            ->where('posts.status', PostStatus::Published->value)
            ->whereNull('posts.deleted_at');

        $this->read($query, ['comments.id', 'comments.user_id', 'comments.created_at', 'posts.category_id'], function (object $row) use ($facts): void {
            $at = (self::at($row->created_at) ?? CarbonImmutable::now())->addHours(RecordKeptCommentsAction::KEPT_HOURS);

            $facts->add((int) $row->user_id, EngagementSignal::CommentKept, EngagementSubject::comment((int) $row->id), $at, null, self::category($row->category_id));
        }, 'comments.id');
    }

    /** A member's upvote on someone else's comment, for its author. */
    private function upvotes(BackfillWriter $facts): void
    {
        $query = CommentVote::query()
            ->join('comments', 'comments.id', '=', 'comment_votes.comment_id')
            ->join('users as voters', 'voters.id', '=', 'comment_votes.user_id')
            ->where('voters.role', UserRole::User->value)
            ->where('comment_votes.type', VoteType::Up->value)
            ->whereColumn('comments.user_id', '!=', 'comment_votes.user_id');

        $this->read($query, ['comment_votes.id', 'comment_votes.user_id', 'comment_votes.comment_id', 'comment_votes.created_at', 'comments.user_id as author_id'], function (object $row) use ($facts): void {
            $facts->add((int) $row->author_id, EngagementSignal::MyCommentUpvoted, EngagementSubject::of('comment', (int) $row->comment_id, 'user', (int) $row->user_id), self::at($row->created_at) ?? CarbonImmutable::now());
        }, 'comment_votes.id');
    }

    private function posts(BackfillWriter $facts): void
    {
        $this->read(Post::query()->withTrashed()->whereNotNull('published_at'), ['id', 'user_id', 'published_at', 'category_id'], function (object $row) use ($facts): void {
            $facts->add((int) $row->user_id, EngagementSignal::PostPublished, EngagementSubject::post((int) $row->id), self::at($row->published_at) ?? CarbonImmutable::now(), null, self::category($row->category_id));
        });
    }

    private function saves(BackfillWriter $facts): void
    {
        $this->read(PostSave::query(), ['id', 'user_id', 'post_id', 'created_at'], function (object $row) use ($facts): void {
            $facts->add((int) $row->user_id, EngagementSignal::PostSaved, EngagementSubject::post((int) $row->post_id), self::at($row->created_at) ?? CarbonImmutable::now());
        });
    }

    /** A member following someone, and the author's new follower. */
    private function follows(BackfillWriter $facts): void
    {
        $query = Follow::query()->join('users as followers', 'followers.id', '=', 'follows.follower_id')->where('followers.role', UserRole::User->value);

        $this->read($query, ['follows.id', 'follows.follower_id', 'follows.author_id', 'follows.created_at'], function (object $row) use ($facts): void {
            $at = self::at($row->created_at) ?? CarbonImmutable::now();

            $facts->add((int) $row->follower_id, EngagementSignal::AuthorFollowed, EngagementSubject::user((int) $row->author_id), $at);
            $facts->add((int) $row->author_id, EngagementSignal::FollowerGained, EngagementSubject::user((int) $row->follower_id), $at);
        }, 'follows.id');
    }

    private function reports(BackfillWriter $facts): void
    {
        $this->read(Report::query()->where('status', ReportStatus::Resolved->value), ['id', 'reporter_id', 'resolved_at', 'updated_at'], function (object $row) use ($facts): void {
            $facts->add((int) $row->reporter_id, EngagementSignal::ReportUpheld, EngagementSubject::of('report', (int) $row->id), self::at($row->resolved_at ?? $row->updated_at) ?? CarbonImmutable::now());
        });
    }

    /** A member's games: started, and, played through, completed with its points — perfect when every scored round was right. */
    private function games(BackfillWriter $facts): void
    {
        $this->read(GameAttempt::query()->whereNotNull('user_id'), ['id', 'user_id', 'game_id', 'version_id', 'status', 'matches', 'score', 'started_at', 'completed_at', 'created_at'], function (object $row) use ($facts): void {
            $user = (int) $row->user_id;
            $subject = EngagementSubject::of('attempt', (int) $row->id);
            $game = [EngagementFilter::Game->value => (string) $row->game_id];

            $facts->add($user, EngagementSignal::GameStarted, $subject, self::at($row->started_at ?? $row->created_at) ?? CarbonImmutable::now(), null, $game);

            $completed = self::at($row->completed_at);

            if ($completed === null) {
                return;
            }

            $score = (int) $row->score;
            $facts->add($user, EngagementSignal::GameCompleted, $subject, $completed, $score, $game);
            $facts->add($user, EngagementSignal::GamePoints, $subject, $completed, $score, $game);
            $scored = $this->snapshot((int) $row->version_id)?->scoredRoundCount() ?? 0;

            if ($scored > 0 && (int) $row->matches === $scored) {
                $facts->add($user, EngagementSignal::GamePerfect, $subject, $completed, $score, $game);
            }
        });
    }

    /** Each round a member answered: its kind, and for a scored round whether it came out right. */
    private function rounds(BackfillWriter $facts): void
    {
        $query = GameAnswer::query()->join('game_attempts', 'game_attempts.id', '=', 'game_answers.attempt_id')->whereNotNull('game_attempts.user_id');

        $this->read($query, ['game_answers.id', 'game_answers.attempt_id', 'game_answers.round_index', 'game_answers.outcome', 'game_answers.answered_at', 'game_answers.created_at', 'game_attempts.user_id', 'game_attempts.game_id', 'game_attempts.version_id'], function (object $row) use ($facts): void {
            $filters = [EngagementFilter::Game->value => (string) $row->game_id];
            $mode = $this->snapshot((int) $row->version_id)?->round((int) $row->round_index)?->mode;

            if ($mode !== null) {
                $filters[EngagementFilter::RoundType->value] = $mode->value;
            }

            $outcome = self::value($row->outcome);

            if ($outcome !== GameAnswerOutcome::Neutral->value) {
                $filters[EngagementFilter::Outcome->value] = $outcome === GameAnswerOutcome::Correct->value ? 'right' : 'wrong';
            }

            $facts->add((int) $row->user_id, EngagementSignal::RoundAnswered, EngagementSubject::of('attempt', (int) $row->attempt_id, 'round', (int) $row->round_index), self::at($row->answered_at ?? $row->created_at) ?? CarbonImmutable::now(), null, $filters);
        }, 'game_answers.id');
    }

    /** A member's duels fought to their end, and a ladder completed with its last win. */
    private function duels(BackfillWriter $facts): void
    {
        $query = GameDuel::query()
            ->join('game_attempts', 'game_attempts.id', '=', 'game_duels.attempt_id')
            ->whereNotNull('game_attempts.user_id')
            ->whereIn('game_duels.status', [GameDuelStatus::Won->value, GameDuelStatus::Lost->value]);

        $this->read($query, ['game_duels.id', 'game_duels.attempt_id', 'game_duels.rung', 'game_duels.status', 'game_duels.completed_at', 'game_duels.updated_at', 'game_attempts.user_id', 'game_attempts.game_id', 'game_attempts.version_id'], function (object $row) use ($facts): void {
            $user = (int) $row->user_id;
            $game = [EngagementFilter::Game->value => (string) $row->game_id];
            $at = self::at($row->completed_at ?? $row->updated_at) ?? CarbonImmutable::now();
            $won = self::value($row->status) === GameDuelStatus::Won->value;

            $facts->add($user, $won ? EngagementSignal::DuelWon : EngagementSignal::DuelLost, EngagementSubject::of('duel', (int) $row->id), $at, null, $game);

            $rungs = count($this->snapshot((int) $row->version_id)->duel->rungs ?? []);

            if ($won && $rungs > 0 && (int) $row->rung === $rungs - 1) {
                $facts->add($user, EngagementSignal::DuelLadderCompleted, EngagementSubject::of('attempt', (int) $row->attempt_id), $at, null, $game);
            }
        }, 'game_duels.id');
    }

    /** The days Analytics counted a member coming back with an action: each an active day of their own. */
    private function days(BackfillWriter $facts): void
    {
        $this->read(UserActivityDay::query(), ['id', 'user_id', 'first_at'], function (object $row) use ($facts): void {
            $at = self::at($row->first_at);

            if ($at !== null) {
                $facts->add((int) $row->user_id, EngagementSignal::DayActive, EngagementSubject::theDay(), $at);
            }
        });
    }

    /** A member's post whose picture a published game version used, once a post and game. */
    private function pictures(BackfillWriter $facts): void
    {
        $query = GameVersionPost::query()
            ->join('game_versions', 'game_versions.id', '=', 'game_version_posts.version_id')
            ->join('posts', 'posts.id', '=', 'game_version_posts.post_id')
            ->whereNotNull('game_versions.published_at')
            ->orderBy('game_version_posts.version_id')
            ->orderBy('game_version_posts.post_id');

        // A table without an id of its own: read in pages of the version and the post.
        $query->select(['game_version_posts.post_id', 'game_versions.game_id', 'game_versions.published_at', 'posts.user_id'])
            ->chunk(self::CHUNK, function ($rows) use ($facts): void {
                foreach ($rows as $row) {
                    $postId = (int) $row->getAttribute('post_id');
                    $gameId = (int) $row->getAttribute('game_id');

                    $facts->add((int) $row->getAttribute('user_id'), EngagementSignal::MyPostInGame, EngagementSubject::of('post', $postId, 'game', $gameId), self::at($row->getAttribute('published_at')) ?? CarbonImmutable::now(), null, [EngagementFilter::Game->value => (string) $gameId]);
                }
            });
    }

    /** The members — no Persona, staff or deleted account — whose own facts the history gives. */
    /** @return Builder<User> */
    private function members(): Builder
    {
        return User::query()->where('role', UserRole::User->value)->whereNull('anonymized_at');
    }

    /**
     * Every row of a query in batches by its key, each handed on.
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     * @param  list<string>  $columns
     * @param  Closure(object): void  $each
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
