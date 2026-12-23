<?php

use App\Actions\Comments\AddCommentAction;
use App\Actions\Comments\DeleteCommentAction;
use App\Actions\Notifications\ReadNoticesAction;
use App\Actions\Notifications\TellOfReplyAction;
use App\Actions\Profile\AnonymizeUserAccountAction;
use App\Jobs\TellOfReplyJob;
use App\Livewire\Notifications\NotificationBell;
use App\Models\Comment;
use App\Models\Post;
use App\Models\User;
use App\Notifications\CommentRepliedNotification;
use App\Notifications\PostCommentedNotification;
use App\Queries\Notifications\BellNoticesQuery;
use App\Services\Notifications\LifecycleSafeDatabaseNotifier;
use App\Support\Notifications\NotificationMessage;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/*
 * Who is told of a comment and of a reply, and that whatever belongs together and is not read yet is one notice.
 */

/** @return array<int, string> what the member's bell says, the newest first */
function bellSays(User $member): array
{
    return $member->notifications()->reorder()->latest()->orderByDesc('id')->get()
        ->map(fn (DatabaseNotification $notice): string => NotificationMessage::for($notice))
        ->all();
}

function says(User $member, Post $post, string $body = 'Nice', ?Comment $under = null): Comment
{
    return app(AddCommentAction::class)->handle($member, $post, $body, $under);
}

beforeEach(function () {
    app()->setLocale('en');
    [$this->author, $this->ann, $this->bob, $this->cid] = collect(['Paula', 'Ann', 'Bob', 'Cid'])
        ->map(fn (string $name): User => User::factory()->create(['display_name' => $name]))->all();
    $this->post = Post::factory()->published()->for($this->author)->create();
});

