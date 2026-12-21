<?php

use App\Actions\Engagement\ManageCollectionsAction;
use App\Actions\Engagement\SaveEngagementMedalAction;
use App\Enums\EngagementSignal;
use App\Enums\MediaKind;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Filament\Pages\EngagementMedalPage;
use App\Filament\Pages\EngagementMedalsPage;
use App\Filament\Pages\TranslationCenterPage;
use App\Jobs\Engagement\AwardMedalFromHistoryJob;
use App\Models\EngagementCollection;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\MediaAsset;
use App\Models\User;
use App\Support\Engagement\EngagementSubject;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Engagement → Medals (docs/admin/engagement.md, "Medals"): the list of every
 * medal, a new draft made from it, and one medal's editor — its texts, how it
 * is given, its condition and tiers, its status — saved from the top bar.
 */
beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

function editMedal(string $key): Testable
{
    return Livewire::test(EngagementMedalPage::class, ['medal' => $key]);
}

it('lists every medal by collection, with how it is given, its condition in words and how many have it', function () {
    EngagementMedalAward::query()->create(['user_id' => User::factory()->create()->id, 'medal_id' => EngagementMedal::query()->where('key', 'game-on')->value('id'), 'source' => 'rule', 'awarded_at' => now()]);

    Livewire::test(EngagementMedalsPage::class)
        ->assertOk()
        ->assertSeeInOrder(['Hello, Guru!', 'Welcome Back', 'The Voter', 'Sharp Eye', 'Bug Hunter'])
        ->assertSee('Game completed: at least once, all time')
        ->assertSee('Voted on a post: count at least each tier’s threshold, all time', false)
        ->assertSee('10 · 50 · 250 · 1,000 · 5,000')
        ->assertSee('Given by hand');
});

it('makes, renames, orders and deletes collections in their drawer, and says what collecting one asks for', function () {
    $page = Livewire::test(EngagementMedalsPage::class)->call('openCollections')
        ->assertSee('The Initiation is earned by 7 awards from it.')
        ->set('collectionName', 'Seasonal')->call('addCollection')->assertHasNoErrors()->assertSet('collectionName', '');

    $seasonal = EngagementCollection::query()->where('key', 'seasonal')->sole();
    $page->set("collectionNames.{$seasonal->id}", 'Seasons')->call('renameCollection', $seasonal->id)
        ->call('moveCollection', $seasonal->id, -1);

    expect($seasonal->fresh()->name)->toBe('Seasons')
        ->and(EngagementCollection::query()->orderBy('position')->pluck('key')->all())->toBe(['welcome', 'loyalty', 'activity', 'expertise', 'seasonal', 'special']);

    $page->call('deleteCollection', EngagementCollection::query()->where('key', 'welcome')->value('id'))
        ->assertDispatched('rg-admin-toast', message: 'Medals are in this collection: move them to another first.', tone: 'error')
        ->call('deleteCollection', $seasonal->id)
        // Closed, the page reloads at the address the browser keeps, its filters with it.
        ->call('closeCollections')
        ->assertSet('collectionsOpen', false)
        ->assertSet('collectionsChanged', true);

    expect(EngagementCollection::query()->where('key', 'seasonal')->exists())->toBeFalse()
        ->and(EngagementCollection::query()->where('key', 'welcome')->exists())->toBeTrue();
});

it('never deletes a collection a medal is earned by collecting, nor gives a new one the key of one medals were earned in', function () {
    $admin = User::factory()->admin()->create();
    $manage = app(ManageCollectionsAction::class);
    $seasonal = $manage->create($admin, 'Seasonal');
    EngagementMedal::query()->where('key', 'the-initiation')->sole()->forceFill(['condition' => ['match' => 'all', 'rows' => [['signal' => 'medal.earned', 'count' => 'count', 'op' => 'gte', 'value' => 2, 'period' => ['type' => 'all'], 'filters' => ['collection' => 'seasonal']]]]])->save();

    expect(fn () => $manage->delete($admin, $seasonal))->toThrow(CannotManageEngagementException::class);

    // A medal earned in a collection since deleted records its key.
    engagementFact(User::factory()->create(), EngagementSignal::MedalEarned, EngagementSubject::of('medal', 'old'), filters: ['collection' => 'summer']);

    expect($manage->create($admin, 'Summer')->key)->toBe('summer-2');
});

