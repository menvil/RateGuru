<?php

use App\Actions\Auth\LinkSocialAccountAction;
use App\Actions\Follows\FollowAuthorAction;
use App\Actions\Follows\UnfollowAuthorAction;
use App\Actions\Moderation\ApprovePostAction;
use App\Actions\Posts\SavePostAction;
use App\Actions\Posts\UnsavePostAction;
use App\Actions\Reports\ResolveReportAction;
use App\Actions\Votes\CountWaitingVotesAction;
use App\Data\Auth\SocialIdentity;
use App\Enums\CommentStatus;
use App\Enums\EngagementSignal;
use App\Enums\ReportStatus;
use App\Enums\SocialProvider;
use App\Enums\VoteType;
use App\Livewire\Comments\CommentForm;
use App\Livewire\Comments\CommentsSection;
use App\Livewire\Comments\CommentVoting;
use App\Livewire\Posts\PostVoting;
use App\Livewire\Voting\RatingVoting;
use App\Models\Category;
use App\Models\Comment;
use App\Models\EngagementFact;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\Report;
use App\Models\User;
use App\Support\Votes\WaitingVoter;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Livewire\Livewire;

/*
 * What the site's own actions record for Engagement (docs/architecture/engagement.md,
 * "What the site records"): each thing a member does gives its facts once —
 * undoing it and doing it again gives no second — the author of what it was
 * about is recognised, and the member's day is active. Nothing comes of what
 * a Persona or staff does, nor of a member's own posts and comments.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));
});

/** @return list<string> the signals a person has facts of, sorted */
function factsOf(User $user): array
{
    return EngagementFact::query()->where('user_id', $user->id)->orderBy('signal')->pluck('signal')->map(fn (EngagementSignal $signal): string => $signal->value)->all();
}

it('records a member vote on a post, the author recognised, and the day active, once however often it is taken back and cast again', function () {
    $voter = User::factory()->create();
    $author = User::factory()->create();
    $category = Category::factory()->create();
    $post = Post::factory()->published()->for($author)->create(['category_id' => $category->id]);

    $voting = Livewire::actingAs($voter)->test(PostVoting::class, ['postId' => $post->id]);
    $voting->call('vote', 'up');
    $voting->call('vote', 'up');
    $voting->call('vote', 'down'); // takes it back
    $voting->call('vote', 'down');

    expect(factsOf($voter))->toBe(['day.active', 'vote.cast'])
        ->and(factsOf($author))->toBe(['my_post.voted'])
        ->and(EngagementFact::query()->where('signal', 'vote.cast')->sole()->filters)->toBe(['category' => (string) $category->id]);
});

it('records a first answer to a rating question once, however often it is changed', function () {
    $member = User::factory()->create();
    $group = RatingGroup::factory()->create(['key' => 'type']);
    [$first, $second] = [RatingOption::factory()->for($group, 'group')->create(), RatingOption::factory()->for($group, 'group')->create()];
    $post = Post::factory()->published()->create();

    Livewire::actingAs($member)->test(RatingVoting::class, ['post' => $post, 'groupKey' => 'type'])->call('vote', $first->id);
    Livewire::actingAs($member)->test(RatingVoting::class, ['post' => $post, 'groupKey' => 'type'])->call('vote', $second->id);

    expect(factsOf($member))->toBe(['day.active', 'rating.answered'])
        ->and(EngagementFact::query()->where('signal', 'rating.answered')->sole()->subject)->toBe("post:{$post->id}:question:{$group->id}");
});

it('dates a waiting vote, counted once the account may vote, when it was cast', function () {
    turnGuestVotesOn();
    $member = User::factory()->create();
    $post = Post::factory()->published()->create();
    makeWaitingVote(WaitingVoter::ownerOfAccount($member->id), $post, ['user_id' => $member->id, 'updated_at' => '2026-12-08 21:00:00']);

    app(CountWaitingVotesAction::class)->handle($member);

    expect(EngagementFact::query()->where('signal', 'vote.cast')->sole()->occurred_at->toDateTimeString())->toBe('2026-12-08 21:00:00');
});

it('records a reply and recognises the author of the comment replied to, but not a reply to oneself', function () {
    $post = Post::factory()->published()->create();
    $author = User::factory()->create();
    $replier = User::factory()->create();
    $comment = Comment::factory()->for($post)->for($author)->create(['status' => CommentStatus::Visible]);

    Livewire::actingAs($replier)->test(CommentsSection::class, ['postId' => $post->id])
        ->call('startReply', $comment->id)->set('replyBody', 'A reply')->call('submitReply')->assertHasNoErrors();
    Livewire::actingAs($author)->test(CommentsSection::class, ['postId' => $post->id])
        ->call('startReply', $comment->id)->set('replyBody', 'My own reply')->call('submitReply')->assertHasNoErrors();

    expect(factsOf($replier))->toBe(['comment.replied', 'day.active'])
        ->and(factsOf($author))->toBe(['comment.replied', 'day.active', 'my_comment.replied']);
});

