<?php

use App\Actions\Auth\LinkSocialAccountAction;
use App\Actions\Follows\FollowAuthorAction;
use App\Actions\Follows\UnfollowAuthorAction;
use App\Actions\Moderation\ApprovePostAction;
use App\Actions\Moderation\RestorePostAction;
use App\Actions\Posts\SavePostAction;
use App\Actions\Posts\UnsavePostAction;
use App\Actions\Reports\ReopenReportAction;
use App\Actions\Reports\ResolveReportAction;
use App\Actions\Votes\CountWaitingVotesAction;
use App\Actions\Votes\VoteCommentAction;
use App\Data\Auth\SocialIdentity;
use App\Enums\CommentStatus;
use App\Enums\PostStatus;
use App\Enums\ReportStatus;
use App\Enums\SocialProvider;
use App\Enums\VoteType;
use App\Livewire\Comments\CommentForm;
use App\Livewire\Comments\CommentsSection;
use App\Livewire\Posts\PostVoting;
use App\Livewire\Voting\RatingVoting;
use App\Models\Category;
use App\Models\Comment;
use App\Models\CommentVote;
use App\Models\EngagementFact;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\Report;
use App\Models\User;
use App\Support\Auth\RecordMemberPlaceOnSignIn;
use App\Support\Engagement\RecordAccountFactsOnSignUp;
use App\Support\Engagement\SiteFacts;
use App\Support\Votes\CountWaitingVotesOnSignIn;
use App\Support\Votes\WaitingVoter;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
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

    // A vote counts for the voter's streak too.
    expect(engagementSignalsOf($voter))->toBe(['day.active', 'streak.day', 'vote.cast'])
        ->and(engagementSignalsOf($author))->toBe(['my_post.voted'])
        ->and(EngagementFact::query()->where('signal', 'vote.cast')->sole()->filters)->toBe(['category' => (string) $category->id]);
});

it('records a first answer to a rating question once, however often it is changed', function () {
    $member = User::factory()->create();
    $group = RatingGroup::factory()->create(['key' => 'type']);
    [$first, $second] = [RatingOption::factory()->for($group, 'group')->create(), RatingOption::factory()->for($group, 'group')->create()];
    $post = Post::factory()->published()->create();

    Livewire::actingAs($member)->test(RatingVoting::class, ['post' => $post, 'groupKey' => 'type'])->call('vote', $first->id);
    Livewire::actingAs($member)->test(RatingVoting::class, ['post' => $post, 'groupKey' => 'type'])->call('vote', $second->id);

    expect(engagementSignalsOf($member))->toBe(['day.active', 'rating.answered', 'streak.day'])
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

    // A comment posted, the reply, and a day of each one's streak.
    expect(engagementSignalsOf($replier))->toBe(['comment.posted', 'comment.replied', 'day.active', 'streak.day'])
        ->and(engagementSignalsOf($author))->toBe(['comment.posted', 'day.active', 'my_comment.replied', 'streak.day']);
});

it('counts a back-and-forth once each way: one reply fact a comment replied to, one recognition a replier', function () {
    $post = Post::factory()->published()->create();
    $author = User::factory()->create();
    $replier = User::factory()->create();
    $comment = Comment::factory()->for($post)->for($author)->create(['status' => CommentStatus::Visible]);

    foreach (['One', 'Two', 'Three'] as $body) {
        Livewire::actingAs($replier)->test(CommentsSection::class, ['postId' => $post->id])
            ->call('startReply', $comment->id)->set('replyBody', $body)->call('submitReply')->assertHasNoErrors();
    }

    expect(EngagementFact::query()->where('signal', 'comment.replied')->count())->toBe(1)
        ->and(EngagementFact::query()->where('signal', 'my_comment.replied')->sole()->subject)->toBe("comment:{$comment->id}:user:{$replier->id}");
});

it('counts a top-level comment as posted and an active day: kept, it counts once it has stayed up', function () {
    $member = User::factory()->create();
    $post = Post::factory()->published()->create();

    Livewire::actingAs($member)->test(CommentForm::class, ['postId' => $post->id])->set('body', 'A comment')->call('submit')->assertHasNoErrors();

    expect(engagementSignalsOf($member))->toBe(['comment.posted', 'day.active', 'streak.day']);
});

it('recognises the author of a comment upvoted, once a voter however often it is turned', function () {
    $author = User::factory()->create();
    $voter = User::factory()->create();
    $comment = Comment::factory()->for(Post::factory()->published())->for($author)->create(['status' => CommentStatus::Visible]);

    $section = Livewire::actingAs($voter)->test(CommentsSection::class, ['postId' => $comment->post_id]);
    $section->call('voteOnComment', $comment->id, VoteType::Up->value);
    $section->call('voteOnComment', $comment->id, VoteType::Down->value);
    $section->call('voteOnComment', $comment->id, VoteType::Up->value);

    expect(engagementSignalsOf($author))->toBe(['my_comment.upvoted'])
        ->and(engagementSignalsOf($voter))->toBe([]);
});

