<?php

use App\Enums\PersonaTemperament;
use App\Livewire\Profile\ProfilePage;
use App\Models\PersonaProfile;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\Report;
use App\Models\User;
use App\Support\Settings\ProjectSettingsManager;
use Database\Seeders\DefaultRatingConfigurationSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

it('fails profile page component for missing username', function () {
    expectLivewireModelNotFound(ProfilePage::class, ['username' => 'missing_user']);
});

it('renders selected user in profile page component', function () {
    User::factory()->create([
        'name' => 'Ivan Chef',
        'username' => 'chef_ivan',
    ]);

    Livewire::test(ProfilePage::class, ['username' => 'chef_ivan'])
        ->assertSee('chef_ivan')
        ->assertSee('Ivan Chef');
});

it('renders profile header section', function () {
    User::factory()->create([
        'username' => 'chef_ivan',
    ]);

    Livewire::test(ProfilePage::class, ['username' => 'chef_ivan'])
        ->assertSee('data-testid="profile-header"', false);
});

it('renders user avatar on profile page', function () {
    Storage::fake('public');

    User::factory()->withAvatar(path: 'avatars/chef_ivan.jpg')->create([
        'username' => 'chef_ivan',
    ]);

    $html = Livewire::test(ProfilePage::class, ['username' => 'chef_ivan'])->html();

    expect($html)
        ->toContain('data-testid="profile-avatar"')
        ->toContain(Storage::disk('public')->url('avatars/chef_ivan.jpg'));
});

it('loads the profile\'s avatar at once, as the header it heads is above the fold', function () {
    Storage::fake('public');

    User::factory()->withAvatar(path: 'avatars/chef_ivan.jpg')->create(['username' => 'chef_ivan']);

    $avatar = livewireDom(Livewire::test(ProfilePage::class, ['username' => 'chef_ivan']))
        ->query('//*[@data-testid="profile-avatar"]//img')->item(0);

    expect($avatar?->getAttribute('loading'))->toBe('eager');
});

it('renders avatar fallback when user has no avatar asset', function () {
    User::factory()->create([
        'username' => 'chef_ivan',
        'avatar_asset_id' => null,
    ]);

    Livewire::test(ProfilePage::class, ['username' => 'chef_ivan'])
        ->assertSee('data-testid="profile-avatar"', false);
});

it('renders username and display name on profile page', function () {
    User::factory()->create([
        'name' => 'Ivan Chef',
        'username' => 'chef_ivan',
        'email' => 'ivan@example.test',
    ]);

    Livewire::test(ProfilePage::class, ['username' => 'chef_ivan'])
        ->assertSee('data-testid="profile-identity"', false)
        ->assertSee('Ivan Chef')
        ->assertSee('@chef_ivan')
        ->assertDontSee('ivan@example.test');
});

it('renders username when display name is empty', function () {
    User::factory()->create([
        'name' => '',
        'username' => 'chef_ivan',
    ]);

    Livewire::test(ProfilePage::class, ['username' => 'chef_ivan'])
        ->assertSee('@chef_ivan')
        ->assertSee('chef_ivan');
});

it('renders public user stats on profile page', function () {
    $user = User::factory()->create([
        'username' => 'chef_ivan',
    ]);

    Post::factory()->for($user)->published()->create([
        'upvotes_count' => 5,
        'comments_count' => 2,
    ]);

    Post::factory()->for($user)->published()->create([
        'upvotes_count' => 3,
        'comments_count' => 1,
    ]);

    Post::factory()->for($user)->hidden()->create([
        'title' => 'Hidden stats trap',
        'upvotes_count' => 999999,
        'comments_count' => 999999,
    ]);

    Livewire::test(ProfilePage::class, ['username' => 'chef_ivan'])
        ->assertSee('data-testid="profile-stats"', false)
        ->assertSee('Posts')
        ->assertSee('2')
        ->assertDontSee('999999')
        ->assertDontSee('Hidden stats trap');
});

it('renders user published posts grid on profile page', function () {
    $user = User::factory()->create([
        'username' => 'chef_ivan',
    ]);

    Post::factory()->for($user)->published()->create([
        'title' => 'Published sample post',
    ]);

    Livewire::test(ProfilePage::class, ['username' => 'chef_ivan'])
        ->assertSee('data-testid="profile-posts-grid"', false)
        ->assertSee('Published sample post');
});

it('renders profile posts as full feed post cards with the same controls as the feed', function () {
    $user = User::factory()->create([
        'username' => 'chef_ivan',
    ]);

    Post::factory()->for($user)->published()->create([
        'title' => 'Published sample post',
    ]);

    Livewire::test(ProfilePage::class, ['username' => 'chef_ivan'])
        ->assertSee('data-testid="post-card"', false)
        ->assertSee('data-testid="post-card-voting"', false);
});

