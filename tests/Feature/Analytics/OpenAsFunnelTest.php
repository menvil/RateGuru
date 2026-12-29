<?php

use App\Enums\AnalyticsStep;
use App\Enums\FunnelStart;
use App\Enums\TrafficChannel;
use App\Enums\TrafficDevice;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Livewire\Admin\FunnelEditor;
use App\Models\Funnel;
use App\Models\Post;
use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Models\User;
use App\Queries\Analytics\FunnelQuery;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelAudience;
use Carbon\CarbonImmutable;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * A card or a row of another tab of Analytics opened as a funnel: Overview's
 * Acquisition funnel, Site engagement's Registration funnel by its landing,
 * and a campaign's row — the editor of a new funnel with their steps in
 * order, of the people the tab is narrowed to, nothing saved until Save.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00'));
    config(['analytics.funnels.enabled' => true]);
    $this->actingAs(User::factory()->admin()->create());
    $this->source = TrafficSource::factory()->create(['name' => 'PopAds']);
    $this->campaign = TrafficCampaign::factory()->create(['source_id' => $this->source->id, 'name' => 'US popunder']);
    cameAndDid('ann', '20 10:00', [AnalyticsStep::Arrived], visit: ['channel' => TrafficChannel::Network, 'source_id' => $this->source->id, 'campaign_id' => $this->campaign->id, 'click_hash' => hash('sha256', 'ann'), 'source_key' => 'paid:'.$this->source->id, 'campaign_key' => 'paid:'.$this->campaign->id]);
    fillAnalyticsRollup();
    readMoments();
});

/** The editor as the page opens it. */
function editorOf(Testable $page): Testable
{
    $data = $page->viewData('data');

    return Livewire::test(FunnelEditor::class, ['build' => $data['building'], 'period' => $data['period'], 'from' => $data['from'], 'to' => $data['to'], 'who' => $data['builtFor']]);
}

/** The steps drafted, by their type. */
function draftedSteps(Testable $editor): array
{
    return array_column($editor->get('steps'), 'type');
}

it('opens the Acquisition funnel as one, of the source, campaign and device chosen', function () {
    $page = Livewire::withQueryParams(['period' => '30d', 'source' => 'paid:'.$this->source->id, 'campaign' => 'paid:'.$this->campaign->id, 'device' => 'mobile'])->test(GrowthAnalyticsPage::class)->call('load')
        ->assertSeeHtml('data-testid="analytics-acquisition-as-funnel"')
        ->call('openAsFunnel', 'acquisition')
        ->assertSet('tab', 'funnels')->assertSet('build', 'as-acquisition')->assertSet('period', '30d')->assertSeeLivewire(FunnelEditor::class);

    $editor = editorOf($page)->assertSet('name', 'Acquisition')->assertSet('window', 'week')->assertSet('order', 'in_order')->assertSee('From the Acquisition funnel');
    expect(draftedSteps($editor))->toBe(['landed', 'game_started', 'game_finished', 'signed_up', 'confirmed', 'activated'])
        ->and($editor->get('audience'))->toMatchArray(['source' => 'paid:'.$this->source->id, 'campaign' => 'paid:'.$this->campaign->id, 'device' => 'mobile', 'new_only' => ''])
        ->and(Funnel::query()->where('name', 'Acquisition')->exists())->toBeFalse();

    $editor->call('save')->assertHasNoErrors();
    expect(Funnel::query()->where('name', 'Acquisition')->sole()->counts()->audience->device)->toBe(TrafficDevice::Mobile);
});

it('opens the Registration funnel as one, of who landed where it is narrowed to', function (string $landing, array $who) {
    $post = Post::factory()->published()->create(['title' => 'Cats'])->id;
    $landing = str_replace('{post}', (string) $post, $landing);
    $page = Livewire::withQueryParams(['tab' => 'engagement', 'period' => '30d', 'landing' => $landing])->test(GrowthAnalyticsPage::class)->call('load')
        ->assertSeeHtml('data-testid="analytics-registration-as-funnel"')->call('openAsFunnel', 'registration');

    $editor = editorOf($page)->assertSet('name', 'Registration');
    expect(draftedSteps($editor))->toBe(['landed', 'auth_opened', 'signed_up', 'confirmed', 'activated'])
        ->and($editor->get('audience'))->toMatchArray(array_map(fn (string $value): string => str_replace('{post}', (string) $post, $value), $who))
        ->and((bool) $editor->get('audience.new_only'))->toBeTrue();
})->with([
    'anywhere' => ['', ['landing' => '', 'landing_id' => '']],
    'the feed' => ['feed', ['landing' => 'feed', 'landing_id' => '']],
    'one post' => ['post:{post}', ['landing' => 'post', 'landing_id' => '{post}']],
    'other pages' => ['other', ['landing' => 'other', 'landing_id' => '']],
]);

it('says that a game’s page is a landing of its own in a funnel, where the card counts it with the other pages', function (string $landing, bool $says) {
    $editor = editorOf(Livewire::withQueryParams(['tab' => 'engagement', 'period' => '30d', 'landing' => $landing])->test(GrowthAnalyticsPage::class)->call('load')->call('openAsFunnel', 'registration'));

    expect(str_contains($editor->get('origin'), 'without a game’s pages'))->toBe($says);
})->with(['other pages' => ['other', true], 'the feed' => ['feed', false], 'anywhere' => ['', false]]);

