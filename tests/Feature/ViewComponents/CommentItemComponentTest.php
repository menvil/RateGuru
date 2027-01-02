<?php

use App\Enums\CommentStatus;
use App\Models\Comment;
use App\Models\User;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Storage;

it('renders report button in comment item for persisted comment', function () {
    $user = User::factory()->create();
    $comment = Comment::factory()->create([
        'status' => CommentStatus::Visible,
    ]);

    $this->actingAs($user);

    $html = Blade::render('<x-comments.comment-item :comment="$comment" />', [
        'comment' => $comment,
    ]);

    expect($html)
        ->toContain('data-testid="comment-report"')
        ->toContain('Report');
});

it('offers no report button to an account whose sanction took reporting away, nor on one\'s own comment', function (Closure $viewer) {
    $comment = Comment::factory()->create(['status' => CommentStatus::Visible]);

    $this->actingAs($viewer($comment));

    expect(Blade::render('<x-comments.comment-item :comment="$comment" />', ['comment' => $comment]))
        ->not->toContain('data-testid="comment-report"');
})->with([
    'limited' => [fn (Comment $comment) => User::factory()->limited()->create()],
    'banned' => [fn (Comment $comment) => User::factory()->banned()->create()],
    'shadowbanned' => [fn (Comment $comment) => User::factory()->shadowbanned()->create()],
    'its author' => [fn (Comment $comment) => $comment->user],
]);

it('resolves comment author avatar via the resolved avatar accessor', function () {
    Storage::fake('public');

    $author = User::factory()->withAvatar(path: 'avatars/comment-author.jpg')->create();
    $comment = Comment::factory()->for($author, 'user')->create([
        'status' => CommentStatus::Visible,
    ]);

    $html = Blade::render('<x-comments.comment-item :comment="$comment" />', [
        'comment' => $comment,
    ]);

    expect($html)->toContain('avatars/comment-author.jpg');
});

it('renders comment actions menu in the comment header', function () {
    $user = User::factory()->create();
    $comment = Comment::factory()->create([
        'status' => CommentStatus::Visible,
    ]);

    $this->actingAs($user);

    $html = Blade::render('<x-comments.comment-item :comment="$comment" />', [
        'comment' => $comment,
    ]);

    expect($html)
        ->toContain('items-start justify-between')
        ->toContain('aria-label="Comment actions"')
        ->toContain('absolute inset-e-0 top-full')
        ->toContain('py-1.5');
});

it('keeps comment actions out of the reply and vote row', function () {
    $user = User::factory()->create();
    $comment = Comment::factory()->create([
        'status' => CommentStatus::Visible,
    ]);

    $this->actingAs($user);

    $html = Blade::render('<x-comments.comment-item :comment="$comment" />', [
        'comment' => $comment,
    ]);

    $commentVotingPosition = strpos($html, 'comment-voting');

    expect($commentVotingPosition)->not->toBeFalse();

    $actionsRow = substr($html, $commentVotingPosition);

    expect($actionsRow)->not->toContain('aria-label="Comment actions"');
});

it('names the comment on its vote buttons, and draws its score, for a saved comment', function () {
    $comment = Comment::factory()->create([
        'status' => CommentStatus::Visible,
        'upvotes_count' => 5,
        'downvotes_count' => 2,
    ]);

    $html = Blade::render('<x-comments.comment-item :comment="$comment" />', [
        'comment' => $comment,
    ]);

    expect($html)->toContain('data-comment-voting="'.$comment->id.'"')
        ->toMatch('/data-comment-voting.*value="up".*font-semibold[^>]*>\s*3\s*<.*value="down"/s');
});

it('does not break comment item report button for unsaved comment preview', function () {
    $this->actingAs(User::factory()->create());

    $comment = Comment::factory()->make(['body' => 'Preview']);

    $html = Blade::render('<x-comments.comment-item :comment="$comment" />', [
        'comment' => $comment,
    ]);

    expect($html)
        ->toContain('Preview')
        // Its vote buttons are drawn, for no comment to send a vote to.
        ->toMatch('/data-testid="comment-voting".*value="up".*value="down"/s')
        ->not->toContain('data-comment-voting')
        ->not->toContain('data-testid="comment-report"');
});

it('keeps comment action flags in the component class', function () {
    $view = file_get_contents(resource_path('views/components/comments/comment-item.blade.php'));

    expect($view)
        ->not->toContain('$canReport =')
        ->not->toContain('$hasMenuActions =')
        ->not->toContain('auth()->id()');
});

it('renders comment item component with body', function () {
    $comment = Comment::factory()->make([
        'body' => 'Looks delicious.',
    ]);

    $html = Blade::render('<x-comments.comment-item :comment="$comment" />', [
        'comment' => $comment,
    ]);

    expect($html)
        ->toContain('data-testid="comment-item"')
        ->toContain('Looks delicious.');
});

it('names the comment\'s author by the name they show, their profile a link away', function () {
    $user = User::factory()->make([
        'name' => 'Ivan',
        'username' => 'ivan',
    ]);

    $comment = Comment::factory()->make(['body' => 'Nice.']);
    $comment->setRelation('user', $user);

    $html = Blade::render('<x-comments.comment-item :comment="$comment" />', [
        'comment' => $comment,
    ]);

    expect($html)
        ->toContain('<bdi>Ivan</bdi>')
        ->toContain('href="'.route('profile.show', 'ivan').'"')
        ->not->toContain('@ivan');
});

it('does not break when user relation is missing', function () {
    $comment = Comment::factory()->make(['body' => 'Orphan comment']);
    $comment->setRelation('user', null);

    $html = Blade::render('<x-comments.comment-item :comment="$comment" />', [
        'comment' => $comment,
    ]);

    expect($html)
        ->toContain('Orphan comment')
        ->toContain('Unknown user');
});

it('renders escaped comment body', function () {
    $comment = Comment::factory()->make([
        'body' => '<script>alert("x")</script> Nice.',
    ]);

    $html = Blade::render('<x-comments.comment-item :comment="$comment" />', [
        'comment' => $comment,
    ]);

    expect($html)
        ->toContain('&lt;script&gt;')
        ->not->toContain('<script>alert');
});

it('renders comment timestamp', function () {
    $comment = Comment::factory()->make([
        'body' => 'Timed.',
        'created_at' => now()->subMinutes(5),
    ]);

    $html = Blade::render('<x-comments.comment-item :comment="$comment" />', [
        'comment' => $comment,
    ]);

    expect($html)
        ->toContain('<time')
        ->toContain('datetime=');
});

it('does not break when created_at is missing', function () {
    $comment = Comment::factory()->make(['body' => 'No timestamp']);
    $comment->created_at = null;

    $html = Blade::render('<x-comments.comment-item :comment="$comment" />', [
        'comment' => $comment,
    ]);

    expect($html)
        ->toContain('No timestamp')
        ->not->toContain('<time');
});