it('renders active rating groups on profile post cards', function () {
    $user = User::factory()->create(['username' => 'profile_author']);
    Post::factory()->for($user)->published()->create();
    $group = RatingGroup::factory()->create(['key' => 'confidence', 'label' => 'Confidence']);
    RatingOption::factory()->count(2)->for($group, 'group')->create();

    Livewire::test(ProfilePage::class, ['username' => $user->username])
        ->assertSee('data-testid="post-card-rating-confidence"', false);
});

it('renders generic profile copy', function () {
    $user = User::factory()->create([
        'username' => 'alice',
    ]);

    Post::factory()->for($user)->published()->create([
        'title' => 'Generic profile post',
        'image_asset_id' => null,
    ]);

    $this->get(route('profile.show', $user->username))
        ->assertOk()
        ->assertSee('Posts')
        ->assertSee('Generic profile post')
        ->assertDontSee('Dishes')
        ->assertDontSee('Food')
        ->assertDontSee('Food image');
});

it('renders empty state when user has no published posts', function () {
    User::factory()->create([
        'username' => 'chef_ivan',
    ]);

    Livewire::test(ProfilePage::class, ['username' => 'chef_ivan'])
        ->assertSee('No published posts yet');
});

it('only shows published posts on profile page', function () {
    $user = User::factory()->create([
        'username' => 'chef_ivan',
    ]);

    Post::factory()->for($user)->published()->create([
        'title' => 'Published post',
    ]);

    Post::factory()->for($user)->pending()->create([
        'title' => 'Pending post',
    ]);

    Post::factory()->for($user)->hidden()->create([
        'title' => 'Hidden post',
    ]);

    Post::factory()->for($user)->rejected()->create([
        'title' => 'Rejected post',
    ]);

    Livewire::test(ProfilePage::class, ['username' => 'chef_ivan'])
        ->assertSee('Published post')
        ->assertDontSee('Pending post')
        ->assertDontSee('Hidden post')
        ->assertDontSee('Rejected post');
});

it('does not show other users posts on profile page', function () {
    $profileUser = User::factory()->create(['username' => 'chef_ivan']);
    $otherUser = User::factory()->create(['username' => 'other']);

    Post::factory()->for($profileUser)->published()->create(['title' => 'Own post']);
    Post::factory()->for($otherUser)->published()->create(['title' => 'Other post']);

    Livewire::test(ProfilePage::class, ['username' => 'chef_ivan'])
        ->assertSee('Own post')
        ->assertDontSee('Other post');
});

it('shows edit profile link to profile owner', function () {
    $user = User::factory()->create([
        'username' => 'chef_ivan',
    ]);

    Livewire::actingAs($user)
        ->test(ProfilePage::class, ['username' => 'chef_ivan'])
        ->assertSee('Edit profile')
        ->assertSee('data-testid="edit-profile-link"', false)
        ->assertSee(route('profile.edit'), false);
});

it('does not show edit profile link to other users', function () {
    User::factory()->create(['username' => 'chef_ivan']);
    $viewer = User::factory()->create(['username' => 'viewer']);

    Livewire::actingAs($viewer)
        ->test(ProfilePage::class, ['username' => 'chef_ivan'])
        ->assertDontSee('Edit profile')
        ->assertDontSee('data-testid="edit-profile-link"', false);
});

it('does not show edit profile link to guest', function () {
    User::factory()->create(['username' => 'chef_ivan']);

    Livewire::test(ProfilePage::class, ['username' => 'chef_ivan'])
        ->assertDontSee('Edit profile')
        ->assertDontSee('data-testid="edit-profile-link"', false);
});

it('shows report user placeholder to authenticated non owner', function () {
    User::factory()->create([
        'username' => 'chef_ivan',
    ]);

    $viewer = User::factory()->create([
        'username' => 'viewer',
    ]);

    Livewire::actingAs($viewer)
        ->test(ProfilePage::class, ['username' => 'chef_ivan'])
        ->assertSee('data-testid="report-user-button"', false);
});

it('does not show report user placeholder to an account whose sanction took reporting away', function (string $state) {
    User::factory()->create(['username' => 'chef_ivan']);

    Livewire::actingAs(User::factory()->{$state}()->create())
        ->test(ProfilePage::class, ['username' => 'chef_ivan'])
        ->assertDontSee('data-testid="report-user-button"', false);
})->with(['limited', 'banned', 'shadowbanned']);