it('recognises an upvote only where the write leaves one: an upvote taken back by a second press is none', function () {
    $author = User::factory()->create();
    $voter = User::factory()->create();
    $comment = Comment::factory()->for(Post::factory()->published())->for($author)->create(['status' => CommentStatus::Visible]);
    // Pressed twice before either request read the other's vote: the second takes the first back.
    CommentVote::query()->create(['user_id' => $voter->id, 'comment_id' => $comment->id, 'type' => VoteType::Up]);

    app(VoteCommentAction::class)->handle($voter, $comment, VoteType::Up);

    expect(engagementSignalsOf($author))->toBe([]);
});

it('records a post going live for its author, once, and nothing for a Persona post', function () {
    $moderator = User::factory()->moderator()->create();
    $author = User::factory()->create();
    $post = Post::factory()->pending()->for($author)->create(['published_at' => null]);
    $persona = User::factory()->persona()->create();
    $personaPost = Post::factory()->pending()->for($persona)->create(['published_at' => null]);

    app(ApprovePostAction::class)->handle($moderator, $post);
    app(ApprovePostAction::class)->handle($moderator, $personaPost);

    expect(engagementSignalsOf($author))->toBe(['post.published'])
        ->and(engagementSignalsOf($persona))->toBe([])
        ->and(engagementSignalsOf($moderator))->toBe([]);
});

it('records a post saved once, however often it is unsaved and saved again', function () {
    ProjectSettings::factory()->create(['feature_flags' => ['show_saved_posts' => true]]);
    $member = User::factory()->create();
    $post = Post::factory()->published()->create();

    app(SavePostAction::class)->handle($member, $post);
    app(UnsavePostAction::class)->handle($member, $post);
    app(SavePostAction::class)->handle($member, $post);

    expect(engagementSignalsOf($member))->toBe(['post.saved']);
});

it('records a follow for the follower and a new follower for the author, once however often it is undone', function () {
    $follower = User::factory()->create();
    $author = User::factory()->create();

    app(FollowAuthorAction::class)->handle($follower, $author);
    app(UnfollowAuthorAction::class)->handle($follower, $author);
    app(FollowAuthorAction::class)->handle($follower, $author);

    expect(engagementSignalsOf($follower))->toBe(['author.followed'])
        ->and(engagementSignalsOf($author))->toBe(['follower.gained']);
});

it('records a report resolved, reopened and resolved again in one transaction by its last decision', function () {
    $reporter = User::factory()->create();
    $moderator = User::factory()->moderator()->create();
    $report = Report::factory()->create(['reporter_id' => $reporter->id, 'status' => ReportStatus::Open, 'resolved_by' => null, 'resolved_at' => null]);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:00'));

    DB::transaction(function () use ($moderator, $report): void {
        app(ResolveReportAction::class)->handle($moderator, $report, 'Handled.');
        app(ReopenReportAction::class)->handle($moderator, $report->fresh());
        $this->travelTo(CarbonImmutable::parse('2026-12-10 15:00:00'));
        app(ResolveReportAction::class)->handle($moderator, $report->fresh(), 'Handled again.');
    });

    expect(EngagementFact::query()->sole()->occurred_at->utc()->format('H:i'))->toBe('15:00');
});

it('records no day for a visit of an account whose facts are not kept, so a member’s later visit is', function () {
    $moderator = User::factory()->moderator()->create();

    expect(app(SiteFacts::class)->siteOpened($moderator, CarbonImmutable::now()))->toBeFalse()
        ->and(app(SiteFacts::class)->siteOpened(User::factory()->create(), CarbonImmutable::now()))->toBeTrue();
});

it('records a report upheld for the member who sent it, and takes it back with the decision', function () {
    $reporter = User::factory()->create();
    $moderator = User::factory()->moderator()->create();
    $report = Report::factory()->create(['reporter_id' => $reporter->id, 'status' => ReportStatus::Open, 'resolved_by' => null, 'resolved_at' => null]);

    app(ResolveReportAction::class)->handle($moderator, $report, 'Handled.');

    expect(engagementSignalsOf($reporter))->toBe(['report.upheld'])
        ->and(EngagementFact::query()->sole()->subject)->toBe("report:{$report->id}");

    // Resolved by mistake and undone, the report is open again: no longer upheld.
    app(ReopenReportAction::class)->handle($moderator, $report->fresh());

    expect(engagementSignalsOf($reporter))->toBe([]);
});

it('writes no upheld fact for a report reopened before its fact came to be written', function () {
    $reporter = User::factory()->create();
    $moderator = User::factory()->moderator()->create();
    $report = Report::factory()->create(['reporter_id' => $reporter->id, 'status' => ReportStatus::Open, 'resolved_by' => null, 'resolved_at' => null]);

    // Resolved, reopened by another moderator, and only then the resolving request gets to its fact.
    DB::transaction(function () use ($moderator, $report): void {
        app(ResolveReportAction::class)->handle($moderator, $report, 'Handled.');
        Report::query()->whereKey($report->id)->update(['status' => ReportStatus::Open->value, 'resolved_by' => null, 'resolved_at' => null]);
    });

    expect(engagementSignalsOf($reporter))->toBe([]);
});

