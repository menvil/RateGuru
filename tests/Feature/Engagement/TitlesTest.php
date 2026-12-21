<?php

use App\Actions\Engagement\ChooseTitleAction;
use App\Actions\Engagement\CloseBoardsAction;
use App\Actions\Engagement\ForgetAccountEngagementAction;
use App\Actions\Engagement\GiveTitlesAction;
use App\Actions\Engagement\ManageMedalsAction;
use App\Actions\Engagement\SaveEngagementTitleAction;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Filament\Pages\EngagementMedalPage;
use App\Filament\Pages\EngagementTitlePage;
use App\Filament\Pages\EngagementTitlesPage;
use App\Livewire\Account\GuruJourneyPage;
use App\Models\EngagementBoard;
use App\Models\EngagementBoardPeriod;
use App\Models\EngagementBoardPlace;
use App\Models\EngagementBoardScore;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\EngagementProfile;
use App\Models\EngagementTitle;
use App\Models\EngagementTitleHolder;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Notifications\TitleUnlockedNotification;
use App\Support\Translations\ProjectContentSection;
use App\Support\Translations\ProjectTranslationCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * Titles (docs/architecture/engagement.md, "Titles"): unlocked by a medal, a
 * level or a place at a close, a holder title passing to the next winners;
 * the one a member chooses shown by their name; and Engagement → Titles.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
    $this->member = User::factory()->create();
});

function activeTitle(array $unlock, string $kind = EngagementTitle::PERMANENT): EngagementTitle
{
    static $made = 0;
    $made++;

    return EngagementTitle::query()->create(['key' => "title-{$made}", 'name' => "Title {$made}", 'unlock' => $unlock, 'kind' => $kind, 'status' => EngagementTitle::ACTIVE]);
}

it('unlocks a level’s title once the member reaches it, once, told in the bell while members see Engagement', function () {
    allowEngagementOnSite();
    $title = activeTitle(['type' => 'level', 'level' => 3]);
    EngagementProfile::query()->create(['user_id' => $this->member->id, 'xp' => 100, 'level' => 2]);

    expect(app(GiveTitlesAction::class)->handle($this->member, CarbonImmutable::now()))->toBe(0);

    EngagementProfile::query()->whereKey($this->member->id)->update(['level' => 3]);

    expect(app(GiveTitlesAction::class)->handle($this->member, CarbonImmutable::now()))->toBe(1)
        ->and(app(GiveTitlesAction::class)->handle($this->member, CarbonImmutable::now()))->toBe(0)
        ->and(EngagementTitleHolder::query()->sole()->title_id)->toBe($title->id)
        ->and($this->member->notifications()->sole()->type)->toBe(TitleUnlockedNotification::class);
});

it('unlocks a medal’s title at its tier or higher', function () {
    $medal = EngagementMedal::query()->where('key', 'getting-warm')->sole();
    activeTitle(['type' => 'medal', 'medal' => $medal->key, 'tier' => 0]);
    EngagementMedalAward::query()->create(['user_id' => $this->member->id, 'medal_id' => $medal->id, 'tier' => 0, 'period' => '', 'source' => 'rule', 'awarded_at' => CarbonImmutable::now()]);

    expect(app(GiveTitlesAction::class)->handle($this->member, CarbonImmutable::now()))->toBe(1);
});

it('passes a holder title to a board’s next winners, off the name of whoever held it', function () {
    $board = EngagementBoard::query()->create(['key' => 'weekly', 'name' => 'Weekly', 'measure' => 'points', 'period' => 'week', 'status' => 'active']);
    $king = activeTitle(['type' => 'place', 'board' => 'weekly', 'place' => 1], EngagementTitle::HOLDER);
    $other = User::factory()->create();
    EngagementBoardScore::query()->create(['board_id' => $board->id, 'period' => '2026-w50', 'user_id' => $this->member->id, 'score' => 90]);
    EngagementBoardScore::query()->create(['board_id' => $board->id, 'period' => '2026-w50', 'user_id' => $other->id, 'score' => 50]);

    app(CloseBoardsAction::class)->handle(CarbonImmutable::parse('2026-12-14 01:05:00'));
    app(ChooseTitleAction::class)->handle($this->member, $king->id);

    EngagementBoardScore::query()->create(['board_id' => $board->id, 'period' => '2026-w51', 'user_id' => $other->id, 'score' => 99]);
    app(CloseBoardsAction::class)->handle(CarbonImmutable::parse('2026-12-21 01:05:00'));

    expect(EngagementTitleHolder::query()->whereNull('lost_at')->pluck('user_id')->all())->toBe([$other->id])
        ->and($this->member->fresh()->shown_title_id)->toBeNull();
});