it('opens a campaign’s row as a funnel of its people, named after it', function () {
    $page = Livewire::withQueryParams(['tab' => 'campaigns', 'period' => '30d', 'device' => 'mobile'])->test(GrowthAnalyticsPage::class)->call('load')
        ->call('openAsFunnel', 'campaign', 'paid:'.$this->campaign->id);

    $editor = editorOf($page)->assertSet('name', 'US popunder → sign-up')->assertSet('window', 'day')->assertSee('From Campaigns');
    expect(draftedSteps($editor))->toBe(['landed', 'post_opened', 'voted', 'signed_up'])
        ->and($editor->get('audience'))->toMatchArray(['source' => '', 'campaign' => 'paid:'.$this->campaign->id, 'device' => 'mobile']);
});

it('offers the funnel on each campaign’s row alone', function () {
    $page = Livewire::withQueryParams(['tab' => 'campaigns', 'period' => '30d'])->test(GrowthAnalyticsPage::class)->call('load')->assertSeeHtml('Funnel for US popunder');
    config(['analytics.funnels.enabled' => false]);
    Livewire::withQueryParams(['tab' => 'campaigns', 'period' => '30d'])->test(GrowthAnalyticsPage::class)->call('load')->assertDontSee('Funnel for US popunder')
        ->call('openAsFunnel', 'campaign', 'paid:'.$this->campaign->id)->assertSet('tab', 'campaigns')->assertSet('build', '');
});

it('opens nothing for what isn’t a way into a funnel', function (mixed $start, mixed $campaign) {
    Livewire::withQueryParams(['period' => '30d'])->test(GrowthAnalyticsPage::class)->call('load')
        ->call('openAsFunnel', $start, $campaign)->assertSet('tab', 'overview')->assertSet('build', '')->assertSet('builtFor', []);
})->with([
    'another start' => ['orders', null],
    'a list' => [['acquisition'], null],
    'a campaign not named' => ['campaign', null],
    'a campaign no visit could carry' => ['campaign', 'x'],
]);

it('keeps in the address whom the funnel is of, lets go of what it can’t read, and of all of it once the editor closes', function () {
    $address = ['tab' => 'funnels', 'build' => 'as-acquisition'];
    $open = fn (array $more): Testable => Livewire::withQueryParams([...$address, ...$more])->test(GrowthAnalyticsPage::class)->call('load');

    $open(['for' => ['device' => 'mobile']])->assertSet('builtFor', ['device' => 'mobile'])->call('closeFunnelEditor')->assertSet('build', '')->assertSet('builtFor', []);
    $open(['for' => ['device' => 'fridge']])->assertSet('builtFor', [])->assertSeeLivewire(FunnelEditor::class);
    $open(['for' => 'mobile'])->assertSet('builtFor', []);
    $open(['build' => 'new', 'for' => ['device' => 'mobile']])->assertSet('builtFor', []);
    $open(['build' => 'as-orders'])->assertSet('build', '');
});

it('opens the same funnel again from the address it leaves, whomever it is of', function () {
    $address = Livewire::withQueryParams(['tab' => 'engagement', 'period' => '30d', 'source' => 'reddit:organic', 'landing' => 'feed'])->test(GrowthAnalyticsPage::class)->call('load')
        ->call('openAsFunnel', 'registration')->get('builtFor');

    expect($address)->toBe(['source' => 'reddit:organic', 'landing' => 'feed', 'new_only' => '1']);
    // As a browser sends it back: every value a text.
    $page = Livewire::withQueryParams(['tab' => 'funnels', 'build' => 'as-registration', 'for' => array_map(strval(...), $address)])->test(GrowthAnalyticsPage::class)->call('load')->assertSet('builtFor', $address);
    expect(editorOf($page)->get('audience'))->toMatchArray(['source' => 'reddit:organic', 'landing' => 'feed'])
        ->and((bool) editorOf($page)->get('audience.new_only'))->toBeTrue();
});

it('counts whoever signed up with Google from the sign-in form, as the card does', function () {
    cameAndDid('gil', '21 10:00', [AnalyticsStep::Arrived, AnalyticsStep::AuthOpened, AnalyticsStep::SocialStarted, AnalyticsStep::SignedUp, AnalyticsStep::Confirmed]);
    $steps = FunnelStart::Registration->definition(new FunnelAudience);

    expect(app(FunnelQuery::class)->figures($steps, AnalyticsPeriod::read('30d', null, null, CarbonImmutable::now(), 90, 90))?->people)->toBe([2, 1, 1, 1, 0]);
});

it('cuts a campaign’s name that leaves no room for the rest, so the funnel can be saved', function () {
    $this->campaign->update(['name' => str_repeat('long name ', 15).'end']);
    $page = Livewire::withQueryParams(['tab' => 'campaigns', 'period' => '30d'])->test(GrowthAnalyticsPage::class)->call('load')->call('openAsFunnel', 'campaign', 'paid:'.$this->campaign->id);

    $editor = editorOf($page);
    expect($editor->get('name'))->toEndWith('… → sign-up');
    $editor->call('save')->assertHasNoErrors();
});

it('names another of the same kind apart', function () {
    keptFunnel('Acquisition');
    $page = Livewire::withQueryParams(['period' => '30d'])->test(GrowthAnalyticsPage::class)->call('load')->call('openAsFunnel', 'acquisition');

    editorOf($page)->assertSet('name', 'Acquisition 2');
});
