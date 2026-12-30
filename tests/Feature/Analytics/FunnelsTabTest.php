<?php

use App\Enums\AnalyticsStep;
use App\Enums\BuiltInGoal;
use App\Enums\FunnelStepType;
use App\Enums\FunnelTemplate;
use App\Enums\FunnelWindow;
use App\Enums\UserRole;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Livewire\Admin\FunnelEditor;
use App\Livewire\Admin\FunnelList;
use App\Livewire\Admin\FunnelPreview;
use App\Models\AnalyticsRollupState;
use App\Models\EngagementMedal;
use App\Models\Funnel;
use App\Models\Post;
use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Models\User;
use App\Support\Analytics\Funnels\FunnelStep;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;

/*
 * Analytics → Funnels: the tab, there only while it is switched on; the list
 * of the funnels administrators saved, the site's own goals and what was
 * archived, each with what it counts in words and its figures, read a few at
 * a time after the list is drawn and kept for everyone; the editor a funnel
 * is built, copied and changed in, saying beside a step what is wrong with
 * it, asking before anything typed is lost, and saving only at the version it
 * was drawn from; and nobody but who may open Analytics.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00'));
    config(['analytics.funnels.enabled' => true, 'analytics.row_min_denominator' => 3]);
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
    readMoments();
});

/** Four people of the first days of November, three of whom opened a post and one signed up. */
function funnelPeople(string $day = '10', int $from = 1): void
{
    foreach (range($from, $from + 3) as $n => $person) {
        moment($person, AnalyticsStep::Arrived, $day.' 10:00');

        if ($n < 3) {
            moment($person, AnalyticsStep::PostOpened, $day.' 10:05', ['subject' => 7]);
        }

        if ($n < 1) {
            moment($person, AnalyticsStep::SignedUp, $day.' 10:10');
        }
    }
}

/** The list over some days, its figures not read yet. */
function funnelList(array $with = []): mixed
{
    return Livewire::test(FunnelList::class, ['period' => '', 'from' => '2026-11-08', 'to' => '2026-11-14', 'only' => '', ...$with]);
}

/** Every figure of the list read, as the browser asks for them one request after another. */
function readFunnelList(mixed $list): mixed
{
    for ($requests = 0; $list->viewData('waiting') > 0; $requests++) {
        expect($requests)->toBeLessThan(60);
        $list->call('readNext');
    }

    return $list;
}

/** The cells of the funnel with this name. */
function funnelCells(mixed $list, string $name): array
{
    return collect([...$list->viewData('own'), ...collect($list->viewData('builtInGroups'))->flatMap(fn (array $group): array => $group['rows'])->all(), ...$list->viewData('archivedRows')])->firstWhere('name', $name)['figures'];
}

function funnelEditor(string $build = 'new'): mixed
{
    return Livewire::test(FunnelEditor::class, ['build' => $build, 'period' => '30d']);
}

/** The name one of the fields of the editor's steps is bound by, the first step 0. */
function stepPath(mixed $editor, int $at, string $field): string
{
    return 'steps.'.$editor->get('keys')[$at].'.'.$field;
}

/** @return list<string> what the editor's steps are, in their order */
function stepTypes(mixed $editor): array
{
    return array_map(fn (string $key): string => $editor->get('steps')[$key]['type'], $editor->get('keys'));
}

it('is on the strip and opens only while it is switched on', function () {
    $tabs = fn (): array => collect(Livewire::withQueryParams(['tab' => 'funnels', 'build' => 'new', 'only' => 'goals'])->test(GrowthAnalyticsPage::class)->viewData('tabs'))->pluck('label')->all();
    $page = fn (array $query = []): mixed => Livewire::withQueryParams(['tab' => 'funnels', ...$query])->test(GrowthAnalyticsPage::class);

    expect($tabs())->toContain('Funnels');
    $page(['build' => 'new', 'only' => 'goals'])->assertSet('tab', 'funnels')->assertSet('build', 'new')->assertSet('only', 'goals');

    config(['analytics.funnels.enabled' => false]);

    expect($tabs())->not->toContain('Funnels');
    $page(['build' => 'new', 'only' => 'goals'])->assertSet('tab', 'overview')->assertSet('build', '')->assertSet('only', '');
});

