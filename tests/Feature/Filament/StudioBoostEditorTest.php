<?php

use App\Enums\StudioActionStatus;
use App\Enums\StudioActionType;
use App\Enums\StudioDiscussionGenerationMode;
use App\Enums\StudioPlanKind;
use App\Enums\StudioPlanPublicationMode;
use App\Enums\StudioPlanStatus;
use App\Enums\StudioSampleKind;
use App\Enums\UserStatus;
use App\Filament\Resources\Posts\Pages\ListPosts;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Filament\Resources\StudioPlans\Pages\ListStudioPlans;
use App\Filament\Support\AdminTimeZone;
use App\Jobs\Studio\GenerateStudioDiscussionJob;
use App\Livewire\Admin\StudioPlanActionPlan;
use App\Livewire\Admin\StudioPlanDiscussionEditor;
use App\Models\Post;
use App\Models\StudioAction;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Models\StudioPlanDiscussionGeneration;
use App\Models\StudioPlanImageAnalysis;
use App\Models\User;
use App\Support\Studio\StudioBoostThread;
use App\Support\Studio\StudioPlanApprovalPreflight;
use App\Support\StudioAi\StudioRandom;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/**
 * Comments for a published post in Admin v2: Generate comments on a
 * published post's row opens them in the plan's editor, on Discussion between
 * Votes and Publication, under the post they are for; the comments already
 * under it are drawn fixed among the plan's own, each comment on the post
 * with Reply; Re-time places the plan's own again around them; a member's
 * post asks whether everyone shown was checked to be an adult; and the
 * Action plan shows the final timeline, the comments already there in it.
 * The calendar offers the moment the post was published as the start, and
 * nothing before it.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
    $this->post = memberPublishedPost('2026-12-01 00:00:00', ['title' => 'Sunday at the lake']);
    $this->posted = postedComment($this->post, '2026-12-01 00:15:00', User::factory()->create(['username' => 'early_member']), body: 'Such calm water here.');
    $this->persona = studioPersonaWithProfile();
});

afterEach(function () {
    Carbon::setTestNow();
});

it('offers Generate comments on a published post\'s row to whoever manages plans, and opens its comments in the plan\'s editor', function () {
    Queue::fake();
    $page = Livewire::withQueryParams(['status' => 'published'])->test(ListPosts::class);

    expect(listedRow($page, $this->post)['comments'])->toBeTrue();
    $page->assertSeeHtml('generateComments('.$this->post->id.')');

    $page->call('generateComments', $this->post->id);
    $boost = StudioPlan::query()->sole();

    expect($boost)->kind->toBe(StudioPlanKind::Boost)->target_post_id->toBe($this->post->id);
    $page->assertRedirect(EditStudioPlan::getUrl(['record' => $boost->id]));
});

it('offers it on no other post, and to nobody who may not manage plans', function () {
    $pending = Post::factory()->pending()->create();
    $all = Livewire::withQueryParams(['status' => 'all'])->test(ListPosts::class);

    expect(listedRow($all, $pending)['comments'])->toBeFalse();

    $this->actingAs(User::factory()->moderator()->create());
    $page = Livewire::withQueryParams(['status' => 'published'])->test(ListPosts::class);

    expect(listedRow($page, $this->post)['comments'])->toBeFalse();
    $page->call('generateComments', $this->post->id)->assertDispatched('rg-admin-toast', tone: 'error');
    expect(StudioPlan::query()->exists())->toBeFalse();
});

it('opens a boost on its Discussion step, after its Post and before its Publication, under the post it is for', function () {
    $boost = studioBoostOf($this->post);

    $page = Livewire::test(EditStudioPlan::class, ['record' => $boost->id])
        ->assertSet('step', 'discussion')
        ->assertSet('boost', true)
        ->assertSee('Comments · Sunday at the lake (#'.$this->post->id.')')
        ->assertSee('A member’s post')
        ->assertSee('Language of the comments');

    expect(array_column($page->viewData('steps'), 'key'))->toBe(['post', 'discussion', 'publication']);

    $page->call('goToStep', 'votes')->assertSet('step', 'discussion')
        ->call('nextStep')->assertSet('step', 'publication')
        ->assertSee('Start when approved')
        ->assertSee('Final comments card')
        ->call('previousStep')->assertSet('step', 'discussion')
        ->call('previousStep')->assertSet('step', 'post')->assertSet('postTab', 'votes')
        ->call('previousStep')->assertSet('step', 'post')->assertSet('postTab', 'texts')
        ->call('previousStep')->assertSet('step', 'post')->assertSet('postTab', 'texts')
        ->call('nextStep')->assertSet('postTab', 'votes')
        ->call('nextStep')->assertSet('step', 'discussion');
});

it('draws the comments already under the post fixed among the plan\'s own, answering one from the start on', function () {
    $boost = studioBoostOf($this->post, ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse('2026-12-01 00:10:00')]);
    $editor = discussionEditor($boost)
        ->assertSee('Such calm water here.')
        ->assertSee('Already posted')
        ->assertSeeHtml('openReplyPosted('.$this->posted->id.')');

    $editor->call('openReplyPosted', $this->posted->id)
        ->assertSet('dialog.mode', 'reply-posted')
        ->assertSet('dialog.postedId', $this->posted->id);

    // Four minutes after the start is before the comment posted at 00:15: refused, by its field.
    $editor->call('choosePersona', $this->persona->id)->set('dialogBody', 'So calm, agreed.')->set('dialogSeconds', 240)->call('saveDialog')
        ->assertHasErrors('dialogSeconds');

    $editor->set('dialogSeconds', 600)->call('saveDialog')->assertHasNoErrors()->assertSet('dialog', null);

    expect(StudioDiscussionNode::query()->where('studio_plan_id', $boost->id)->sole())
        ->reply_to_comment_id->toBe($this->posted->id)
        ->parent_id->toBeNull()
        ->offset_seconds->toBe(600);

    $editor->assertSee('So calm, agreed.')->assertSee('E1 · a comment already under the post');
});

it('re-times the plan\'s own comments from the start, each reply after the comment already there it answers', function () {
    $boost = studioBoostOf($this->post, ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse('2026-12-01 00:10:00')]);
    saveStudioDiscussion($this->admin, $boost, [
        discussionNode(['key' => 'a', 'personaUserId' => $this->persona->id, 'body' => 'Gorgeous light.', 'offsetSeconds' => 20_000]),
        discussionNode(['key' => 'b', 'replyToCommentId' => $this->posted->id, 'personaUserId' => $this->persona->id, 'body' => 'So calm.', 'offsetSeconds' => 30_000]),
    ]);

    discussionEditor($boost)->call('retime')->assertDispatched('rg-admin-toast', tone: 'success');
    $nodes = StudioDiscussionNode::query()->where('studio_plan_id', $boost->id)->get()->keyBy('body');

    expect($nodes['Gorgeous light.']->offset_seconds)->toBeLessThanOrEqual(240)
        // Not before 00:15, the comment it answers: five minutes after the start, and a gap.
        ->and($nodes['So calm.']->offset_seconds)->toBeGreaterThanOrEqual(300 + 45)
        ->and($nodes['So calm.']->offset_seconds)->toBeLessThan(30_000);
});

it('asks before writing comments for a member\'s post, every time, whether everyone shown was checked to be an adult', function () {
    Queue::fake();
    configureStudioDiscussionGeneration();
    app()->instance(StudioRandom::class, StudioRandom::seeded(3));
    $boost = studioBoostOf($this->post);

    $editor = discussionEditor($boost)->set('totalCount', 1)
        ->call('generateTree', 0)
        ->assertSet('confirmingGenerate', true)
        ->assertSet('adultsChecked', false)
        ->assertSee('I checked: everyone shown is an adult');

    expect(StudioPlanDiscussionGeneration::query()->exists())->toBeFalse();

    $editor->set('adultsChecked', true)->call('confirmGenerate', 0);
    $generation = StudioPlanDiscussionGeneration::query()->sole();

    expect($generation->mode)->toBe(StudioDiscussionGenerationMode::FullDiscussion)
        ->and($generation->parameters)->toMatchArray(['adults_confirmed' => true, 'adults_basis' => 'admin_checked'])
        // Unchecked again for the next time it asks.
        ->and($editor->get('adultsChecked'))->toBeFalse();
    Queue::assertPushed(GenerateStudioDiscussionJob::class, 1);
});

it('shows the final timeline before approval: the comments already there among the new ones, each new one after the start', function () {
    Carbon::setTestNow('2026-12-02 10:00:00');
    $boost = studioBoostOf($this->post, ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse('2026-12-01 00:10:00')]);
    saveStudioDiscussion($this->admin, $boost, [
        discussionNode(['key' => 'a', 'personaUserId' => $this->persona->id, 'body' => 'Gorgeous light.', 'offsetSeconds' => 120]),
        discussionNode(['key' => 'b', 'replyToCommentId' => $this->posted->id, 'personaUserId' => $this->persona->id, 'body' => 'So calm.', 'offsetSeconds' => 600]),
    ]);

    $plan = Livewire::test(StudioPlanActionPlan::class, ['planId' => $boost->id]);
    $rows = $plan->viewData('data')['rows'];

    expect(array_column($rows, 'action'))->toBe(['Comment · C1', 'Existing comment · E1', 'Reply to E1 · C2'])
        ->and(array_column($rows, 'runs'))->toBe(['On approval', 'Already posted', 'On approval'])
        ->and(array_column($rows, 'after'))->toBe(['After the start · keeps its past date', 'Already on the post', 'After E1'])
        ->and(collect($rows)->pluck('state.label')->all())->toBe(['Ready to run', 'Existing', 'Ready to run']);
    $plan->assertDontSee('Publish post');
});

it('shows and takes dates in the administrator\'s own time zone, storing them in UTC', function () {
    $boost = studioBoostOf($this->post, ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse('2026-12-01 10:00:00')]);

    $page = Livewire::test(EditStudioPlan::class, ['record' => $boost->id])
        ->assertSet('publishAt', '2026-12-01T10:00')
        ->call('useZone', 'Europe/Kyiv')
        ->assertSet('publishAt', '2026-12-01T12:00')
        ->assertDispatched(AdminTimeZone::EVENT);

    expect(AdminTimeZone::current())->toBe('Europe/Kyiv');

    $page->set('publishAt', '2026-12-01T13:30')->call('save');

    expect($boost->fresh()->publish_at->toDateTimeString())->toBe('2026-12-01 11:30:00');

    // Anything that is no zone is ignored.
    $page->call('useZone', 'Mars/Olympus');
    expect(AdminTimeZone::current())->toBe('Europe/Kyiv');
});

it('marks a comment of a boost\'s thread the checks still turned down', function () {
    configureStudioDiscussionGeneration();
    app()->instance(StudioRandom::class, StudioRandom::seeded(3));
    studioPersonaWithProfile();
    keptStudioSamples(array_map(fn (int $i): array => ['text' => "Agreed with you {$i}", 'kind' => StudioSampleKind::Reply, 'intents' => ['reply_to_other']], range(1, 4)));
    $boost = studioBoostOf($this->post);
    // Both open with the same word, the second request too: the second slot stays turned down.
    Http::fake(['api.openai.com/*' => studioThreadResponder(['Gorgeous view', 'Gorgeous light'])]);

    $generation = requestStudioDiscussion($this->admin, $boost, ['commentCount' => 2]);
    runStudioDiscussionJob($generation);
    applyStudioDiscussion($this->admin, $boost, $generation->fresh());

    expect($generation->fresh()->result['flagged'])->not->toBe([]);
    discussionEditor($boost)->assertSee('Needs a look');
});

it('never writes a member\'s post\'s thread unasked, whatever word the page kept for it', function () {
    Queue::fake();
    configureStudioDiscussionGeneration();
    $boost = studioBoostOf($this->post);
    $token = StudioPlanDiscussionEditor::confirmFor($boost->id);

    discussionEditor($boost)
        ->call('generateSaved', $boost->id, $token)
        ->assertSet('confirmingGenerate', true)
        ->assertSet('adultsChecked', false);

    expect(StudioPlanDiscussionGeneration::query()->exists())->toBeFalse();
});

it('keeps a date typed and not saved at its moment when the browser\'s zone arrives, nothing reading as changed that was not', function () {
    $boost = studioBoostOf($this->post, ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse('2026-12-01 10:00:00')]);

    Livewire::test(EditStudioPlan::class, ['record' => $boost->id])
        ->set('publishAt', '2026-12-01T10:30')
        ->call('useZone', 'Europe/Kyiv')
        ->assertSet('publishAt', '2026-12-01T12:30')
        ->assertSet('saved.publishAt', '2026-12-01T12:00');
});

it('keeps the zone the form was drawn with: another tab taking another one moves no date here', function () {
    $boost = studioBoostOf($this->post, ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse('2026-12-01 10:00:00')]);
    $page = Livewire::test(EditStudioPlan::class, ['record' => $boost->id])->assertSet('publishAt', '2026-12-01T10:00');

    // Another tab of the same session takes Kyiv's time.
    AdminTimeZone::remember('Europe/Kyiv');
    $page->assertSet('publishAt', '2026-12-01T10:00')->call('save');

    // Untouched, it is saved as it was; drawn again afterwards, in the session's zone now.
    expect($boost->fresh()->publish_at->toDateTimeString())->toBe('2026-12-01 10:00:00');
    $page->assertSet('timeZone', 'Europe/Kyiv')->assertSet('publishAt', '2026-12-01T12:00');
});

it('keeps a start in the hour the clocks repeat where it was when saved untouched', function () {
    // 03:30 in Kyiv on 25 October 2026 happens twice; this is the second, in winter time.
    $boost = studioBoostOf(memberPublishedPost('2026-10-01 00:00:00'), ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse('2026-10-25 01:30:00')]);
    AdminTimeZone::remember('Europe/Kyiv');

    $page = Livewire::test(EditStudioPlan::class, ['record' => $boost->id])->assertSet('publishAt', '2026-10-25T03:30');
    $page->set('postLanguage', 'de')->call('save')->assertHasNoErrors();

    expect($boost->fresh())
        ->publish_at->toDateTimeString()->toBe('2026-10-25 01:30:00')
        ->language->toBe('de');
});

it('offers the moment the post was published as the start, in the administrator\'s zone, and nothing before it', function () {
    AdminTimeZone::remember('Europe/Kyiv');
    $post = memberPublishedPost('2026-12-01 09:12:41');
    $boost = studioBoostOf($post);

    $page = Livewire::test(EditStudioPlan::class, ['record' => $boost->id])
        ->call('goToStep', 'publication')
        ->set('publicationMode', StudioPlanPublicationMode::AtDate->value)
        ->assertViewHas('limits', fn (array $limits): bool => $limits['earliest'] === '2026-12-01T11:12:41' && $limits['posted'] === '2026-12-01T11:12:41')
        ->assertSee('Post published');

    // A minute before the post, whatever the page sends: refused, and nothing saved.
    $page->set('publishAt', '2026-12-01T11:11')->call('save')
        ->assertHasErrors(['publishAt' => 'Choose a start no earlier than the post was published.']);
    expect($boost->fresh()->publish_at)->toBeNull();

    $page->set('publishAt', '2026-12-01T11:12:41')->call('save')->assertHasNoErrors();
    expect($boost->fresh()->publish_at->toDateTimeString())->toBe('2026-12-01 09:12:41');
});

it('starts at the very moment the post was published, in an hour the clocks repeat too', function () {
    // 03:30 in Kyiv on 25 October 2026 happens twice; the post is of the second, in winter time.
    AdminTimeZone::remember('Europe/Kyiv');
    $boost = studioBoostOf(memberPublishedPost('2026-10-25 01:30:00'));

    Livewire::test(EditStudioPlan::class, ['record' => $boost->id])
        ->set('publicationMode', StudioPlanPublicationMode::AtDate->value)
        ->set('publishAt', '2026-10-25T03:30')
        ->call('save')
        ->assertHasNoErrors();

    expect($boost->fresh()->publish_at->toDateTimeString())->toBe('2026-10-25 01:30:00');
});

it('lets a publication of its own carry any date, offering no post\'s moment', function () {
    $plan = StudioPlan::factory()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->assertViewHas('limits', fn (array $limits): bool => str_starts_with($limits['earliest'], '1970-01-02') && $limits['posted'] === null)
        ->set('publicationMode', StudioPlanPublicationMode::AtDate->value)
        ->set('publishAt', '2009-03-04T05:06')
        ->call('save')
        ->assertHasNoErrors();

    expect($plan->fresh()->publish_at?->format('Y-m-d H:i'))->toBe('2009-03-04 05:06');
});

it('sends a boost\'s comment vote problems to its Discussion step', function () {
    $boost = studioBoostOf($this->post);
    $voter = User::factory()->persona()->create();
    $saved = saveStudioDiscussion($this->admin, $boost, [discussionNode(['key' => 'a', 'personaUserId' => $this->persona->id, 'body' => 'Gorgeous light.', 'offsetSeconds' => 120])]);
    saveStudioVotes($this->admin, $boost, [studioVote(['key' => 'up', 'type' => 'vote_comment', 'personaUserId' => $voter->id, 'voteType' => 'up', 'discussionNodeId' => $saved->ids['a'], 'offsetSeconds' => 300])]);
    $voter->forceFill(['status' => UserStatus::Limited])->save();

    $problems = Livewire::test(EditStudioPlan::class, ['record' => $boost->id])->call('goToStep', 'publication')->viewData('publication')['problems'];

    expect(collect($problems)->firstWhere('code', 'vote_persona_restricted'))->toMatchArray(['part' => 'discussion', 'where' => 'Discussion']);
});

it('re-times a reply to a comment older than the latest ones after that comment, never as a comment on the post', function () {
    config(['content_studio.boost.context_comments' => 1]);
    postedComment($this->post, '2026-12-01 01:00:00', body: 'A later one.');
    $boost = studioBoostOf($this->post, ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse('2026-12-01 00:10:00')]);
    saveStudioDiscussion($this->admin, $boost, [
        discussionNode(['key' => 'b', 'replyToCommentId' => $this->posted->id, 'personaUserId' => $this->persona->id, 'body' => 'So calm.', 'offsetSeconds' => 30_000]),
    ]);

    discussionEditor($boost)->assertSee('Such calm water here.')->call('retime')->assertDispatched('rg-admin-toast', tone: 'success');

    expect(StudioDiscussionNode::query()->where('studio_plan_id', $boost->id)->sole())
        ->reply_to_comment_id->toBe($this->posted->id)
        ->offset_seconds->toBeGreaterThanOrEqual(300 + 45);
});

it('offers no reply to a comment already there as a parent', function () {
    $boost = studioBoostOf($this->post);
    $saved = saveStudioDiscussion($this->admin, $boost, [
        discussionNode(['key' => 'a', 'personaUserId' => $this->persona->id, 'body' => 'Gorgeous light.', 'offsetSeconds' => 120]),
        discussionNode(['key' => 'b', 'replyToCommentId' => $this->posted->id, 'personaUserId' => $this->persona->id, 'body' => 'So calm.', 'offsetSeconds' => 600]),
    ]);

    $editor = discussionEditor($boost)->call('openNew');

    expect(array_column($editor->viewData('dialogData')['parents'], 'id'))->toBe([$saved->ids['a']]);

    $editor->call('chooseParent', $saved->ids['b'])->assertSet('dialog.parentId', null);
});

it('shows the post\'s every comment, polls while its media is analysed, and the final card in the form\'s zone', function () {
    config(['content_studio.boost.context_comments' => 1]);
    configureStudioImageAnalysis();
    postedComment($this->post, '2026-12-01 01:00:00');
    $boost = studioBoostOf($this->post, ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse('2026-12-01 10:00:00')], analysed: false);
    StudioPlanImageAnalysis::factory()->forPlan($boost)->running()->create();

    $page = Livewire::test(EditStudioPlan::class, ['record' => $boost->id]);

    expect($page->viewData('target'))->toMatchArray(['comments' => 2, 'analysis' => 'running']);
    $page->assertSeeHtml('wire:poll.5s');

    // Another tab takes another zone: this form's card still reads its own.
    AdminTimeZone::remember('Europe/Kyiv');
    $page->call('goToStep', 'publication');

    expect($page->viewData('card')['when'])->toBe('01 Dec 2026, 10:00');
});

it('keeps the moment typed when the browser\'s zone reads it as another one in an hour the clocks repeat', function () {
    // 05:30 and 06:30 UTC on 1 November 2026 are both 01:30 in New York.
    $boost = studioBoostOf(memberPublishedPost('2026-10-01 00:00:00'), ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse('2026-11-01 06:30:00')]);

    Livewire::test(EditStudioPlan::class, ['record' => $boost->id])
        ->set('publishAt', '2026-11-01T05:30')
        ->call('useZone', 'America/New_York')
        ->assertSet('publishAt', '2026-11-01T01:30')
        ->call('save');

    expect($boost->fresh()->publish_at->toDateTimeString())->toBe('2026-11-01 05:30:00');
});

it('lists a boost by its post: its picture, under With image, and found by its post\'s title', function () {
    $boost = studioBoostOf($this->post);
    $list = fn (array $query) => Livewire::withQueryParams($query)->test(ListStudioPlans::class);

    expect(listedRow($list([]), $boost))->toMatchArray(['boost' => true, 'hasImage' => true, 'title' => 'Comments · Sunday at the lake (#'.$this->post->id.')'])
        ->and(listedRow($list(['image' => 'with']), $boost))->not->toBeNull()
        ->and(listedRow($list(['image' => 'without']), $boost))->toBeNull()
        ->and(listedRow($list(['q' => 'sunday at the']), $boost))->not->toBeNull();
});

it('re-times a reply to an older comment after that comment\'s own replies, wherever its branch ends', function () {
    config(['content_studio.boost.context_comments' => 1]);
    postedComment($this->post, '2026-12-01 02:00:00', answering: $this->posted, body: 'Late answer.');
    postedComment($this->post, '2026-12-01 03:00:00', body: 'The latest one.');
    $boost = studioBoostOf($this->post, ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse('2026-12-01 00:10:00')]);
    saveStudioDiscussion($this->admin, $boost, [
        discussionNode(['key' => 'b', 'replyToCommentId' => $this->posted->id, 'personaUserId' => $this->persona->id, 'body' => 'So calm.', 'offsetSeconds' => 600]),
    ]);

    discussionEditor($boost)->assertSee('Late answer.')->call('retime')->assertDispatched('rg-admin-toast', tone: 'success');

    // After 02:00, the end of its branch, and a gap: 1 h 50 min and more after the 00:10 start.
    expect(StudioDiscussionNode::query()->where('studio_plan_id', $boost->id)->sole()->offset_seconds)->toBeGreaterThanOrEqual(6600 + 45);
});

it('draws a member\'s comment and a Persona\'s under the post, each saying who wrote it', function () {
    $commenter = User::factory()->persona()->create(['username' => 'lake_persona', 'display_name' => 'Lake Persona']);
    $persona = postedComment($this->post, '2026-12-01 00:30:00', $commenter, body: 'A Persona was here.');
    $reply = postedComment($this->post, '2026-12-01 00:40:00', User::factory()->create(['username' => 'late_member']), $persona, body: 'A member answers it.');
    $own = postedComment($this->post, '2026-12-01 00:50:00', $this->post->user, body: 'Thanks, everyone.');
    $boost = studioBoostOf($this->post);

    $editor = discussionEditor($boost)
        ->assertSee('Such calm water here.')
        ->assertSee('A Persona was here.')
        ->assertSee('A member answers it.')
        ->assertSee('Thanks, everyone.')
        ->assertSee('Post author');
    $rows = collect($editor->viewData('rows'))->keyBy('commentId');

    expect($rows->get($this->posted->id))->toMatchArray(['writer' => 'member', 'poster' => false])
        ->and($rows->get($persona->id))->toMatchArray(['writer' => 'persona', 'poster' => false])
        ->and($rows->get($reply->id))->toMatchArray(['writer' => 'member', 'reply' => true])
        ->and($rows->get($own->id))->toMatchArray(['writer' => 'member', 'poster' => true]);

    // Livewire marks its blocks with comments; each row's mark is what a person reads.
    $html = preg_replace('/<!--.*?-->/s', '', $editor->html());
    expect(substr_count($html, 'data-writer="member"'))->toBe(3)
        ->and(substr_count($html, 'data-writer="persona"'))->toBe(1);
});

it('draws a member\'s early comment however many came after it, while a request still carries only the latest', function () {
    config(['content_studio.boost.context_comments' => 2]);

    foreach (['01:00', '02:00', '03:00'] as $at) {
        postedComment($this->post, '2026-12-01 '.$at.':00', User::factory()->persona()->create(), body: 'A Persona at '.$at.'.');
    }

    $boost = studioBoostOf($this->post);
    $editor = discussionEditor($boost)->assertSee('Such calm water here.')->assertSee('A Persona at 01:00.')
        ->assertDontSeeHtml('data-testid="studio-discussion-posted-cut"');

    expect(collect($editor->viewData('rows'))->where('posted', true)->pluck('commentId')->first())->toBe($this->posted->id)
        ->and(StudioBoostThread::forPlan($this->post, $boost)->comments)->toHaveCount(2)
        ->and(StudioBoostThread::shownFor($this->post, $boost)->comments)->toHaveCount(4);

    // The final timeline draws it too, and says who wrote each.
    $rows = Livewire::test(StudioPlanActionPlan::class, ['planId' => $boost->id])->viewData('data')['rows'];

    expect(array_column($rows, 'executor')[0])->toBe('@early_member · Member')
        ->and(array_map(fn (string $by): string => strrchr($by, '·'), array_column($rows, 'executor')))->toBe(['· Member', '· Persona', '· Persona', '· Persona']);
});

it('says so when a runaway thread has more comments than the tree draws, the latest drawn', function () {
    runawayThread($this->post);

    $editor = discussionEditor(studioBoostOf($this->post))
        ->assertSeeHtml('data-testid="studio-discussion-posted-cut"')
        ->assertSee('The post shows '.number_format(StudioBoostThread::MOST_SHOWN + 1).' comments. The tree draws the latest '.number_format(StudioBoostThread::MOST_SHOWN).' of them.')
        ->assertDontSee('Such calm water here.');

    expect(collect($editor->viewData('rows'))->where('posted', true))->toHaveCount(StudioBoostThread::MOST_SHOWN);
});

it('offers a reply to a Persona\'s comment on the post to its own writer once somebody else answered it, never chosen first, and warns of none when saved', function () {
    $other = studioPersonaWithProfile();
    $own = postedComment($this->post, '2026-12-01 00:30:00', $this->persona, body: 'Came here every summer.');
    $boost = studioBoostOf($this->post, ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse('2026-12-01 00:10:00')]);
    $ownBranch = fn ($editor): array => array_column(array_filter($editor->viewData('dialogData')['personas'], fn (array $persona): bool => $persona['ownBranch']), 'id');

    // Nobody answered it yet: its writer is no choice for its own branch.
    $editor = discussionEditor($boost)->call('openReplyPosted', $own->id);

    expect($ownBranch($editor))->toBe([])
        ->and($editor->get('dialogPersona'))->toBe($other->id);

    // A member answered it: its writer is offered, marked, and the Persona chosen first is still another.
    postedComment($this->post, '2026-12-01 00:40:00', answering: $own, body: 'Same here!');
    $editor = discussionEditor($boost)->call('openReplyPosted', $own->id)->assertSee('wrote it');

    expect($ownBranch($editor))->toBe([$this->persona->id])
        ->and($editor->get('dialogPersona'))->toBe($other->id);

    $editor->call('choosePersona', $this->persona->id)->set('dialogBody', 'Then we must have met!')->set('dialogSeconds', 3600)
        ->call('saveDialog')->assertHasNoErrors()->assertSet('dialog', null);

    expect(StudioDiscussionNode::query()->where('studio_plan_id', $boost->id)->sole())
        ->persona_user_id->toBe($this->persona->id)
        ->reply_to_comment_id->toBe($own->id)
        ->parent_id->toBeNull()
        ->and(app(StudioPlanApprovalPreflight::class)->warnings($boost->fresh()))->toBe([]);

    // Never the writer of somebody else's comment, nor one another plan still has write on the post.
    expect($ownBranch(discussionEditor($boost)->call('openReplyPosted', $this->posted->id)))->toBe([]);

    $scheduling = StudioPlan::factory()->boosting($this->post)->create(['status' => StudioPlanStatus::Approved]);
    StudioAction::factory()->create([
        'studio_plan_id' => $scheduling->id,
        'type' => StudioActionType::CreateComment,
        'actor_user_id' => $this->persona->id,
        'status' => StudioActionStatus::Pending,
        'payload' => ['discussion_node_id' => 1, 'body' => 'Later.'],
    ]);

    expect($ownBranch(discussionEditor($boost)->call('openReplyPosted', $own->id)))->toBe([]);
});

it('offers a reply to a Persona\'s comment on the post to its own writer once the plan\'s own reply answered it', function () {
    $other = studioPersonaWithProfile();
    $own = postedComment($this->post, '2026-12-01 00:30:00', $this->persona);
    $boost = studioBoostOf($this->post, ['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse('2026-12-01 00:10:00')]);
    saveStudioDiscussion($this->admin, $boost, [
        discussionNode(['key' => 'a', 'replyToCommentId' => $own->id, 'personaUserId' => $other->id, 'body' => 'Every summer?', 'offsetSeconds' => 1800]),
    ]);

    $personas = discussionEditor($boost)->call('openReplyPosted', $own->id)->viewData('dialogData')['personas'];

    expect(array_column(array_filter($personas, fn (array $persona): bool => $persona['ownBranch']), 'id'))->toBe([$this->persona->id]);
});