it('counts a top-level comment as an active day alone: the comment counts once it has stayed up', function () {
    $member = User::factory()->create();
    $post = Post::factory()->published()->create();

    Livewire::actingAs($member)->test(CommentForm::class, ['postId' => $post->id])->set('body', 'A comment')->call('submit')->assertHasNoErrors();

    expect(factsOf($member))->toBe(['day.active']);
});

it('recognises the author of a comment upvoted, once a voter however often it is turned', function () {
    $author = User::factory()->create();
    $voter = User::factory()->create();
    $comment = Comment::factory()->for(Post::factory()->published())->for($author)->create(['status' => CommentStatus::Visible]);

    $voting = Livewire::actingAs($voter)->test(CommentVoting::class, ['commentId' => $comment->id]);
    $voting->call('vote', VoteType::Up->value);
    $voting->call('vote', VoteType::Down->value);
    $voting->call('vote', VoteType::Up->value);

    expect(factsOf($author))->toBe(['my_comment.upvoted'])
        ->and(factsOf($voter))->toBe([]);
});

it('records a post going live for its author, once, and nothing for a Persona post', function () {
    $moderator = User::factory()->moderator()->create();
    $author = User::factory()->create();
    $post = Post::factory()->pending()->for($author)->create(['published_at' => null]);
    $persona = User::factory()->persona()->create();
    $personaPost = Post::factory()->pending()->for($persona)->create(['published_at' => null]);

    app(ApprovePostAction::class)->handle($moderator, $post);
    app(ApprovePostAction::class)->handle($moderator, $personaPost);

    expect(factsOf($author))->toBe(['post.published'])
        ->and(factsOf($persona))->toBe([])
        ->and(factsOf($moderator))->toBe([]);
});

it('records a post saved once, however often it is unsaved and saved again', function () {
    ProjectSettings::factory()->create(['feature_flags' => ['show_saved_posts' => true]]);
    $member = User::factory()->create();
    $post = Post::factory()->published()->create();

    app(SavePostAction::class)->handle($member, $post);
    app(UnsavePostAction::class)->handle($member, $post);
    app(SavePostAction::class)->handle($member, $post);

    expect(factsOf($member))->toBe(['post.saved']);
});

it('records a follow for the follower and a new follower for the author, once however often it is undone', function () {
    $follower = User::factory()->create();
    $author = User::factory()->create();

    app(FollowAuthorAction::class)->handle($follower, $author);
    app(UnfollowAuthorAction::class)->handle($follower, $author);
    app(FollowAuthorAction::class)->handle($follower, $author);

    expect(factsOf($follower))->toBe(['author.followed'])
        ->and(factsOf($author))->toBe(['follower.gained']);
});

it('records a report upheld for the member who sent it, and nothing for one dismissed', function () {
    $reporter = User::factory()->create();
    $report = Report::factory()->create(['reporter_id' => $reporter->id, 'status' => ReportStatus::Open, 'resolved_by' => null, 'resolved_at' => null]);

    app(ResolveReportAction::class)->handle(User::factory()->moderator()->create(), $report, 'Handled.');

    expect(factsOf($reporter))->toBe(['report.upheld'])
        ->and(EngagementFact::query()->sole()->subject)->toBe("report:{$report->id}");
});

it('records signing up, and an address confirmed once', function () {
    $member = User::factory()->unverified()->create();

    event(new Registered($member));
    $member->forceFill(['email_verified_at' => now()])->save();
    event(new Verified($member));
    event(new Verified($member));

    expect(factsOf($member))->toBe(['account.email_confirmed', 'account.registered']);
});

it('records an account made with Google as signed up, confirmed and linked at once', function () {
    $member = User::factory()->create();
    $member->socialAccounts()->create(['provider' => SocialProvider::Google, 'provider_user_id' => 'g-1', 'provider_email' => $member->email, 'provider_email_verified' => true]);

    event(new Registered($member));

    expect(factsOf($member))->toBe(['account.email_confirmed', 'account.registered', 'account.social_linked'])
        ->and(EngagementFact::query()->where('signal', 'account.social_linked')->sole()->subject)->toBe('provider:google');
});

it('records a provider linked later, once a provider', function () {
    $member = User::factory()->create();

    app(LinkSocialAccountAction::class)->execute($member, new SocialIdentity(SocialProvider::Google, 'g-2', (string) $member->email, 'Member', null, true));

    expect(factsOf($member))->toBe(['account.social_linked']);
});

it('records nothing for what staff do on the site', function () {
    $moderator = User::factory()->moderator()->create();
    $author = User::factory()->create();
    $post = Post::factory()->published()->for($author)->create();

    Livewire::actingAs($moderator)->test(PostVoting::class, ['postId' => $post->id])->call('vote', 'up');
    app(FollowAuthorAction::class)->handle($moderator, $author);

    expect(EngagementFact::query()->exists())->toBeFalse();
});