it('keeps a holder title with whoever held it when the period’s winner is gone before it is given', function () {
    $board = EngagementBoard::query()->create(['key' => 'weekly', 'name' => 'Weekly', 'measure' => 'points', 'period' => 'week', 'status' => 'active']);
    activeTitle(['type' => 'place', 'board' => 'weekly', 'place' => 1], EngagementTitle::HOLDER);
    $other = User::factory()->create();
    EngagementBoardScore::query()->create(['board_id' => $board->id, 'period' => '2026-w50', 'user_id' => $this->member->id, 'score' => 90]);
    app(CloseBoardsAction::class)->handle(CarbonImmutable::parse('2026-12-14 01:05:00'));
    EngagementBoardScore::query()->create(['board_id' => $board->id, 'period' => '2026-w51', 'user_id' => $other->id, 'score' => 99]);
    // Their account deleted right after the close read who won.
    $gone = false;
    DB::listen(function ($query) use (&$gone, $other): void {
        if (! $gone && str_contains($query->sql, 'engagement_board_places') && preg_match('/from\s+[`"]?users[`"]?/i', $query->sql) === 1) {
            $gone = true;
            User::query()->whereKey($other->id)->update(['anonymized_at' => now()]);
        }
    });

    app(CloseBoardsAction::class)->handle(CarbonImmutable::parse('2026-12-21 01:05:00'));

    expect($gone)->toBeTrue()
        ->and(EngagementTitleHolder::query()->whereNull('lost_at')->pluck('user_id')->all())->toBe([$this->member->id]);
});

it('keeps a holder title with the latest period’s winners when an earlier one is told late', function () {
    $board = EngagementBoard::query()->create(['key' => 'weekly', 'name' => 'Weekly', 'measure' => 'points', 'period' => 'week', 'status' => 'active']);
    $king = activeTitle(['type' => 'place', 'board' => 'weekly', 'place' => 1], EngagementTitle::HOLDER);
    $other = User::factory()->create();
    // Week 51 closed and told; week 50 closed, its telling stopped part of the way.
    EngagementBoardPeriod::query()->create(['board_id' => $board->id, 'period' => '2026-w51', 'closed_at' => CarbonImmutable::now(), 'members' => 1, 'told_at' => CarbonImmutable::now()]);
    EngagementBoardPlace::query()->create(['board_id' => $board->id, 'period' => '2026-w51', 'user_id' => $other->id, 'place' => 1, 'score' => 9]);
    EngagementTitleHolder::query()->create(['title_id' => $king->id, 'user_id' => $other->id, 'unlocked_at' => CarbonImmutable::now()]);
    EngagementBoardPeriod::query()->create(['board_id' => $board->id, 'period' => '2026-w50', 'closed_at' => CarbonImmutable::now(), 'members' => 1]);
    EngagementBoardPlace::query()->create(['board_id' => $board->id, 'period' => '2026-w50', 'user_id' => $this->member->id, 'place' => 1, 'score' => 9]);

    app(CloseBoardsAction::class)->handle(CarbonImmutable::now());

    expect(EngagementTitleHolder::query()->whereNull('lost_at')->pluck('user_id')->all())->toBe([$other->id]);
});

it('gives a title switched on to the members who already meet it, without a word each', function () {
    $this->actingAs($admin = User::factory()->admin()->create());
    allowEngagementOnSite();
    EngagementProfile::query()->create(['user_id' => $this->member->id, 'xp' => 900, 'level' => 5]);
    $title = EngagementTitle::query()->create(['key' => 'connoisseur', 'name' => 'Connoisseur', 'unlock' => ['type' => 'level', 'level' => 4], 'kind' => 'permanent', 'status' => 'draft']);

    app(SaveEngagementTitleAction::class)->handle($admin, $title, ['name' => 'Connoisseur', 'status' => 'active', 'kind' => 'permanent', 'unlock' => ['type' => 'level', 'level' => 4]]);

    expect(EngagementTitleHolder::query()->sole()->user_id)->toBe($this->member->id)
        ->and($this->member->notifications()->exists())->toBeFalse();
});