it('says a medal a collection keeps a member from is not given for collecting it, and refuses a condition counting one deleted meanwhile', function () {
    $seasonal = app(ManageCollectionsAction::class)->create($this->admin, 'Seasonal');
    $exclusion = ['match' => 'all', 'rows' => [
        ['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'all']],
        ['signal' => 'medal.earned', 'count' => 'count', 'op' => 'gte', 'value' => 2, 'period' => ['type' => 'all'], 'filters' => ['collection' => 'seasonal'], 'not' => true],
    ]];
    EngagementMedal::query()->where('key', 'game-on')->sole()->forceFill(['condition' => $exclusion])->save();
    // A medal in tiers climbing the awards: each tier's threshold, not the row's own value.
    EngagementMedal::query()->where('key', 'voter')->sole()->forceFill(['condition' => ['match' => 'all', 'rows' => [
        ['signal' => 'medal.earned', 'count' => 'count', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'all'], 'filters' => ['collection' => 'seasonal']],
    ]]])->save();
    // One whose tiers climb another row: the awards are a fixed number of it.
    EngagementMedal::query()->where('key', 'commentator')->sole()->forceFill(['condition' => ['match' => 'all', 'rows' => [
        ['signal' => 'comment.kept', 'count' => 'count', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'all']],
        ['signal' => 'medal.earned', 'count' => 'count', 'op' => 'gte', 'value' => 3, 'period' => ['type' => 'all'], 'filters' => ['collection' => 'seasonal']],
    ]]])->save();
    $voter = EngagementMedal::query()->where('key', 'voter')->sole();

    Livewire::test(EngagementMedalsPage::class)->call('openCollections')
        ->assertSee('Game On has an exclusion counting the awards earned in it.')
        ->assertDontSee('Game On is earned by')
        ->assertSee('The Voter climbs its tiers by awards from it: '.$voter->tiers->pluck('threshold')->map(fn (int $threshold): string => number_format($threshold))->implode(' · ').', against 0 medals in it.')
        ->assertDontSee('The Voter is earned by')
        ->assertSee('The Commentator is earned by 3 awards from it, against 0 medals in it.');

    // Its editor opened while Seasonal was there; deleted before it saves.
    $editor = editMedal('first-words')->set('data.condition', $exclusion);
    EngagementMedal::query()->where('key', 'game-on')->sole()->forceFill(['condition' => null])->save();
    $seasonal->delete();

    $editor->dispatch('save-engagement-medal')->assertHasErrors(['data.condition']);
});

it('refuses a collection chosen for a medal and deleted before it saves, rather than dropping it', function () {
    $medal = EngagementMedal::query()->where('key', 'game-on')->sole();
    $data = ['name' => 'Game On', 'key' => 'game-on', 'description' => null, 'collection' => 'gone', 'type' => 'once', 'repeat' => null, 'xp' => 15, 'hidden' => false, 'from' => null, 'to' => null, 'status' => 'draft', 'condition' => $medal->condition, 'tiers' => []];

    expect(fn () => app(SaveEngagementMedalAction::class)->handle($this->admin, $medal, $data))->toThrow(ValidationException::class)
        ->and($medal->fresh()->collection_id)->toBe($medal->collection_id);
});

it('says beside its field that a medal in no collection needs one', function () {
    EngagementMedal::query()->where('key', 'game-on')->update(['collection_id' => null]);

    editMedal('game-on')->call('save')
        ->assertHasErrors('data.collection')
        ->assertSeeHtml('id="rg-admin-engagement-medal-collection-error"')
        ->assertSee('Put the medal in a collection: a profile shows medals by collection.');
});

it('refuses a medal key that is a number alone, read as another medal’s id', function () {
    editMedal('game-on')->set('data.key', '42')->dispatch('save-engagement-medal')->assertHasErrors(['data.key' => 'not_regex']);
});

it('refuses a collection with no name, or one too long, keeping what was typed to put right', function () {
    Livewire::test(EngagementMedalsPage::class)->call('openCollections')->set('collectionName', '  ')->call('addCollection')->assertHasErrors(['collectionName']);

    // One past the most: refused, and kept to be put right; the most itself is made.
    $long = str_repeat('é', ManageCollectionsAction::MOST_NAME + 1);

    Livewire::test(EngagementMedalsPage::class)->call('openCollections')->set('collectionName', $long)->call('addCollection')
        ->assertHasErrors(['collectionName'])
        ->assertSet('collectionName', $long)
        ->set('collectionName', mb_substr($long, 1))->call('addCollection')
        ->assertHasNoErrors()
        ->assertSet('collectionName', '');
});