it('records a post restored to the feed for its author, once a post', function () {
    $moderator = User::factory()->moderator()->create();
    $author = User::factory()->create();
    $post = Post::factory()->for($author)->create(['status' => PostStatus::Hidden, 'published_at' => null]);

    app(RestorePostAction::class)->handle($moderator, $post);

    expect(engagementSignalsOf($author))->toBe(['post.published']);
});

it('records signing up, and an address confirmed once', function () {
    $member = User::factory()->unverified()->create();

    event(new Registered($member));
    $member->forceFill(['email_verified_at' => now()])->save();
    event(new Verified($member));
    event(new Verified($member));

    expect(engagementSignalsOf($member))->toBe(['account.email_confirmed', 'account.registered']);
});

it('records a sign-up through the form, the new account read again for its role', function () {
    $this->post('/register', screenedSignUp())->assertRedirect();

    $member = User::query()->where('email', 'new@example.com')->sole();

    expect(engagementSignalsOf($member))->toContain('account.registered');
});

it('records an account made with Google as signed up, confirmed and linked at once', function () {
    $member = User::factory()->create();
    $member->socialAccounts()->create(['provider' => SocialProvider::Google, 'provider_user_id' => 'g-1', 'provider_email' => $member->email, 'provider_email_verified' => true]);

    event(new Registered($member));

    expect(engagementSignalsOf($member))->toBe(['account.email_confirmed', 'account.registered', 'account.social_linked'])
        ->and(EngagementFact::query()->where('signal', 'account.social_linked')->sole()->subject)->toBe('provider:google');
});

it('records a provider linked later, once a provider', function () {
    $member = User::factory()->create();

    app(LinkSocialAccountAction::class)->execute($member, new SocialIdentity(SocialProvider::Google, 'g-2', (string) $member->email, 'Member', null, true));

    expect(engagementSignalsOf($member))->toBe(['account.social_linked']);
});

it('records a provider linked even when its notice cannot be sent', function () {
    $member = User::factory()->create();
    Notification::shouldReceive('send')->andThrow(new RuntimeException('Mail is away.'));

    try {
        app(LinkSocialAccountAction::class)->execute($member, new SocialIdentity(SocialProvider::Google, 'g-3', (string) $member->email, 'Member', null, true));
    } catch (RuntimeException) {
    }

    expect(engagementSignalsOf($member))->toBe(['account.social_linked']);
});

it('records nothing for what staff do on the site', function () {
    $moderator = User::factory()->moderator()->create();
    $author = User::factory()->create();
    $post = Post::factory()->published()->for($author)->create();

    Livewire::actingAs($moderator)->test(PostVoting::class, ['postId' => $post->id])->call('vote', 'up');
    app(FollowAuthorAction::class)->handle($moderator, $author);

    expect(EngagementFact::query()->exists())->toBeFalse();
});

it('dates the active day on the zone of the account as the fact is written, not as a screen last read it', function () {
    $member = User::factory()->create();
    $stale = User::query()->findOrFail($member->id);
    // Set by the browser in another request after this one read the account.
    $member->forceFill(['timezone' => 'America/Los_Angeles'])->save();

    app(SiteFacts::class)->activeDay($stale, CarbonImmutable::parse('2026-12-10 03:00:00'));

    $fact = EngagementFact::query()->sole();

    expect($fact->local_day)->toBe('2026-12-09')
        ->and($fact->subject)->toBe('day:2026-12-09');
});

it('records the active day of the zone the account has now, though a stale copy already has another day', function () {
    $member = User::factory()->create();
    $stale = User::query()->findOrFail($member->id);
    // December 10 is there already, in UTC.
    app(SiteFacts::class)->activeDay($stale, CarbonImmutable::parse('2026-12-10 01:00:00'));
    $member->forceFill(['timezone' => 'America/Los_Angeles'])->save();

    app(SiteFacts::class)->activeDay($stale, CarbonImmutable::parse('2026-12-10 03:00:00'));

    expect(EngagementFact::query()->orderBy('subject')->pluck('subject')->all())->toBe(['day:2026-12-09', 'day:2026-12-10']);
});

it('records where the account is before anything is dated for Engagement at sign-in', function () {
    $order = collect(Event::getRawListeners()[Registered::class])->filter(fn (mixed $listener): bool => is_string($listener))->values();

    expect($order->search(RecordMemberPlaceOnSignIn::class))
        ->toBeLessThan($order->search(CountWaitingVotesOnSignIn::class))
        ->toBeLessThan($order->search(RecordAccountFactsOnSignUp::class));
});