it('keeps the comments on one post not read yet in one notice, naming the last and counting the others', function () {
    says($this->ann, $this->post);
    expect(bellSays($this->author))->toBe(['Ann commented on your post']);
    $id = $this->author->notifications()->sole()->id;

    // The same person again is still one person.
    says($this->ann, $this->post);
    expect(bellSays($this->author))->toBe(['Ann commented on your post']);

    $this->travel(5)->minutes();
    says($this->bob, $this->post);
    $last = says($this->cid, $this->post);

    $notice = $this->author->notifications()->sole();
    expect(bellSays($this->author))->toBe(['Cid and 2 others commented on your post'])
        // An open page still lists the notice by the id it had: it opens and marks this one.
        ->and($notice->id)->toBe($id)
        ->and($notice->created_at->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($notice->data['url'])->toBe(route('posts.show', $this->post).'#comment-'.$last->id);
});

it('starts a new notice once the one before is read, and one of its own for another post', function () {
    says($this->ann, $this->post);
    $this->author->unreadNotifications->markAsRead();
    $this->travel(1)->minutes();
    says($this->bob, $this->post);
    $this->travel(1)->minutes();
    says($this->ann, Post::factory()->published()->for($this->author)->create());

    expect(bellSays($this->author))->toBe(['Ann commented on your post', 'Bob commented on your post', 'Ann commented on your post'])
        ->and($this->author->unreadNotifications()->count())->toBe(2);
});

it('lets an open bell know that a notice it lists says more by now, whichever of the same second it is', function () {
    $stamp = fn (): string => BellNoticesQuery::stampOfAll(app(BellNoticesQuery::class)->newestUnread($this->author));
    $other = Post::factory()->published()->for($this->author)->create();
    says($this->ann, $this->post);
    says($this->ann, $other);
    $before = $stamp();

    // Of two written in one second, the one listed first is not always the one that changes.
    foreach ([$this->post, $other] as $post) {
        says($this->bob, $post);
        expect($stamp())->not->toBe($before);
        $before = $stamp();
    }

    expect(Livewire::actingAs($this->author)->test(NotificationBell::class)->assertSet('unread', 2)->html())
        ->toContain('data-newest="'.$stamp().'"');
});

it('finds the notice not read yet among many read ones of the same second', function () {
    says($this->ann, $this->post);
    $unread = $this->author->notifications()->sole();

    foreach (range(1, 12) as $n) {
        $read = $unread->replicate()->forceFill(['id' => sprintf('ffffffff-0000-4000-8000-%012d', $n), 'read_at' => now(), 'data' => [...$unread->data, 'comment_id' => 0]]);
        $read->save();
    }

    says($this->bob, $this->post);

    expect($this->author->unreadNotifications()->count())->toBe(1)
        ->and($this->author->unreadNotifications()->sole()->id)->toBe($unread->id);
});

it('reads a notice under the lock it is replaced under', function () {
    says($this->ann, $this->post);
    $asked = [];
    $around = DB::transactionLevel();
    // Each query, and how deep in transactions of the action's own it was asked: a commit in between lets the lock go.
    DB::listen(function (QueryExecuted $query) use (&$asked, $around): void {
        $asked[] = $query->sql.' #'.(DB::transactionLevel() - $around);
    });
    $commits = 0;
    Event::listen(TransactionCommitted::class, function () use (&$commits, &$asked): void {
        $asked[] = 'commit';
        $commits++;
    });

    app(ReadNoticesAction::class)->one($this->author, $this->author->notifications()->sole()->id);

    $locked = array_find_key($asked, fn (string $sql): bool => str_contains($sql, 'users') && str_ends_with($sql, 'for update #1'));
    $updated = array_find_key($asked, fn (string $sql): bool => str_starts_with($sql, 'update') && str_contains($sql, 'notifications') && str_ends_with($sql, '#1'));

    expect($locked)->not->toBeNull()
        ->and($updated)->toBeGreaterThan($locked)
        ->and(array_slice($asked, $locked, $updated - $locked))->not->toContain('commit')
        ->and($commits)->toBe(1)
        ->and($this->author->unreadNotifications()->count())->toBe(0);
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite locks no rows.');

it('tells the post\'s author of the comment itself when no queue takes the reply to their own', function () {
    $own = says($this->author, $this->post);
    config(['queue.default' => 'none']);

    says($this->ann, $this->post, 'An answer', $own);

    expect(bellSays($this->author))->toHaveCount(1)
        ->and($this->author->notifications()->sole()->type)->toBe(PostCommentedNotification::class);
});

it('tells the author of a comment that it was answered, its replies not read yet in one notice, each led to', function () {
    $comment = says($this->ann, $this->post);
    $reply = says($this->bob, $this->post, 'Really?', $comment);

    expect(bellSays($this->ann))->toBe(['Bob replied to your comment'])
        ->and($this->ann->notifications()->sole()->data['url'])->toBe(route('posts.show', $this->post).'#comment-'.$reply->id);

    says($this->cid, $this->post, 'Really.', $comment);
    expect(bellSays($this->ann))->toBe(['Cid and 1 other replied to your comment']);
});

it('tells everyone who replied before that the discussion goes on, in one notice, and nobody of their own reply', function () {
    $comment = says($this->ann, $this->post);
    says($this->bob, $this->post, 'One', $comment);
    says($this->cid, $this->post, 'Two', $comment);
    says($this->ann, $this->post, 'Three', $comment);

    expect(bellSays($this->bob))->toBe(['Ann replied in a discussion you joined'])
        ->and(bellSays($this->cid))->toBe(['Ann replied in a discussion you joined'])
        // Answering under their own comment, they are told of the others alone.
        ->and(bellSays($this->ann))->toBe(['Cid and 1 other replied to your comment']);
});

it('tells the post\'s author once of a reply: as an answer to their own comment, or as a comment on their post', function () {
    $own = says($this->author, $this->post);
    says($this->ann, $this->post, 'To the author', $own);
    expect(bellSays($this->author))->toBe(['Ann replied to your comment']);

    // One who replied before under another's comment, and owns the post.
    $this->author->notifications()->delete();
    $other = says($this->ann, $this->post);
    says($this->author, $this->post, 'Mine', $other);
    $this->author->notifications()->delete();
    says($this->bob, $this->post, 'And mine', $other);

    expect(bellSays($this->author))->toBe(['Bob commented on your post']);
});

it('tells nobody of a reply gone before they were told, nor on a post no longer published', function (Closure $gone) {
    Queue::fake([TellOfReplyJob::class]);
    $comment = says($this->ann, $this->post);
    $reply = says($this->bob, $this->post, 'Hm', $comment);
    $gone($this, $reply);

    app()->call([new TellOfReplyJob($reply->id), 'handle']);

    expect($this->ann->notifications()->count())->toBe(0);
    Queue::assertPushed(TellOfReplyJob::class, fn (TellOfReplyJob $job): bool => $job->commentId === $reply->id);
})->with([
    'deleted' => [fn ($test, Comment $reply) => app(DeleteCommentAction::class)->handle($test->bob, $reply)],
    'the comment it answers deleted' => [fn ($test, Comment $reply) => app(DeleteCommentAction::class)->handle($test->ann, $reply->parent)],
    'the post hidden' => [fn ($test) => Post::query()->whereKey($test->post->id)->update(['status' => 'hidden'])],
]);

it('tells nobody of the same reply twice, nor of an earlier one after a later one', function () {
    Queue::fake([TellOfReplyJob::class]);
    $comment = says($this->ann, $this->post);
    $first = says($this->bob, $this->post, 'First', $comment);
    $second = says($this->cid, $this->post, 'Second', $comment);
    $tell = fn (Comment $reply) => app(TellOfReplyAction::class)->handle($reply->fresh());

    $tell($second);
    $tell($second);
    $tell($first);

    expect(bellSays($this->ann))->toBe(['Cid replied to your comment'])
        ->and(bellSays($this->bob))->toBe(['Cid replied in a discussion you joined']);

    // Read meanwhile, and the job given out once more.
    $this->ann->unreadNotifications->markAsRead();
    $tell($second);
    expect($this->ann->notifications()->count())->toBe(1);
});

it('tells everyone else when one cannot be told, and fails for the queue to try again', function () {
    Queue::fake([TellOfReplyJob::class]);
    $comment = says($this->ann, $this->post);
    says($this->bob, $this->post, 'One', $comment);
    $reply = says($this->cid, $this->post, 'Two', $comment);
    $real = app(Dispatcher::class);

    app()->instance(Dispatcher::class, new class($real, $this->ann->id) implements Dispatcher
    {
        public function __construct(private readonly Dispatcher $real, private readonly int $refused) {}

        public function send($notifiables, $notification): void
        {
            throw_if($notifiables->id === $this->refused, new RuntimeException('Not written.'));
            $this->real->send($notifiables, $notification);
        }

        public function sendNow($notifiables, $notification, ?array $channels = null): void
        {
            $this->send($notifiables, $notification);
        }
    });

    expect(fn () => app(TellOfReplyAction::class)->handle($reply))->toThrow(RuntimeException::class, 'Not written.')
        ->and(bellSays($this->bob))->toBe(['Cid replied in a discussion you joined'])
        ->and($this->ann->notifications()->count())->toBe(0);

    app()->instance(Dispatcher::class, $real);
    app(TellOfReplyAction::class)->handle($reply);

    expect(bellSays($this->ann))->toBe(['Cid replied to your comment'])
        ->and($this->bob->notifications()->count())->toBe(1);
});

it('leads to the newest of two comments also when the older one is told of last', function (bool $read) {
    [$older, $newer] = [Comment::factory()->for($this->post)->for($this->ann)->create(), Comment::factory()->for($this->post)->for($this->bob)->create()];
    $tell = fn (Comment $comment): bool => app(LifecycleSafeDatabaseNotifier::class)->sendTogether(
        (int) $this->author->id, (int) $comment->user_id, PostCommentedNotification::together($this->post), (int) $comment->id,
        fn (User $actor, array $others): PostCommentedNotification => new PostCommentedNotification($this->post, $comment, $actor, $others),
    );

    $tell($newer);
    $read && $this->author->unreadNotifications->markAsRead();
    $tell($older);

    expect(bellSays($this->author))->toBe(['Bob commented on your post'])
        ->and($this->author->notifications()->sole()->data['comment_id'])->toBe($newer->id);
})->with(['not read yet' => [false], 'read by then' => [true]]);

it('names a deleted account in no notice', function () {
    $comment = says($this->ann, $this->post);
    says($this->bob, $this->post, 'Hello', $comment);
    app(AnonymizeUserAccountAction::class)->execute($this->bob);

    expect(DatabaseNotification::query()->whereIn('type', [PostCommentedNotification::class, CommentRepliedNotification::class])->get()
        ->filter(fn (DatabaseNotification $notice): bool => str_contains((string) json_encode($notice->data), 'Bob')))->toBeEmpty();
});

it('keeps the notice of the others when one of them deletes their account, who is no more than a number in it', function () {
    $comment = says($this->ann, $this->post);
    says($this->bob, $this->post, 'Hello', $comment);
    says($this->cid, $this->post, 'Hello too', $comment);
    app(AnonymizeUserAccountAction::class)->execute($this->bob);

    expect(bellSays($this->ann))->toBe(['Cid and 1 other replied to your comment'])
        ->and(json_encode($this->ann->notifications()->sole()->data))->not->toContain('Bob')->not->toContain($this->bob->username);
});