it('renames and archives a title whose medal was archived since', function () {
    $admin = User::factory()->admin()->create();
    $medal = EngagementMedal::query()->where('key', 'getting-warm')->sole();
    $title = activeTitle(['type' => 'medal', 'medal' => $medal->key, 'tier' => 0]);
    $medal->update(['status' => EngagementMedal::ARCHIVED]);

    $saved = app(SaveEngagementTitleAction::class)->handle($admin, $title, ['name' => 'Warm', 'status' => 'archived', 'kind' => 'permanent', 'unlock' => ['type' => 'medal', 'medal' => $medal->key, 'tier' => '0']]);

    expect($saved)->name->toBe('Warm')->status->toBe('archived');
});

it('starts a title’s tier afresh when its medal changes', function () {
    $this->actingAs(User::factory()->admin()->create());
    $title = EngagementTitle::query()->create(['key' => 'draft-title', 'name' => 'Draft', 'unlock' => ['type' => 'medal', 'medal' => 'getting-warm', 'tier' => 0], 'kind' => 'permanent', 'status' => 'draft']);

    Livewire::test(EngagementTitlePage::class, ['title' => $title->key])
        ->set('data.tier', 3)
        ->set('data.medal', 'voter')
        ->assertSet('data.tier', 0);
});

it('shows the title a member chooses by their name, one they hold and active, or none', function () {
    allowEngagementOnSite();
    $title = activeTitle(['type' => 'level', 'level' => 2]);
    $notHeld = activeTitle(['type' => 'level', 'level' => 5]);
    EngagementTitleHolder::query()->create(['title_id' => $title->id, 'user_id' => $this->member->id, 'unlocked_at' => CarbonImmutable::now()]);

    expect(fn () => app(ChooseTitleAction::class)->handle($this->member, $notHeld->id))->toThrow(InvalidArgumentException::class);

    Livewire::actingAs($this->member)->test(GuruJourneyPage::class)->assertSee($title->name)->call('chooseTitle', $title->id);

    expect($this->member->fresh()->shown_title_id)->toBe($title->id);
    $this->blade('<x-user.level :user="$user" />', ['user' => $this->member->fresh()])->assertSee($title->name);

    $title->update(['status' => EngagementTitle::ARCHIVED]);
    $this->blade('<x-user.level :user="$user" />', ['user' => $this->member->fresh()])->assertDontSee($title->name);
});

it('lists the active titles in Translation Center as creative names while members see Engagement', function () {
    $title = activeTitle(['type' => 'level', 'level' => 2]);
    allowEngagementOnSite();
    $units = app(ProjectTranslationCatalog::class)->unitsIn(ProjectContentSection::EngagementTitles);

    expect(array_map(fn ($unit): string => $unit->id, $units))->toBe(["engagement_titles:{$title->id}:name"])
        ->and($units[0]->isCreativeName())->toBeTrue();
});

it('forgets a member’s titles with their account', function () {
    $title = activeTitle(['type' => 'level', 'level' => 2]);
    EngagementTitleHolder::query()->create(['title_id' => $title->id, 'user_id' => $this->member->id, 'unlocked_at' => CarbonImmutable::now()]);
    $this->member->forceFill(['shown_title_id' => $title->id])->save();

    app(ForgetAccountEngagementAction::class)->handle($this->member->id);

    expect(EngagementTitleHolder::query()->exists())->toBeFalse()
        ->and($this->member->fresh()->shown_title_id)->toBeNull();
});

// Engagement → Titles ---------------------------------------------------------------

