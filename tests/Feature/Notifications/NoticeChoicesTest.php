<?php

use App\Actions\Comments\AddCommentAction;
use App\Actions\Profile\AnonymizeUserAccountAction;
use App\Actions\Users\SetNoticeChoiceAction;
use App\Enums\NoticeKind;
use App\Enums\UserStatus;
use App\Livewire\Notifications\NoticeChoices;
use App\Models\EngagementChallengeEntry;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Notifications\ChallengeCompletedNotification;
use App\Notifications\CommentRepliedNotification;
use App\Notifications\LevelReachedNotification;
use App\Notifications\PostCommentedNotification;
use App\Notifications\QuestCompletedNotification;
use App\Support\Engagement\EngagementOnSite;
use Livewire\Livewire;

/*
 * What a member switches off in their bell, where they edit their profile.
 */

function switchOff(User $member, NoticeKind ...$kinds): User
{
    foreach ($kinds as $kind) {
        app(SetNoticeChoiceAction::class)->handle($member, $kind, false);
    }

    return $member;
}

/** @return array<string, int> how many notices of each type the member has */
function noticesWrittenTo(User $member): array
{
    return $member->notifications()->reorder()->pluck('type')->countBy()->sortKeys()->all();
}

it('tells a member of everything until they switch something off, and keeps the other choices as they are', function () {
    $member = User::factory()->create();

    expect(collect(NoticeKind::cases())->every(fn (NoticeKind $kind): bool => $member->fresh()->wantsNotice($kind)))->toBeTrue();

    switchOff($member, NoticeKind::Votes, NoticeKind::FollowedPosts);
    expect(collect(NoticeKind::cases())->reject(fn (NoticeKind $kind): bool => $member->fresh()->wantsNotice($kind))->values()->all())
        ->toBe([NoticeKind::Votes, NoticeKind::FollowedPosts]);

    app(SetNoticeChoiceAction::class)->handle($member, NoticeKind::Votes, true);
    expect($member->fresh()->wantsNotice(NoticeKind::Votes))->toBeTrue()
        ->and($member->fresh()->wantsNotice(NoticeKind::FollowedPosts))->toBeFalse()
        ->and($member->fresh()->notices_off)->toBeNull();
});

it('keeps a switch as it is turned, and says so', function () {
    $member = User::factory()->create();

    $page = Livewire::actingAs($member)->test(NoticeChoices::class)
        ->assertDontSee(__('ui.actions.saved'))
        ->call('choose', 'votes', false)
        ->assertSee(__('ui.actions.saved'));
    expect($member->fresh()->wantsNotice(NoticeKind::Votes))->toBeFalse();

    $page->call('choose', 'votes', true)->assertSet('saved', true);
    expect($member->fresh()->wantsNotice(NoticeKind::Votes))->toBeTrue();

    // Whatever the page does not offer changes nothing and says nothing.
    foreach ([['no_such_kind', false], [['votes'], false], ['votes', 'no']] as [$kind, $wanted]) {
        $page->call('choose', $kind, $wanted)->assertSet('saved', false);
    }
    expect($member->fresh()->notices_off)->toBeNull();

    // An account deleted meanwhile: nothing written, nothing said.
    $member->forceFill(['status' => UserStatus::Deleted])->save();
    $page->call('choose', 'votes', false)->assertSet('saved', false);
    expect($member->fresh()->notices_off)->toBeNull();
});

it('asks someone signed out meanwhile to sign in again, and brings them back', function () {
    $member = User::factory()->create();
    $page = Livewire::actingAs($member)->test(NoticeChoices::class);
    auth()->logout();

    $page->call('choose', 'votes', false)->assertRedirect(route('login'));
    expect(session('url.intended'))->toBe(route('profile.edit').'#notifications')
        ->and($member->fresh()->notices_off)->toBeNull();
});

it('offers what the site has: nothing of following or of levels while they are off', function (array $flags, array $absent) {
    ProjectSettings::factory()->create(['feature_flags' => $flags]);
    $page = Livewire::actingAs(User::factory()->create())->test(NoticeChoices::class);

    foreach (NoticeKind::cases() as $kind) {
        $shown = 'data-testid="notice-kind-'.$kind->value.'"';
        in_array($kind, $absent, true) ? $page->assertDontSeeHtml($shown) : $page->assertSeeHtml($shown);
    }
})->with([
    'all of it' => [['show_follow_buttons' => true, EngagementOnSite::FLAG => true], []],
    'neither' => [['show_follow_buttons' => false, EngagementOnSite::FLAG => false], [NoticeKind::Followers, NoticeKind::FollowedPosts, NoticeKind::Engagement]],
]);