it('makes a new draft medal and opens it', function () {
    Livewire::test(EngagementMedalsPage::class)
        ->dispatch('create-medal')
        ->assertRedirect(EngagementMedalPage::getUrl(['medal' => 'new-medal']));

    expect(EngagementMedal::query()->where('key', 'new-medal')->sole())->status->toBe('draft')->name->toBe('New medal');

    Livewire::test(EngagementMedalsPage::class)->dispatch('create-medal');

    expect(EngagementMedal::query()->where('key', 'new-medal-2')->exists())->toBeTrue();
});

it('saves a medal texts, how it is given and its window', function () {
    editMedal('game-on')
        ->set('data.name', 'Game On!')
        ->set('data.description', 'Finish a game.')
        ->set('data.xp', 40)
        ->set('data.hidden', true)
        ->set('data.available', 'period')
        ->set('data.from', '2026-12-20')
        ->set('data.to', '2026-12-31')
        ->dispatch('save-engagement-medal')
        ->assertHasNoErrors()
        ->assertSet('saved.name', 'Game On!');

    expect(EngagementMedal::query()->where('key', 'game-on')->sole())
        ->name->toBe('Game On!')->xp->toBe(40)->hidden->toBeTrue()
        ->available_from->format('Y-m-d H:i')->toBe('2026-12-20 00:00')
        ->available_to->format('Y-m-d H:i:s')->toBe('2026-12-31 23:59:59');
});

it('switches a medal on, giving it from history in the background, and keeps one that waits for a signal a draft', function () {
    Bus::fake([AwardMedalFromHistoryJob::class]);

    editMedal('game-on')->set('data.status', 'active')->dispatch('save-engagement-medal')->assertHasNoErrors();

    Bus::assertDispatched(AwardMedalFromHistoryJob::class);

    $waiting = EngagementMedal::query()->where('key', 'sharp-eye')->sole();
    $waiting->forceFill(['condition' => ['match' => 'all', 'rows' => [['signal' => 'invite.activated', 'count' => 'count', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'all']]]]])->save();

    editMedal('sharp-eye')->set('data.status', 'active')->dispatch('save-engagement-medal')->assertHasErrors(['data.status']);
});

it('keeps a medal saved whose history could not be asked for, opens it at its new key, and says to save it again', function () {
    Bus::fake([AwardMedalFromHistoryJob::class]);
    cacheLosingWrites('forever');

    editMedal('game-on')->set('data.key', 'game-on-now')->set('data.status', 'active')->dispatch('save-engagement-medal')
        ->assertHasNoErrors()
        ->assertSet('saved.status', 'active')
        ->assertDispatched('rg-admin-toast', message: 'Saved Game On, but the members who already earn it could not be given it. Save it again to give it to them.', tone: 'error')
        ->assertRedirect(EngagementMedalPage::getUrl(['medal' => 'game-on-now']));

    Bus::assertNotDispatched(AwardMedalFromHistoryJob::class);
    expect(EngagementMedal::query()->where('key', 'game-on-now')->sole()->status)->toBe('active');
});

it('keeps the key and how it is given of a medal members have', function () {
    $medal = EngagementMedal::query()->where('key', 'game-on')->sole();
    EngagementMedalAward::query()->create(['user_id' => User::factory()->create()->id, 'medal_id' => $medal->id, 'source' => 'rule', 'awarded_at' => now()]);

    editMedal('game-on')->set('data.key', 'game-on-2')->dispatch('save-engagement-medal')->assertHasErrors(['data.key']);
    editMedal('game-on')->set('data.type', 'repeat')->dispatch('save-engagement-medal')->assertHasErrors(['data.type']);

    // A medal nobody has can take a new key, and opens at it.
    editMedal('sharp-eye')->set('data.key', 'eagle-eye')->dispatch('save-engagement-medal')
        ->assertRedirect(EngagementMedalPage::getUrl(['medal' => 'eagle-eye']));
});

