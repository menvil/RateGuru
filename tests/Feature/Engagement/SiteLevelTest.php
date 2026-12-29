<?php

use App\Actions\Engagement\EvaluateEngagementAction;
use App\Enums\CommentStatus;
use App\Enums\EngagementSignal;
use App\Livewire\Account\GuruJourneyPage;
use App\Livewire\Engagement\EngagementMoment;
use App\Livewire\Notifications\NotificationBell;
use App\Livewire\Settings\LevelVisibilityForm;
use App\Models\Comment;
use App\Models\EngagementFact;
use App\Models\EngagementLadderStep;
use App\Models\EngagementProfile;
use App\Models\EngagementXpEntry;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Notifications\LevelReachedNotification;
use App\Support\Engagement\EngagementSubject;
use App\Support\Notifications\NotificationMessage;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;

/*
 * Engagement on the site (docs/architecture/engagement.md, "On the site"):
 * a member's level by their name, My Guru Journey, a new level's moment and
 * the setting to hide one's level — none of it while the switch is off.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->member = User::factory()->create();
    EngagementProfile::query()->create(['user_id' => $this->member->id, 'xp' => 800, 'level' => 4]);
});

function levelPillOf(User $user): string
{
    return Blade::render('<x-user.level :user="$user" />', ['user' => $user->fresh()]);
}

it('shows a member level by their name once Engagement is on the site, its name in the reader language', function () {
    expect(levelPillOf($this->member))->not->toContain('user-level');

    allowEngagementOnSite();
    EngagementLadderStep::query()->where('position', 4)->update(['name_translations' => json_encode(['ru' => 'Знаток'])]);

    expect(levelPillOf($this->member))->toContain('Lv 4')->toContain('Level 4 · Connoisseur');

    app()->setLocale('ru');

    expect(levelPillOf($this->member))->toContain('Ур. 4')->toContain('Уровень 4 · Знаток');
});

it('shows no level for a member who hides it, staff, or a member without XP', function () {
    allowEngagementOnSite();
    $hidden = User::factory()->create(['show_level' => false]);
    EngagementProfile::query()->create(['user_id' => $hidden->id, 'xp' => 800, 'level' => 4]);
    $moderator = User::factory()->moderator()->create();
    EngagementProfile::query()->create(['user_id' => $moderator->id, 'xp' => 800, 'level' => 4]);

    expect(levelPillOf($hidden))->not->toContain('user-level')
        ->and(levelPillOf($moderator))->not->toContain('user-level')
        ->and(levelPillOf(User::factory()->create()))->not->toContain('user-level');
});

it('shows a commenter level in the thread', function () {
    allowEngagementOnSite();
    $post = Post::factory()->published()->create();
    Comment::factory()->for($post)->for($this->member)->create(['status' => CommentStatus::Visible]);

    $this->get(route('posts.show', $post))->assertOk()->assertSee('Level 4 · Connoisseur');
});

it('keeps My Guru Journey away while Engagement is off, and shows the member level, XP and what they did once on', function () {
    $this->actingAs($this->member)->get(route('account.journey'))->assertNotFound();

    allowEngagementOnSite();
    // An active day: its 10 XP counted, the level once reached kept.
    engagementFact($this->member, EngagementSignal::DayActive, EngagementSubject::theDay());

    Livewire::actingAs($this->member)->test(GuruJourneyPage::class)
        ->assertSee('Level 4 · Connoisseur')
        ->assertSee('10 XP')
        // Expert starts at 1,500.
        ->assertSee('1,490 XP to level 5 · Expert')
        ->assertSeeHtml('data-testid="journey-active-days">1<');

    $this->actingAs($this->member)->get('/')->assertSee(route('account.journey'));
});

it('writes the XP to the next level as the member\'s language does', function (string $locale, string $toNext) {
    offerEveryInstalledLocale();
    allowEngagementOnSite();
    engagementFact($this->member, EngagementSignal::DayActive, EngagementSubject::theDay());
    $this->member->forceFill(['locale' => $locale])->save();

    $this->actingAs($this->member)->get(route('account.journey'))->assertOk()->assertSee($toNext);
})->with([
    ['de', 'Noch 1.490 XP bis Level 5'],
    ['ru', "1\u{a0}490 XP до уровня 5"],
]);

it('tells a member of a new level once, while Engagement is on, never of the levels a first count gives', function () {
    allowEngagementOnSite();
    $newcomer = User::factory()->create();
    engagementFact($newcomer, EngagementSignal::VoteCast, EngagementSubject::post(1));
    $entry = EngagementXpEntry::query()->where('user_id', $newcomer->id)->sole();

    // A first count, as one over a member's history: level 5 at once, without a word.
    EngagementProfile::query()->where('user_id', $newcomer->id)->delete();
    $entry->forceFill(['xp' => 1600])->save();
    app(EvaluateEngagementAction::class)->settle($newcomer->id);

    expect(EngagementProfile::query()->find($newcomer->id)->level)->toBe(5)
        ->and($newcomer->notifications()->count())->toBe(0);

    // Then Master at 3,000: told once, of it.
    $entry->forceFill(['xp' => 3100])->save();
    app(EvaluateEngagementAction::class)->settle($newcomer->id);

    $notice = $newcomer->notifications()->sole();

    expect($notice->type)->toBe(LevelReachedNotification::class)
        ->and($notice->data['level'])->toBe(6)
        ->and(NotificationMessage::for($notice))->toBe('You reached level 6');
});

it('tells nobody of a new level while Engagement is off', function () {
    $entry = fn () => EngagementXpEntry::query()->where('user_id', $this->member->id)->sole();
    engagementFact($this->member, EngagementSignal::VoteCast, EngagementSubject::post(1));
    $entry()->forceFill(['xp' => 3100])->save();
    app(EvaluateEngagementAction::class)->settle($this->member->id);

    expect(EngagementProfile::query()->find($this->member->id)->level)->toBe(6)
        ->and($this->member->notifications()->count())->toBe(0);
});

it('shows a new level moment once, and marks its notice read when closed', function () {
    allowEngagementOnSite();
    $this->member->notify(new LevelReachedNotification(4));

    Livewire::actingAs($this->member)->test(EngagementMoment::class)
        ->call('claim')
        ->assertSee('New level!')
        ->assertSee('You are now level 4 · Connoisseur.')
        ->call('seen')
        ->assertDontSee('New level!');

    expect($this->member->unreadNotifications()->count())->toBe(0);

    Livewire::actingAs($this->member)->test(EngagementMoment::class)->assertDontSee('New level!');
});

it('shows a new level moment on the next page alone, closed or not, and never a level below the member’s now', function () {
    allowEngagementOnSite();
    $this->member->notify(new LevelReachedNotification(4));

    // Fetched ahead and never shown: nothing read.
    Livewire::actingAs($this->member)->test(EngagementMoment::class)->assertDontSee('New level!');

    expect($this->member->unreadNotifications()->count())->toBe(1);

    // Two devices at once: the one that claims it shows it, the other nothing.
    $first = Livewire::actingAs($this->member)->test(EngagementMoment::class);
    $second = Livewire::actingAs($this->member)->test(EngagementMoment::class);
    $first->call('claim')->assertSee('New level!')->assertDispatched('engagement-notices-read');
    // The other draws its bell again all the same: the notice it counted unread is read now.
    $second->call('claim')->assertDontSee('New level!')->assertDispatched('engagement-notices-read');
    // Not closed: the page after says nothing again.
    Livewire::actingAs($this->member)->test(EngagementMoment::class)->call('claim')->assertDontSee('New level!');

    // A notice of level 3 left unread while level 5 was read in the bell: no step back — and a page fetched ahead
    // reads nothing of it either.
    EngagementProfile::query()->updateOrCreate(['user_id' => $this->member->id], ['xp' => 0, 'level' => 5]);
    $this->member->notify(new LevelReachedNotification(3));
    Livewire::actingAs($this->member)->test(EngagementMoment::class)->assertNotDispatched('engagement-notices-read');

    expect($this->member->unreadNotifications()->count())->toBe(1);

    Livewire::actingAs($this->member)->test(EngagementMoment::class)->call('claim')->assertDontSee('New level!');

    expect($this->member->unreadNotifications()->count())->toBe(0);
});

it('tells of no level a batch of the member’s history reaches, however many batches it takes', function () {
    allowEngagementOnSite();
    siteLevelStep(2)->update(['threshold' => 2]);
    $member = User::factory()->create();
    // A profile from a vote of today.
    engagementFact($member, EngagementSignal::VoteCast, EngagementSubject::post(1));

    expect(EngagementProfile::query()->findOrFail($member->id)->level)->toBe(1);

    // A vote brought in from last year: level 2, without a word.
    EngagementFact::query()->forceCreate(['owner' => 'u:'.$member->id, 'user_id' => $member->id, 'signal' => 'vote.cast', 'subject' => 'post:2', 'occurred_at' => '2025-06-01 10:00:00', 'local_day' => '2025-06-01', 'created_at' => now()]);
    app(EvaluateEngagementAction::class)->handle($member->id);

    expect(EngagementProfile::query()->findOrFail($member->id)->level)->toBe(2)
        ->and($member->notifications()->count())->toBe(0);
});

it('shows the highest of two new levels once, and closing it reads both', function () {
    allowEngagementOnSite();
    $this->member->notify(new LevelReachedNotification(3));
    $this->member->notify(new LevelReachedNotification(4));

    Livewire::actingAs($this->member)->test(EngagementMoment::class)
        ->call('claim')
        ->assertSee('You are now level 4 · Connoisseur.')
        ->call('seen');

    expect($this->member->unreadNotifications()->count())->toBe(0);
});

it('says nothing of a new level in the bell once Engagement is switched off', function () {
    allowEngagementOnSite();
    $this->member->notify(new LevelReachedNotification(4));
    allowEngagementOnSite(false);

    Livewire::actingAs($this->member)->test(NotificationBell::class)
        ->assertDontSee('You reached level 4')
        ->assertSet('unread', 0);
});

it('keeps My Guru Journey and the level setting to members', function () {
    allowEngagementOnSite();
    $moderator = User::factory()->moderator()->create();

    $this->actingAs($moderator)->get(route('account.journey'))->assertNotFound();
    $this->actingAs($moderator)->get(route('profile.edit'))->assertOk()->assertDontSee('Show my level');
});

it('lets a member hide their level', function () {
    allowEngagementOnSite();

    Livewire::actingAs($this->member)->test(LevelVisibilityForm::class)
        ->set('show_level', false)
        ->call('save')
        ->assertSet('saved', true);

    expect($this->member->fresh()->show_level)->toBeFalse()
        ->and(levelPillOf($this->member))->not->toContain('user-level');
});

it('refuses to hide a level for staff, once Engagement is switched off meanwhile, or for a value not yes or no', function () {
    allowEngagementOnSite();
    $moderator = User::factory()->moderator()->create();

    Livewire::actingAs($moderator)->test(LevelVisibilityForm::class)->set('show_level', false)->call('save')->assertForbidden();

    $form = Livewire::actingAs($this->member)->test(LevelVisibilityForm::class);
    $form->set('show_level', 'perhaps')->call('save')->assertHasErrors(['show_level']);

    allowEngagementOnSite(false);
    $form->set('show_level', false)->call('save')->assertForbidden();

    expect($this->member->fresh()->show_level)->toBeTrue()
        ->and($moderator->fresh()->show_level)->toBeTrue();
});

it('stops an open journey once Engagement is switched off', function () {
    allowEngagementOnSite();
    $journey = Livewire::actingAs($this->member)->test(GuruJourneyPage::class);

    allowEngagementOnSite(false);

    $journey->call('$refresh')->assertNotFound();
});

it('shows the level reached between the page being read and shown, the highest, and reads the lower with it', function () {
    allowEngagementOnSite();
    $this->member->notify(new LevelReachedNotification(3));
    $page = Livewire::actingAs($this->member)->test(EngagementMoment::class);

    // Level 4 comes before the page is shown.
    $this->member->notify(new LevelReachedNotification(4));

    $page->call('claim')->assertSee('You are now level 4 · Connoisseur.');

    expect($this->member->unreadNotifications()->count())->toBe(0);
});

it('draws the bell again when another device claimed the moment as this page was drawn', function () {
    allowEngagementOnSite();
    $this->member->notify(new LevelReachedNotification(4));
    // This page's bell, drawn first, counts the notice unread.
    $bell = Livewire::actingAs($this->member)->test(NotificationBell::class)->assertSet('unread', 1);
    // Another device claims it before this page's moment is drawn.
    Livewire::actingAs($this->member)->test(EngagementMoment::class)->call('claim');
    $moment = Livewire::actingAs($this->member)->test(EngagementMoment::class)->assertSet('due', true);

    $moment->call('claim')->assertDontSee('New level!')->assertDispatched('engagement-notices-read');
    // The bell, told, counts it read.
    $bell->dispatch('engagement-notices-read')->assertSet('unread', 0);
});