it('shows the choices where a member edits their profile, linked from the bell and from no menu', function () {
    pushReady();
    $this->actingAs(User::factory()->create());
    $settings = route('profile.edit').'#notifications';

    $this->get(route('profile.edit'))->assertOk()
        ->assertSeeInOrder(['id="notifications"', 'data-testid="notice-choices"', 'data-testid="push-settings-page"'], false);
    $this->get(route('feed'))->assertOk()
        ->assertSee('href="'.$settings.'"', false)
        ->assertDontSee('push-settings"', false)
        ->assertDontSee('href="'.route('push.settings').'"', false);
});

it('writes no notice of what was switched off, and leaves the one not read yet as it is', function () {
    [$author, $ann, $bob] = User::factory()->count(3)->create()->all();
    $post = Post::factory()->published()->for($author)->create();
    $says = fn (User $who, $under = null) => app(AddCommentAction::class)->handle($who, $post, 'Nice', $under);

    $comment = $says($ann);
    $before = $author->notifications()->sole();
    switchOff($author, NoticeKind::PostComments);
    switchOff($ann, NoticeKind::CommentReplies);
    $says($bob);
    $says($bob, $comment);

    expect($author->notifications()->sole()->data)->toBe($before->data)
        ->and(noticesWrittenTo($ann))->toBe([]);
});

it('tells a post\'s author of a discussion under their post by the choice that is on', function (array $off, array $expected) {
    [$author, $ann, $bob] = User::factory()->count(3)->create()->all();
    $post = Post::factory()->published()->for($author)->create();
    switchOff($author, ...$off);
    $says = fn (User $who, $under = null) => app(AddCommentAction::class)->handle($who, $post, 'Nice', $under);

    // In a discussion under Ann's comment, and under their own.
    $anns = $says($ann);
    $says($author, $anns);
    $says($bob, $anns);
    $says($bob, $says($author));

    expect(noticesWrittenTo($author))->toBe($expected);
})->with([
    'both on: comments on the post, and the answer to their own' => [[], [CommentRepliedNotification::class => 1, PostCommentedNotification::class => 1]],
    'comments off: as one who wrote there, and the answer' => [[NoticeKind::PostComments], [CommentRepliedNotification::class => 2]],
    'replies off: comments on the post alone' => [[NoticeKind::CommentReplies], [PostCommentedNotification::class => 1]],
    'all off' => [[NoticeKind::PostComments, NoticeKind::CommentReplies, NoticeKind::DiscussionReplies], []],
]);

it('says nothing of levels and tasks once switched off, except of a prize that waits for a check', function () {
    $member = switchOff(User::factory()->create(), NoticeKind::Engagement);

    $member->notify(new LevelReachedNotification(3));
    $member->notify(new ChallengeCompletedNotification(1, EngagementChallengeEntry::MISSED));
    expect(noticesWrittenTo($member))->toBe([]);

    $member->notify(new ChallengeCompletedNotification(1, EngagementChallengeEntry::IN_REVIEW));
    expect(noticesWrittenTo($member))->toBe([ChallengeCompletedNotification::class => 1]);
});

it('goes by the choice as it is saved, not as whoever tells read it before', function () {
    $member = User::factory()->create();
    $readBefore = User::query()->find($member->id);
    $member->chooseNotice(NoticeKind::Engagement, false)->save();

    $readBefore->notify(new QuestCompletedNotification(1));
    expect($member->notifications()->count())->toBe(0);

    $readBefore = User::query()->find($member->id);
    $member->chooseNotice(NoticeKind::Engagement, true)->save();

    $readBefore->notify(new QuestCompletedNotification(1));
    expect($member->notifications()->count())->toBe(1);
});

it('forgets the choices of a deleted account', function () {
    $member = switchOff(User::factory()->create(), NoticeKind::Votes);

    app(AnonymizeUserAccountAction::class)->execute($member);

    expect($member->fresh()->notices_off)->toBeNull();
});