it('saves a medal in tiers, each tier further than the one before', function () {
    editMedal('voter')
        ->set('data.tiers.2.threshold', 40)
        ->dispatch('save-engagement-medal')
        ->assertHasErrors(['data.tiers.2.threshold']);

    editMedal('voter')
        ->set('data.tiers.4.threshold', 9000)
        ->set('data.tiers.4.xp', 300)
        ->dispatch('save-engagement-medal')
        ->assertHasNoErrors();

    expect(EngagementMedal::query()->where('key', 'voter')->sole()->tiers()->pluck('threshold')->all())->toBe([10, 50, 250, 1000, 9000]);
});

it('says the number in each form of a tier’s description, or keeps it one form', function () {
    editMedal('voter')
        ->set('data.description', 'Cast {count} vote|Cast votes')
        ->dispatch('save-engagement-medal')
        ->assertHasErrors(['data.description']);

    expect(EngagementMedal::query()->where('key', 'voter')->sole()->description)->not->toBe('Cast {count} vote|Cast votes');

    editMedal('voter')
        ->set('data.description', 'Cast {count} vote|Cast {count} votes')
        ->dispatch('save-engagement-medal')
        ->assertHasNoErrors();
    editMedal('voter')
        ->set('data.description', 'Cast votes, many of them.')
        ->dispatch('save-engagement-medal')
        ->assertHasNoErrors();

    expect(EngagementMedal::query()->where('key', 'voter')->sole()->description)->toBe('Cast votes, many of them.');
});

it('starts a medal turned to tiers from five tiers, and gives one by hand only no condition', function () {
    editMedal('game-on')->set('data.type', 'tiers')->assertCount('data.tiers', 5);

    editMedal('game-on')->set('data.by_hand', true)->dispatch('save-engagement-medal')->assertHasNoErrors();

    expect(EngagementMedal::query()->where('key', 'game-on')->sole()->byHand())->toBeTrue();
});

it('saves the condition the editor holds', function () {
    $condition = ['match' => 'all', 'rows' => [['signal' => 'game.completed', 'count' => 'count', 'op' => 'gte', 'value' => 3, 'period' => ['type' => 'week']]]];

    editMedal('game-on')->set('data.condition', $condition)->dispatch('save-engagement-medal')->assertHasNoErrors();

    expect(EngagementMedal::query()->where('key', 'game-on')->sole()->parsedCondition()->describe())->toBe('Game completed: count at least 3, this week.');
});

it('refuses a condition that is none, unless the medal is given by hand only', function () {
    editMedal('game-on')->set('data.condition', 'none')->dispatch('save-engagement-medal')->assertHasErrors(['data.condition']);
});

it('counts the members with any tier of a medal in tiers in its figures', function () {
    $voter = EngagementMedal::query()->where('key', 'voter')->sole();
    // Given Gold by hand, without Bronze.
    EngagementMedalAward::query()->create(['user_id' => User::factory()->create()->id, 'medal_id' => $voter->id, 'tier' => 3, 'source' => 'manual', 'awarded_at' => now()]);

    editMedal('voter')->assertSeeInOrder(['Have a tier of it', '1']);
});

it('says which offered languages miss which of a medal texts, once members can see it, and leads to Translation Center', function () {
    [$first, $second] = twoTranslatedLocales();
    offerLocales([$first, $second]);
    $medal = EngagementMedal::query()->where('key', 'game-on')->sole();

    expect(editMedal('game-on')->viewData('translations')['text'])->toStartWith('Nobody sees this medal yet');

    $medal->forceFill(['status' => EngagementMedal::ACTIVE, 'name_translations' => [$first => 'A', $second => 'B'], 'description_translations' => [$first => 'C']])->save();
    $translations = editMedal('game-on')->viewData('translations');

    expect($translations['text'])->toBe('Translations: '.config("locales.supported.{$first}.native").' complete · '.config("locales.supported.{$second}.native").' missing the description.')
        ->and($translations['translate'])->toBe(TranslationCenterPage::getUrl(['locale' => $second, 'section' => 'engagement_medals', 'unit' => "engagement_medals:{$medal->id}:description"]));
});