it('keeps in the address only what it can open, and opens nothing for a funnel that isn’t there', function () {
    $goal = Funnel::query()->where('built_in', BuiltInGoal::cases()[0])->sole()->id;
    $mine = keptFunnel('Mine')->id;
    $broken = keptFunnel('From a later version', attributes: ['definition' => ['steps' => [['type' => 'teleported']]]])->id;
    $opens = function (string $build): array {
        $page = Livewire::withQueryParams(['tab' => 'funnels', 'build' => $build])->test(GrowthAnalyticsPage::class)->call('load');

        return [$page->get('build'), $page->viewData('data')['building']];
    };

    expect($opens('everything'))->toBe(['', ''])
        ->and($opens('from-nothing'))->toBe(['', ''])
        ->and($opens('from-duelist'))->toBe(['from-duelist', 'from-duelist'])
        ->and($opens((string) $mine))->toBe([(string) $mine, (string) $mine])
        ->and($opens('copy-'.$goal))->toBe(['copy-'.$goal, 'copy-'.$goal])
        // The site's own goals are copied, never changed; one that can't be read is neither.
        ->and($opens((string) $goal))->toBe([(string) $goal, ''])
        ->and($opens((string) $broken))->toBe([(string) $broken, ''])
        ->and($opens('999999'))->toBe(['999999', '']);
});

it('lists what administrators saved, the latest first, and reads its figures after it is drawn', function () {
    funnelPeople('10');
    funnelPeople('02', from: 11);
    funnelPeople('03', from: 21);
    keptFunnel('To an account');
    keptFunnel('Reads a post', [FunnelStepType::Landed, FunnelStepType::PostOpened], ['is_goal' => true]);

    $list = funnelList()->assertSeeInOrder(['Reads a post', 'To an account', 'Built-in goals · 18'])->assertSee('Counting…')->assertDontSee('Signed up in');

    expect(array_column($list->viewData('own'), 'name'))->toBe(['Reads a post', 'To an account'])
        ->and(funnelCells($list, 'To an account'))->toBe(['state' => 'reading'])
        // Each funnel in the period and in the one before it.
        ->and($list->viewData('waiting'))->toBe(4);

    readFunnelList($list)->assertDontSee('Counting…')->assertSee('Figures read 12:00 UTC');

    expect(funnelCells($list, 'To an account'))->toBe(['state' => 'read', 'entered' => '4', 'converted' => '1', 'share' => '25.0%', 'change' => ['text' => 'The same', 'tone' => '']])
        ->and(funnelCells($list, 'Reads a post'))->toMatchArray(['converted' => '3', 'share' => '75.0%']);
});

it('shows at once what was read before, for whoever asks, and reads it all again on Refresh', function () {
    funnelPeople('10');
    keptFunnel('To an account');
    readFunnelList(funnelList());

    $this->actingAs(User::factory()->admin()->create());
    $again = funnelList();

    expect($again->viewData('waiting'))->toBe(0)->and(funnelCells($again, 'To an account'))->toMatchArray(['entered' => '4']);

    // Four more since: only Refresh reads them before what is kept is old.
    funnelPeople('11', from: 31);
    $this->travel(2)->minutes();

    expect(funnelCells(readFunnelList(funnelList()), 'To an account'))->toMatchArray(['entered' => '4'])
        ->and(funnelCells(readFunnelList($again->call('refreshFigures')), 'To an account'))->toMatchArray(['entered' => '8']);
    $again->assertSee('Figures read 12:02 UTC');
});

