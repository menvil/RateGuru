<?php

use App\Actions\Moderation\RejectPostAction;
use App\Enums\ModerationActionType;
use App\Enums\PostStatus;
use App\Exceptions\Moderation\CannotModeratePostException;
use App\Models\Post;
use App\Models\User;
use App\Support\Notifications\NotificationMessage;
use Illuminate\Contracts\Notifications\Dispatcher;

it('allows moderator to reject pending post', function () {
    $moderator = User::factory()->moderator()->create();
    $post = Post::factory()->pending()->create();

    app(RejectPostAction::class)->handle(
        moderator: $moderator,
        post: $post,
        reason: 'Image does not match rules.'
    );

    expect($post->fresh()->status)->toBe(PostStatus::Rejected);
});

it('allows admin to reject pending post', function () {
    $admin = User::factory()->admin()->create();
    $post = Post::factory()->pending()->create();

    app(RejectPostAction::class)->handle($admin, $post);

    expect($post->fresh()->status)->toBe(PostStatus::Rejected);
});

it('does not allow normal user to reject pending post', function () {
    $user = User::factory()->create();
    $post = Post::factory()->pending()->create();

    app(RejectPostAction::class)->handle($user, $post);
})->throws(CannotModeratePostException::class);

it('does not reject non pending post', function () {
    $moderator = User::factory()->moderator()->create();
    $post = Post::factory()->published()->create();

    app(RejectPostAction::class)->handle($moderator, $post);
})->throws(CannotModeratePostException::class);

it('writes moderation log when rejecting post', function () {
    $moderator = User::factory()->moderator()->create();
    $post = Post::factory()->pending()->create();

    app(RejectPostAction::class)->handle($moderator, $post, 'Bad image.');

    $this->assertDatabaseHas('moderation_logs', [
        'moderator_id' => $moderator->id,
        'action' => ModerationActionType::RejectPost->value,
        'target_type' => Post::class,
        'target_id' => $post->id,
    ]);
});

it('does not write moderation log when normal user fails to reject', function () {
    $user = User::factory()->create();
    $post = Post::factory()->pending()->create();

    try {
        app(RejectPostAction::class)->handle($user, $post);
        $this->fail('Expected CannotModeratePostException.');
    } catch (CannotModeratePostException $e) {
    }

    $this->assertDatabaseCount('moderation_logs', 0);
});

it('tells the author that their post was not let through, without the note among the staff', function () {
    app()->setLocale('en');
    $author = User::factory()->create();
    $post = Post::factory()->pending()->for($author)->create(['title' => 'Blurry cat']);

    app(RejectPostAction::class)->handle(User::factory()->moderator()->create(), $post, 'Looks like spam to me.');

    $notice = $author->notifications()->sole();

    expect(NotificationMessage::for($notice))->toBe('Your post “Blurry cat” was not approved')
        ->and($notice->data['url'])->toBe('#')
        ->and(json_encode($notice->data))->not->toContain('spam');
});

it('tells nobody of their own post they rejected themselves', function () {
    $moderator = User::factory()->moderator()->create();

    app(RejectPostAction::class)->handle($moderator, Post::factory()->pending()->for($moderator)->create());

    expect($moderator->notifications()->count())->toBe(0);
});

it('rejects the post also when its author cannot be told', function () {
    app()->instance(Dispatcher::class, new class implements Dispatcher
    {
        public function send($notifiables, $notification): void
        {
            throw new RuntimeException('Not written.');
        }

        public function sendNow($notifiables, $notification, ?array $channels = null): void
        {
            throw new RuntimeException('Not written.');
        }
    });
    $post = Post::factory()->pending()->create();

    app(RejectPostAction::class)->handle(User::factory()->moderator()->create(), $post);

    expect($post->fresh()->status)->toBe(PostStatus::Rejected);
});