it('previews who would have a medal switched on now, each tier of one in tiers', function () {
    $member = User::factory()->create();

    foreach (range(1, 12) as $post) {
        engagementFact($member, EngagementSignal::VoteCast, EngagementSubject::post($post));
    }

    $preview = Livewire::test(EngagementMedalPage::class, ['medal' => 'voter'])->set('tab', 'preview')->viewData('preview');

    // 12 votes: Bronze at 10, not Silver at 50.
    expect(array_column($preview['rows'], 'members'))->toBe([1, 0, 0, 0, 0])
        ->and($preview['rows'][0]['label'])->toBe('Bronze · 10');

    expect(Livewire::test(EngagementMedalPage::class, ['medal' => 'bug-hunter'])->set('tab', 'preview')->viewData('preview')['byHand'])->toBeTrue();

    // Its window not open yet: it gives nobody until it is.
    EngagementMedal::query()->where('key', 'voter')->update(['available_from' => now()->addDay()->startOfDay()]);
    $closed = Livewire::test(EngagementMedalPage::class, ['medal' => 'voter'])->set('tab', 'preview')->viewData('preview');

    expect($closed['rows'])->toBe([])
        ->and($closed['error'])->toBe('Its window opens on '.now()->addDay()->format('j M Y').': switched on, it gives nobody until then.');
});

it('stores a medal picture the moment it is chosen, a tier its own, and releases one removed', function () {
    Storage::fake('public');
    $medal = EngagementMedal::query()->where('key', 'game-on')->sole();

    $page = editMedal('game-on')->set('tab', 'artwork')
        ->assertSee('Placeholder')
        ->set('artUploads.0', UploadedFile::fake()->image('game-on.png', 256, 256))
        ->assertHasNoErrors()
        ->assertDispatched('rg-admin-toast', message: 'Picture saved.', tone: 'success')
        ->assertSee('game-on.png');

    $asset = MediaAsset::query()->find($medal->fresh()->art_asset_id);

    expect($asset)->kind->toBe(MediaKind::Medal);

    $page->call('removeArt', 0);

    expect($medal->fresh()->art_asset_id)->toBeNull()
        ->and($asset->fresh()->trashed())->toBeTrue();

    $voter = EngagementMedal::query()->where('key', 'voter')->sole();
    editMedal('voter')->set('tab', 'artwork')->assertSee('Diamond')->set('artUploads.3', UploadedFile::fake()->image('gold.png', 256, 256))->assertHasNoErrors();

    expect($voter->tiers()->where('position', 3)->value('art_asset_id'))->not->toBeNull()
        ->and($voter->fresh()->art_asset_id)->toBeNull();
});

it('refuses a picture smaller than 256 square', function () {
    Storage::fake('public');

    editMedal('game-on')->set('tab', 'artwork')->set('artUploads.0', UploadedFile::fake()->image('tiny.png', 40, 40))->assertHasErrors(['artUploads.0']);

    expect(EngagementMedal::query()->where('key', 'game-on')->value('art_asset_id'))->toBeNull();
});

it('releases the pictures of tiers a medal no longer has', function () {
    Storage::fake('public');
    $voter = EngagementMedal::query()->where('key', 'voter')->sole();
    editMedal('voter')->set('tab', 'artwork')->set('artUploads.2', UploadedFile::fake()->image('silver.png', 256, 256))->assertHasNoErrors();
    $asset = MediaAsset::query()->find($voter->tiers()->where('position', 2)->value('art_asset_id'));

    editMedal('voter')->set('data.type', 'once')->dispatch('save-engagement-medal')->assertHasNoErrors();

    expect($voter->tiers()->count())->toBe(0)
        ->and($asset->fresh()->trashed())->toBeTrue();
});

it('refuses a file that is no picture', function () {
    Storage::fake('public');

    editMedal('game-on')->set('tab', 'artwork')->set('artUploads.0', UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'))->assertHasErrors(['artUploads.0']);

    expect(EngagementMedal::query()->where('key', 'game-on')->value('art_asset_id'))->toBeNull();
});

it('opens a medal linked by its id at its key', function () {
    $medal = EngagementMedal::query()->where('key', 'game-on')->sole();

    Livewire::test(EngagementMedalPage::class, ['medal' => (string) $medal->id])->assertRedirect(EngagementMedalPage::getUrl(['medal' => 'game-on']));
});

it('is for administrators', function () {
    $this->actingAs(User::factory()->moderator()->create());

    $this->get(EngagementMedalsPage::getUrl())->assertForbidden();
    $this->get(EngagementMedalPage::getUrl(['medal' => 'game-on']))->assertForbidden();
});