it('offers a new title no archived board to be unlocked by, and shows a switched-on one the board it has', function () {
    $this->actingAs(User::factory()->admin()->create());
    $first = EngagementBoard::query()->create(['key' => 'weekly', 'name' => 'Weekly', 'measure' => 'points', 'period' => 'week', 'status' => EngagementBoard::ARCHIVED, 'position' => 1]);
    EngagementBoard::query()->create(['key' => 'monthly', 'name' => 'Monthly', 'measure' => 'points', 'period' => 'month', 'status' => 'active', 'position' => 2]);
    $draft = EngagementTitle::query()->create(['key' => 'draft-place', 'name' => 'Draft', 'unlock' => ['type' => 'level', 'level' => 2], 'kind' => 'permanent', 'status' => 'draft']);

    Livewire::test(EngagementTitlePage::class, ['title' => $draft->key])
        ->assertSet('data.board', 'monthly')
        ->assertViewHas('boards', fn (array $boards): bool => ! array_key_exists($first->key, $boards));

    // Unlocked by it before it was archived: it is still the one shown.
    $held = activeTitle(['type' => 'place', 'board' => $first->key, 'place' => 1], EngagementTitle::HOLDER);

    Livewire::test(EngagementTitlePage::class, ['title' => $held->key])
        ->assertSet('data.board', $first->key)
        ->assertViewHas('boards', fn (array $boards): bool => array_key_exists($first->key, $boards));
});

it('makes a title as a draft, saves what unlocks it, and keeps that once it is switched on', function () {
    $this->actingAs($admin = User::factory()->admin()->create());

    Livewire::test(EngagementTitlesPage::class)
        ->dispatch('create-title')
        ->assertRedirect(EngagementTitlePage::getUrl(['title' => 'new-title']));

    Livewire::test(EngagementTitlePage::class, ['title' => 'new-title'])
        ->set('data.name', 'The Critic')
        ->set('data.by', 'level')
        ->set('data.level', 3)
        ->set('data.status', 'active')
        ->dispatch('save-engagement-title')
        ->assertHasNoErrors();

    $title = EngagementTitle::query()->where('key', 'new-title')->sole();

    expect($title)->name->toBe('The Critic')->status->toBe('active')->and($title->unlock)->toEqual(['type' => 'level', 'level' => 3])
        ->and(fn () => app(SaveEngagementTitleAction::class)->handle($admin, $title, ['name' => 'The Critic', 'status' => 'active', 'kind' => 'permanent', 'unlock' => ['type' => 'level', 'level' => 4]]))->toThrow(CannotManageEngagementException::class)
        // Held by one at a time only by a place.
        ->and(fn () => app(SaveEngagementTitleAction::class)->handle($admin, app(SaveEngagementTitleAction::class)->create($admin), ['name' => 'King', 'status' => 'draft', 'kind' => 'holder', 'unlock' => ['type' => 'level', 'level' => 2]]))->toThrow(CannotManageEngagementException::class);
});

it('never gives a Persona first on a board its holder title, which stays with the member who held it', function () {
    $board = EngagementBoard::query()->create(['key' => 'weekly', 'name' => 'Weekly', 'measure' => 'points', 'period' => 'week', 'status' => 'active']);
    $king = activeTitle(['type' => 'place', 'board' => 'weekly', 'place' => 1], EngagementTitle::HOLDER);
    EngagementBoardScore::query()->create(['board_id' => $board->id, 'period' => '2026-w50', 'user_id' => $this->member->id, 'score' => 90]);
    app(CloseBoardsAction::class)->handle(CarbonImmutable::parse('2026-12-14 01:05:00'));
    app(ChooseTitleAction::class)->handle($this->member, $king->id);

    // The next week a Persona filling the board is first, the member second.
    $persona = User::factory()->persona()->create();
    EngagementBoardScore::query()->create(['board_id' => $board->id, 'period' => '2026-w51', 'user_id' => $persona->id, 'score' => 99, 'persona' => true]);
    EngagementBoardScore::query()->create(['board_id' => $board->id, 'period' => '2026-w51', 'user_id' => $this->member->id, 'score' => 10]);
    app(CloseBoardsAction::class)->handle(CarbonImmutable::parse('2026-12-21 01:05:00'));

    expect(EngagementTitleHolder::query()->whereNull('lost_at')->pluck('user_id')->all())->toBe([$this->member->id])
        ->and($this->member->fresh()->shown_title_id)->toBe($king->id)
        ->and(EngagementTitleHolder::query()->where('user_id', $persona->id)->exists())->toBeFalse();
});