it('does not show report user placeholder to profile owner', function () {
    $owner = User::factory()->create(['username' => 'chef_ivan']);

    Livewire::actingAs($owner)
        ->test(ProfilePage::class, ['username' => 'chef_ivan'])
        ->assertDontSee('data-testid="report-user-button"', false);
});

it('does not show report user placeholder to guest', function () {
    User::factory()->create(['username' => 'chef_ivan']);

    Livewire::test(ProfilePage::class, ['username' => 'chef_ivan'])
        ->assertDontSee('data-testid="report-user-button"', false);
});

it('does not create reports from report user placeholder', function () {
    User::factory()->create([
        'username' => 'chef_ivan',
    ]);

    $viewer = User::factory()->create([
        'username' => 'viewer',
    ]);

    Livewire::actingAs($viewer)
        ->test(ProfilePage::class, ['username' => 'chef_ivan'])
        ->assertSee('Report user');

    expect(Report::query()->count())->toBe(0);
});

/*
 * A Persona's public profile is anyone's: the same page, its display name,
 * bio and avatar — and none of what Content Studio keeps about it.
 */
it('shows a persona\'s public profile like anyone\'s, and nothing Content Studio keeps', function () {
    Storage::fake('public');

    $persona = User::factory()->persona()->withAvatar(path: 'avatars/night_owl.jpg')->create([
        'username' => 'night_owl',
        'name' => 'Night Owl',
        'display_name' => 'Night Owl',
        'bio' => 'Up late, every night.',
    ]);
    PersonaProfile::factory()->create([
        'user_id' => $persona->id,
        'languages' => ['zh', config('locales.default')],
        'favourite_emoji' => ['🦘'],
        'temperament' => PersonaTemperament::Horny,
    ]);

    $html = $this->get('/u/night_owl')->assertOk()->getContent();

    expect($html)
        ->toContain('Night Owl')
        ->toContain('Up late, every night.')
        ->toContain(Storage::disk('public')->url('avatars/night_owl.jpg'));

    foreach (['persona.invalid', '🦘', 'Horny'] as $internal) {
        expect($html)->not->toContain($internal);
    }
});

it('shows a persona without an avatar by its initials, as anyone', function () {
    User::factory()->persona()->create(['username' => 'night_owl', 'name' => 'Night Owl', 'display_name' => 'Night Owl']);

    expect(Livewire::test(ProfilePage::class, ['username' => 'night_owl'])->html())
        ->toContain('data-testid="profile-avatar"')
        ->not->toContain('<img');
});

it('reads every card\'s ratings at once, however many posts the profile shows', function () {
    $this->seed(DefaultRatingConfigurationSeeder::class);
    $author = User::factory()->create(['username' => 'night_owl']);
    $viewer = User::factory()->create();

    $queriesOn = function (int $cards) use ($author, $viewer): int {
        Post::query()->forceDelete();
        Post::factory()->count($cards)->published()->for($author)->create();
        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            if (str_contains(str_replace(['"', '`'], '', $query->sql), 'from rating_votes')) {
                $queries++;
            }
        });

        Livewire::actingAs($viewer)->test(ProfilePage::class, ['username' => 'night_owl']);

        return $queries;
    };

    expect($queriesOn(2))->toBe($queriesOn(6));
});

it('counts the profile\'s posts once: the stats take the total of the tab that lists them', function (string $tab) {
    $author = User::factory()->create(['username' => 'night_owl']);
    Post::factory()->count(3)->published()->for($author)->create();
    Post::factory()->published()->create()->saves()->create(['user_id' => $author->id]);
    $settings = ProjectSettings::query()->find(1) ?? ProjectSettings::factory()->create();
    $settings->forceFill(['feature_flags' => [...($settings->feature_flags ?? []), 'show_saved_posts' => true]])->save();
    app(ProjectSettingsManager::class)->flush();

    $counts = [];
    DB::listen(function (QueryExecuted $query) use (&$counts): void {
        $sql = str_replace(['"', '`'], '', $query->sql);

        if (preg_match('/^select count\(\*\) as aggregate from (posts|post_saves)\b/', $sql, $match) === 1) {
            $counts[$match[1]] = ($counts[$match[1]] ?? 0) + 1;
        }
    });

    $page = Livewire::actingAs($author)->withQueryParams(['tab' => $tab])->test(ProfilePage::class, ['username' => 'night_owl']);

    // Two counts — the member's posts, their saved posts — each once, whichever tab is open: the open tab's by
    // its list, the other by the stats.
    expect(array_sum($counts))->toBe(2)
        ->and($page->get('stats')->publicPostsCount)->toBe(3)
        ->and($page->get('stats')->savedPostsCount)->toBe(1);
})->with(['posts', 'saved']);