it('compares the same days with those each period is compared with, whichever was read first', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-07 12:00:00'));
    readMoments();
    config(['analytics.row_min_denominator' => 1]);
    moment(1, AnalyticsStep::Arrived, CarbonImmutable::parse('2026-12-02 10:00'));
    moment(1, AnalyticsStep::SignedUp, CarbonImmutable::parse('2026-12-02 10:05'));
    // Of the two before it, one is of the month before alone, the other of the week before alone.
    moment(2, AnalyticsStep::Arrived, CarbonImmutable::parse('2026-11-03 10:00'));
    moment(3, AnalyticsStep::Arrived, CarbonImmutable::parse('2026-11-25 10:00'));
    moment(3, AnalyticsStep::SignedUp, CarbonImmutable::parse('2026-11-25 10:05'));
    keptFunnel('To an account', attributes: ['definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::SignedUp], FunnelWindow::Day)->toArray()]);
    $change = fn (string $period): array => funnelCells(readFunnelList(funnelList(['period' => $period, 'from' => '', 'to' => ''])), 'To an account')['change'];

    // Both are 1 to 7 December.
    expect($change('this-month'))->toBe(['text' => '+100.0 pts', 'tone' => 'up'])->and($change('7d'))->toBe(['text' => 'The same', 'tone' => '']);
});

it('goes on counting after an answer that never came or found nothing new, and offers Refresh all the while', function () {
    funnelPeople('10');
    keptFunnel('To an account');
    $list = funnelList()->assertSee('data-testid="funnels-refresh"', false);
    $next = fn (): string => str($list->html())->betweenFirst('wire:key="funnels-read-', '"')->toString();
    $asked = [$next()];

    // Whatever was read, the next request is another one.
    foreach (['refreshFigures', 'refreshFigures', 'readNext'] as $call) {
        $list->call($call);
        $asked[] = $list->viewData('waiting') === 0 ? 'done' : $next();
    }

    expect(array_unique($asked))->toHaveCount(4);
});

it('says of a funnel that can’t be counted that it can’t, on the list and in its editor, and counts it once it can', function () {
    Exceptions::fake();
    funnelPeople('10');
    $counts = keptFunnel('To an account')->definition;
    $failing = true;
    DB::listen(function (QueryExecuted $query) use (&$failing): void {
        throw_if($failing && str_contains($query->sql, 'analytics_moments'), new RuntimeException('Too slow'));
    });
    $list = readFunnelList(funnelList())->assertDontSee('Counting…')->assertDontSee('Figures read')->assertSee('data-testid="funnels-refresh"', false);
    $preview = fn (): mixed => Livewire::test(FunnelPreview::class, ['counts' => $counts, 'period' => '', 'from' => '2026-11-08', 'to' => '2026-11-14']);

    expect(funnelCells($list, 'To an account'))->toBe(['state' => 'failed']);
    $preview()->assertSee('It couldn’t be counted. It can be saved all the same.');
    Exceptions::assertReportedCount(3);

    $failing = false;
    $preview()->assertSee('4 entered, 1 got to the end');
    expect(funnelCells(readFunnelList($list->call('refreshFigures')), 'To an account'))->toMatchArray(['state' => 'read', 'entered' => '4']);
});

it('says too early while everyone still has time, and gives no share of too few', function () {
    funnelPeople('29');
    moment(9, AnalyticsStep::Arrived, '14 10:00');
    keptFunnel('To an account');

    $list = readFunnelList(funnelList(['from' => '2026-11-28', 'to' => '2026-11-30']));

    expect(funnelCells($list, 'To an account'))->toMatchArray(['entered' => '4', 'converted' => '1', 'share' => 'Too early', 'change' => ['text' => '—', 'tone' => '']])
        // One person is too few for a share.
        ->and(funnelCells(readFunnelList(funnelList(['from' => '2026-11-14', 'to' => '2026-11-14'])), 'To an account'))->toMatchArray(['entered' => '1', 'share' => '—']);
});

it('unfolds the site’s own goals, listed first of all when goals alone are asked for', function () {
    keptFunnel('Not a goal');
    keptFunnel('Mine', attributes: ['is_goal' => true]);

    $list = funnelList()->assertDontSee('Counts when')->call('toggleBuiltIn')->assertSee('For the whole site · 11')->assertSee('In a game · 7')->assertSee('Counts when');
    $goals = funnelList(['only' => 'goals'])->assertSee('Counts when')->assertDontSee('Not a goal');

    expect(collect($list->viewData('builtInGroups'))->sum(fn (array $group): int => count($group['rows'])))->toBe(count(BuiltInGoal::cases()))
        ->and(array_column($goals->viewData('own'), 'name'))->toBe(['Mine']);

    Funnel::query()->where('name', 'Mine')->delete();
    funnelList(['only' => 'goals'])->assertSee('No goals of your own');
});

it('lets go of what was kept once nothing is to be kept', function () {
    keptFunnel('To an account');
    readFunnelList(funnelList());
    expect(funnelList()->viewData('waiting'))->toBe(0);

    config(['analytics.read_cache_minutes' => 0]);
    expect(funnelList()->viewData('waiting'))->toBeGreaterThan(0);
});

it('says when the figures on screen were read, whatever was folded since', function () {
    keptFunnel('To an account');
    $list = readFunnelList(funnelList()->call('toggleBuiltIn'))->assertSee('Figures read 12:00 UTC');

    $this->travel(3)->minutes();
    Funnel::query()->whereNull('built_in')->sole()->forceFill(['definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::Commented])->toArray(), 'lock_version' => 2])->save();
    readFunnelList($list->dispatch('funnels-changed'))->assertSee('Figures read 12:00 UTC')->call('toggleBuiltIn')->assertSee('Figures read 12:03 UTC');
});

it('archives, takes out of the archive, deletes and brings back, each at the version its row was drawn at', function () {
    $funnel = keptFunnel('To an account');

    $list = funnelList()->call('archive', $funnel->id, 1)->assertDispatched('rg-admin-toast', message: '“To an account” archived')->assertSee('Archived · 1')->assertSee('No funnels saved');
    $list->call('toggleArchived')->assertSee('To an account')->assertSee('Take out of the archive');

    // Drawn before it was archived.
    $list->call('unarchive', $funnel->id, 1)->assertDispatched('rg-admin-toast', tone: 'error');
    expect($funnel->refresh()->isArchived())->toBeTrue();

    $list->call('unarchive', $funnel->id, $funnel->lock_version);
    expect($funnel->refresh()->isArchived())->toBeFalse();

    $list->call('delete', $funnel->id, $funnel->lock_version)->assertDispatched('rg-admin-toast', action: ['label' => 'Undo', 'event' => 'restore-funnel', 'params' => ['id' => $funnel->id]]);
    expect(Funnel::query()->find($funnel->id))->toBeNull();

    Livewire::withQueryParams(['tab' => 'funnels'])->test(GrowthAnalyticsPage::class)->dispatch('restore-funnel', id: $funnel->id)->assertDispatched('funnels-changed')->assertDispatched('rg-admin-toast', message: '“To an account” is back');
    expect(Funnel::query()->find($funnel->id))->not->toBeNull();

    // Switched off meanwhile, the page leaves it deleted.
    $funnel->delete();
    $page = Livewire::withQueryParams(['tab' => 'funnels'])->test(GrowthAnalyticsPage::class);
    config(['analytics.funnels.enabled' => false]);
    $page->dispatch('restore-funnel', id: $funnel->id)->assertNotDispatched('funnels-changed');
    expect($funnel->fresh()->trashed())->toBeTrue();
});

it('lists the rest when one can’t be counted, saying what is wrong with it', function () {
    funnelPeople('10');
    keptFunnel('To an account');
    keptFunnel('From a later version')->forceFill(['definition' => ['steps' => [['type' => 'teleported'], ['type' => 'landed']]]])->save();

    $list = readFunnelList(funnelList())->assertSee('It can no longer be counted');

    expect(funnelCells($list, 'From a later version'))->toBe(['state' => 'none'])
        ->and(funnelCells($list, 'To an account'))->toMatchArray(['entered' => '4']);
});

it('counts nothing while the steps of the visits are brought up to date, and keeps nothing of it', function () {
    funnelPeople('10');
    keptFunnel('To an account');
    AnalyticsRollupState::query()->update(['moments_filled_at' => null]);

    $list = funnelList()->assertSee('can be built and saved all the same')->call('readNext');
    expect(funnelCells($list, 'To an account'))->toBe(['state' => 'none'])->and($list->viewData('waiting'))->toBe(0);
    Livewire::test(FunnelPreview::class, ['counts' => Funnel::query()->where('name', 'To an account')->sole()->definition, 'period' => '30d'])->assertSee('It can’t be counted for now');

    // As the next request finds them.
    AnalyticsRollupState::query()->update(['moments_filled_at' => now()]);
    app()->forgetScopedInstances();
    expect(funnelCells(readFunnelList(funnelList()), 'To an account'))->toMatchArray(['entered' => '4']);
});

it('reads a bounded number of queries however many funnels are listed', function () {
    config(['analytics.read_cache_minutes' => 0]);
    $queries = function (): int {
        $list = funnelList();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $list->call('$refresh');
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };
    $one = fn (int $n): Funnel => keptFunnel('Funnel '.$n, [FunnelStepType::Landed, FunnelStep::of(FunnelStepType::PostOpened, ['post' => $n]), FunnelStep::of(FunnelStepType::GameStarted, ['game' => $n]), FunnelStep::of(FunnelStepType::MedalEarned, ['medal' => $n])]);
    $one(1);
    $few = $queries();
    array_map($one, range(2, 12));

    expect($queries())->toBe($few)->and($few)->toBeLessThanOrEqual(15);
});

it('builds a funnel from nothing, its steps picked, narrowed, moved and removed, and saves it', function () {
    $post = Post::factory()->published()->create(['title' => 'A quiet lake']);
    $editor = funnelEditor()->assertSee('New funnel')->assertViewHas('unsaved', false)->assertViewHas('canSave', false)->assertSet('audience.new_only', '1');

    expect(stepTypes($editor))->toBe(['landed', 'signed_up']);

    $editor->call('addStep')->set(stepPath($editor, 2, 'type'), 'post_opened')->assertViewHas('unsaved', true);
    $key = $editor->get('keys')[2];

    // Found by a word of its title or by its number, never while unpublished.
    Post::factory()->create(['title' => 'A quiet draft']);
    $editor->set('searches.'.$key, 'quiet')->assertSee('#'.$post->id.' A quiet lake')->assertDontSee('A quiet draft')
        ->set('searches.'.$key, '#'.$post->id)->assertSee('A quiet lake')
        ->set('searches.'.$key, 'no such')->assertSee('No published post matches.')
        ->call('pickPost', $key, $post->id)->assertSet(stepPath($editor, 2, 'post'), (string) $post->id)->assertSee('#'.$post->id.' A quiet lake');

    $editor->call('moveStep', $key, -1);
    expect(stepTypes($editor))->toBe(['landed', 'post_opened', 'signed_up'])->and($editor->get('keys')[1])->toBe($key);

    // Past the ends, by more than one, or of a step that isn't there: nothing moves.
    $editor->call('moveStep', $editor->get('keys')[0], -1)->call('moveStep', $key, 5)->call('moveStep', 'nothing', 1);
    expect(stepTypes($editor))->toBe(['landed', 'post_opened', 'signed_up']);

    $editor->set('window', 'day')->set('audience.device', 'mobile')->set('goal', true)->assertSee('New goal')
        ->call('save')->assertHasErrors('name')
        ->set('name', '  Ad to   sign-up ')->assertHasNoErrors()->assertViewHas('canSave', true)
        ->call('save')->assertHasNoErrors()->assertDispatched('funnel-saved', message: '“Ad to sign-up” saved');

    expect(Funnel::query()->where('name', 'Ad to sign-up')->sole())
        ->definition->toBe(['steps' => [['type' => 'landed'], ['type' => 'post_opened', 'post' => $post->id], ['type' => 'signed_up']], 'order' => 'in_order', 'window' => 'day', 'audience' => ['device' => 'mobile', 'new_only' => true]])
        ->is_goal->toBeTrue()
        ->created_by_user_id->toBe($this->admin->id);
});

it('says beside a step what is wrong with it, and saves nothing until it is right', function () {
    $editor = funnelEditor()->set('name', 'Mine')->assertViewHas('wrong', [null, null])->assertViewHas('canSave', true);
    $editor->set(stepPath($editor, 1, 'type'), 'flow_step');

    expect($editor->viewData('wrong'))->toBe([null, 'Pick a step of the game’s flow.'])->and($editor->viewData('counts'))->toBeNull();
    $editor->assertViewHas('canSave', false)->assertSee('What it counts is shown once the steps are right.')
        ->call('save')->assertHasErrors('steps.1');

    // Said once more by nothing when it is right.
    $editor->set(stepPath($editor, 1, 'type'), 'signed_up')->assertHasNoErrors()->assertViewHas('wrong', [null, null]);
    expect(Funnel::query()->where('name', 'Mine')->exists())->toBeFalse();

    // Never fewer than two steps nor more than six.
    $editor->call('removeStep', $editor->get('keys')[0]);
    expect($editor->get('steps'))->toHaveCount(2);
    foreach (range(1, 6) as $_) {
        $editor->call('addStep');
    }
    expect($editor->get('steps'))->toHaveCount(6)->and(array_unique($editor->get('keys')))->toHaveCount(6);
    $editor->call('removeStep', $editor->get('keys')[2]);
    expect($editor->get('steps'))->toHaveCount(5);
});

it('lets go of what no longer goes with a step or with who enters', function () {
    $draft = publishableGameDraft();
    $version = frozenDuelVersion($draft);
    $medal = EngagementMedal::query()->has('tiers')->firstOrFail();
    [$paid, $other] = [TrafficSource::factory()->create(['name' => 'PopAds']), TrafficSource::factory()->create(['name' => 'ExoClick'])];
    $campaign = TrafficCampaign::factory()->create(['source_id' => $paid->id, 'name' => 'US popunder']);

    $editor = funnelEditor();
    $editor->set(stepPath($editor, 0, 'type'), 'flow_step')->set(stepPath($editor, 0, 'game'), (string) $version->game_id)
        ->set(stepPath($editor, 0, 'version'), (string) $version->id)->set(stepPath($editor, 0, 'key'), $version->read()->flowSteps()[0]->key)->assertViewHas('wrong', [null, null])
        // Another game has neither its version nor its steps.
        ->set(stepPath($editor, 0, 'game'), '')->assertSet(stepPath($editor, 0, 'version'), '')->assertSet(stepPath($editor, 0, 'key'), '')
        ->set(stepPath($editor, 1, 'type'), 'medal_earned')->set(stepPath($editor, 1, 'medal'), (string) $medal->id)->set(stepPath($editor, 1, 'level'), '1')->set(stepPath($editor, 1, 'medal'), '')->assertSet(stepPath($editor, 1, 'level'), '')
        ->set(stepPath($editor, 1, 'type'), 'voted')->set(stepPath($editor, 1, 'post'), '7')->set(stepPath($editor, 1, 'kind'), 'times')->assertSet(stepPath($editor, 1, 'post'), '');

    $editor->assertSee('PopAds')->set('audience.source', 'paid:'.$paid->id)->set('audience.campaign', 'paid:'.$campaign->id)
        ->set('audience.traffic', 'paid')->assertSet('audience.campaign', 'paid:'.$campaign->id)
        ->set('audience.source', 'paid:'.$other->id)->assertSet('audience.campaign', '')
        ->set('audience.traffic', 'unpaid')->assertSet('audience.source', '')->assertDontSee('PopAds')
        ->set('audience.landing', 'post')->call('pickPost', 'landing', 7)->assertSet('audience.landing_id', '7')
        ->set('audience.landing', 'game')->assertSet('audience.landing_id', '');
});

it('starts from a template and copies any funnel under a name of its own', function () {
    $goal = Funnel::query()->where('built_in', BuiltInGoal::cases()[0])->sole();
    keptFunnel('Duelist');

    foreach (FunnelTemplate::cases() as $template) {
        $editor = funnelEditor('from-'.$template->value)->assertSee('Started from the template')->assertViewHas('unsaved', false)->assertViewHas('canSave', true)->assertSet('goal', $template->isGoal());

        expect($editor->get('name'))->toBe($template === FunnelTemplate::Duelist ? 'Duelist 2' : $template->label());
    }

    $copy = funnelEditor('copy-'.$goal->id)->assertSet('name', $goal->name.' 2')->assertSee('A copy of')->call('save')->assertHasNoErrors();
    funnelEditor('copy-'.$goal->id)->assertSet('name', $goal->name.' 3');
    funnelEditor('copy-'.Funnel::query()->where('name', $goal->name.' 2')->sole()->id)->assertSet('name', $goal->name.' 3');

    expect(Funnel::query()->where('name', $goal->name.' 2')->sole())->definition->toEqual($goal->definition)->built_in->toBeNull();

    // A number that counts no copies is part of the name.
    funnelEditor('copy-'.keptFunnel('Round 8')->id)->assertSet('name', 'Round 8 2');
    keptFunnel('ROUND');
    funnelEditor('copy-'.Funnel::query()->where('name', 'Round 8')->sole()->id)->assertSet('name', 'Round 2');
});

it('saves a change only at the version it was drawn from, and Reload draws the funnel as it is now', function () {
    $funnel = keptFunnel('To an account');
    [$mine, $theirs] = [funnelEditor((string) $funnel->id)->assertSee('Edit funnel'), funnelEditor((string) $funnel->id)];

    $theirs->set('name', 'To a member')->call('save')->assertDispatched('funnel-saved');
    $mine->set('window', 'month')->call('save')->assertNotDispatched('funnel-saved')->assertSee('Someone changed this funnel after you opened it')->assertViewHas('canSave', false);
    $mine->call('reload')->assertSet('name', 'To a member')->assertSet('window', 'week')->assertViewHas('unsaved', false)
        ->set('window', 'month')->call('save')->assertDispatched('funnel-saved');

    expect($funnel->refresh())->name->toBe('To a member')->definition->toMatchArray(['window' => 'month']);

    // Deleted meanwhile: said, and closed without asking.
    $mine = funnelEditor((string) $funnel->id);
    $funnel->delete();
    $mine->set('window', 'day')->call('save')->assertSee('This funnel was deleted meanwhile')->call('leave')->assertDispatched('close-funnel-editor');
});

it('closes at once with nothing changed, and asks before what was typed is lost', function () {
    funnelEditor()->call('leave')->assertDispatched('close-funnel-editor');

    $editor = funnelEditor()->set('window', 'day')->call('leave')->assertNotDispatched('close-funnel-editor')->assertSee('Discard the changes?')
        ->call('stay')->assertDontSee('Discard the changes?')->assertSee('Unsaved changes');

    // Put back as it was, there is nothing to lose.
    $editor->set('window', 'week')->assertViewHas('unsaved', false)->call('leave')->assertDispatched('close-funnel-editor');
    funnelEditor()->set('name', 'Mine')->call('leave')->call('discard')->assertDispatched('close-funnel-editor');
});

it('shows under the editor what the funnel counts, read once for it and the list', function () {
    funnelPeople('10');
    $counts = keptFunnel('To an account')->definition;
    $preview = fn (array $with = []): mixed => Livewire::test(FunnelPreview::class, ['counts' => $counts, 'period' => '', 'from' => '2026-11-08', 'to' => '2026-11-14', ...$with]);

    $preview()->assertSee('4 entered, 1 got to the end (25.0%).');
    $preview(['goal' => true])->assertSee('4 entered, 1 reached the goal (25.0%).');
    $preview(['from' => '2026-11-20', 'to' => '2026-11-21'])->assertSee('nobody entered.');
    funnelPeople('29', from: 41);
    $preview(['from' => '2026-11-28', 'to' => '2026-11-30'])->assertSee('4 entered, 1 got to the end so far. Too early for a share');

    // The list has it from the start: the period before alone is left.
    expect(funnelList()->viewData('waiting'))->toBe(1);
});

it('takes whatever a browser sends for what a control can hold', function () {
    funnelEditor()->set('steps', [['type' => ['x']], 'landed', ['type' => 'voted'], ['type' => 'voted']])->assertOk()
        ->set('audience', ['traffic' => ['paid'], 'landing' => 'moon'])->assertSet('audience.traffic', '')->assertSet('audience.landing', '')
        ->set('order', ['x'])->set('window', ['y'])->set('name', ['z'])->set('searches.landing', ['q'])->assertOk()
        ->call('pickPost', ['x'], 'y')->call('moveStep', null, null)->call('removeStep', [])->call('save')->assertHasErrors();

    funnelList()->call('archive', 'x', 1)->call('delete', null, null)->call('unarchive', [], [])->assertOk();
});

it('answers only who may open Analytics, every request asking again', function (string $component, array $with) {
    $test = Livewire::test($component, $with);

    // Taken off while the page was open.
    $this->admin->forceFill(['role' => UserRole::Moderator])->save();
    $test->call('$refresh')->assertForbidden();
})->with([
    'the list' => [FunnelList::class, []],
    'the editor' => [FunnelEditor::class, ['build' => 'new']],
    'the preview' => [FunnelPreview::class, ['counts' => []]],
]);