it('takes a medal’s title back with the medal, and never gives one to an account deleted meanwhile', function () {
    $medal = tap(EngagementMedal::query()->where('key', 'getting-warm')->sole())->update(['status' => EngagementMedal::ACTIVE]);
    $title = activeTitle(['type' => 'medal', 'medal' => $medal->key, 'tier' => 0]);
    EngagementMedalAward::query()->create(['user_id' => $this->member->id, 'medal_id' => $medal->id, 'tier' => 0, 'source' => 'manual', 'awarded_at' => now()]);
    app(GiveTitlesAction::class)->handle($this->member, CarbonImmutable::now());
    app(ChooseTitleAction::class)->handle($this->member, $title->id);

    app(ManageMedalsAction::class)->revoke(User::factory()->admin()->create(), EngagementMedalAward::query()->sole(), 'Given by mistake.');

    expect(EngagementTitleHolder::query()->where('user_id', $this->member->id)->exists())->toBeFalse()
        ->and($this->member->fresh()->shown_title_id)->toBeNull();

    // Deleted after it was read: the copy in hand still looks a member's.
    $gone = User::factory()->create();
    EngagementMedalAward::query()->create(['user_id' => $gone->id, 'medal_id' => $medal->id, 'tier' => 0, 'source' => 'manual', 'awarded_at' => now()]);
    User::query()->whereKey($gone->id)->update(['anonymized_at' => now()]);

    expect(app(GiveTitlesAction::class)->handle($gone, CarbonImmutable::now()))->toBe(0);
});

it('lets a holder title archived go from whoever held it, refuses an archived board, and keeps a named medal’s key', function () {
    $admin = User::factory()->admin()->create();
    EngagementBoard::query()->create(['key' => 'weekly', 'name' => 'Weekly', 'measure' => 'points', 'period' => 'week', 'status' => 'archived']);
    $king = activeTitle(['type' => 'place', 'board' => 'weekly', 'place' => 1], EngagementTitle::HOLDER);
    EngagementTitleHolder::query()->create(['title_id' => $king->id, 'user_id' => $this->member->id, 'unlocked_at' => now()]);
    $this->member->forceFill(['shown_title_id' => $king->id])->save();
    $values = fn (string $status): array => ['name' => $king->name, 'status' => $status, 'kind' => $king->kind, 'unlock' => $king->unlock];

    app(SaveEngagementTitleAction::class)->handle($admin, $king, $values('archived'));

    expect(EngagementTitleHolder::query()->held()->exists())->toBeFalse()
        ->and($this->member->fresh()->shown_title_id)->toBeNull();

    $draft = app(SaveEngagementTitleAction::class)->create($admin);

    expect(fn () => app(SaveEngagementTitleAction::class)->handle($admin, $draft, ['name' => 'Champ', 'status' => 'draft', 'kind' => EngagementTitle::HOLDER, 'unlock' => ['type' => 'place', 'board' => 'weekly', 'place' => 1]]))
        ->toThrow(CannotManageEngagementException::class);

    // A title unlocked by a medal: the medal keeps its key, and how it is given, though no member has it yet.
    activeTitle(['type' => 'medal', 'medal' => 'game-on', 'tier' => 0]);
    $this->actingAs($admin);

    expect(EngagementMedalAward::query()->whereHas('medal', fn ($medal) => $medal->where('key', 'game-on'))->exists())->toBeFalse();
    Livewire::test(EngagementMedalPage::class, ['medal' => 'game-on'])->set('data.key', 'game-on-again')->dispatch('save-engagement-medal')->assertHasErrors(['data.key']);
    $retyped = Livewire::test(EngagementMedalPage::class, ['medal' => 'game-on'])->set('data.type', 'tiers')->dispatch('save-engagement-medal');

    expect($retyped->errors()->first('data.type'))->toStartWith('A title, a quest, a challenge or a leaderboard gives this medal')
        ->and(EngagementMedal::query()->where('key', 'game-on')->sole()->type)->toBe(EngagementMedal::ONCE);
});
