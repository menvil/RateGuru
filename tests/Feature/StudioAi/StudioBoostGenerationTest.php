<?php

use App\Actions\Comments\HideCommentAction;
use App\Actions\Moderation\HidePostAction;
use App\Enums\StudioActionStatus;
use App\Enums\StudioActionType;
use App\Enums\StudioDiscussionGenerationError;
use App\Enums\StudioDiscussionGenerationMode;
use App\Enums\StudioDiscussionGenerationStatus;
use App\Enums\StudioPlanApprovalWarning;
use App\Enums\StudioPlanPublicationMode;
use App\Enums\StudioPlanStatus;
use App\Enums\StudioSampleKind;
use App\Enums\StudioThreadMood;
use App\Exceptions\Studio\CannotRequestStudioDiscussionGenerationException;
use App\Models\Comment;
use App\Models\Post;
use App\Models\StudioAction;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlan;
use App\Models\StudioPlanDiscussionGeneration;
use App\Models\StudioSample;
use App\Models\User;
use App\Support\Studio\StudioPlanApprovalPreflight;
use App\Support\StudioAi\StudioProjectProfile;
use App\Support\StudioAi\StudioRandom;
use App\Support\StudioAi\StudioThreadBriefs;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/**
 * A thread for a post already published — a member's or Content Studio's —
 * written beside the comments already under it: they go to the request by
 * name, their writers by an alias only; a new comment may answer one of
 * them, never before it; no Persona that already commented is given another;
 * and, for a member's post, the adult register is the administrator's word
 * for that one request, while Content Studio's own post, always of verified
 * adults, is never asked about.
 */
beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    configureStudioDiscussionGeneration();
    app()->instance(StudioRandom::class, StudioRandom::seeded(7));
    $this->admin = User::factory()->admin()->create();
    $this->member = User::factory()->create(['username' => 'lakeside_member', 'email' => 'member@example.test']);
    $this->post = memberPublishedPost('2026-12-01 00:00:00', ['user_id' => $this->member->id]);
    [$this->anna, $this->boris, $this->carl, $this->dora] = [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
    $this->first = postedComment($this->post, '2026-12-01 00:15:00', User::factory()->create(['username' => 'early_member']), body: 'Such calm water here.');
    $this->reply = postedComment($this->post, '2026-12-01 00:20:00', $this->anna, $this->first, 'Thanks, it really was.');
    $this->second = postedComment($this->post, '2026-12-01 00:40:00', $this->member, body: 'Where was this taken?');
    // Replies only: every new comment answers one already under the post.
    keptStudioSamples(array_map(fn (int $i): array => ['text' => "Agreed with you {$i}", 'kind' => StudioSampleKind::Reply, 'intents' => ['reply_to_other']], range(1, 6)));
    $this->boost = studioBoostOf($this->post, [
        'created_by_user_id' => $this->admin->id,
        'publication_mode' => StudioPlanPublicationMode::AtDate,
        'publish_at' => CarbonImmutable::parse('2026-12-01 00:10:00'),
    ]);
});

/** The thread's request, as the model would read it. */
function boostThreadRequest(): HttpClientRequest
{
    $sent = Http::recorded()->map(fn (array $pair): HttpClientRequest => $pair[0])->last();

    expect($sent)->not->toBeNull();

    return $sent;
}

it('answers the comments already under the post, never before them, by Personas that have not commented', function () {
    $generation = requestStudioDiscussion($this->admin, $this->boost, ['commentCount' => 3]);
    $slots = $generation->parameters['slots'];
    $start = CarbonImmutable::parse('2026-12-01 00:10:00');
    $answered = ['posted_1' => $this->first, 'posted_3' => $this->second];

    expect($generation->source_image_asset_id)->toBe($this->post->image_asset_id)
        ->and($generation->parameters)->toMatchArray(['kind' => 'boost', 'target_post_id' => $this->post->id, 'adults_confirmed' => false, 'adults_basis' => 'not_checked'])
        // Ids and names only, never a comment's text.
        ->and($generation->parameters['anchors'])->toBe([
            ['comment_id' => $this->first->id, 'alias' => 'posted_1'],
            ['comment_id' => $this->reply->id, 'alias' => 'posted_2'],
            ['comment_id' => $this->second->id, 'alias' => 'posted_3'],
        ])
        ->and(json_encode($generation->parameters))->not->toContain('calm water')
        ->and($slots)->toHaveCount(3)
        // Anna commented already, and the post's author is a member: neither writes.
        ->and($generation->persona_user_ids)->not->toContain($this->anna->id);

    foreach ($slots as $slot) {
        // A reply answers a comment on the post, never a reply.
        expect($slot['reply_to'])->toBeIn(['posted_1', 'posted_3'])
            ->and($start->addSeconds($slot['offset_seconds'])->greaterThan(CarbonImmutable::instance($answered[$slot['reply_to']]->created_at)))->toBeTrue();
    }
});

it('sends the comments already there by name, their writers by an alias, never a username or an email, and takes the thread in as replies to them', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    $generation = requestStudioDiscussion($this->admin, $this->boost, ['commentCount' => 2]);

    runStudioDiscussionJob($generation);

    $request = boostThreadRequest();
    $data = studioRequestData($request);
    $body = json_encode($request->data());

    expect($data['post']['title'])->toBe('Sunday at the lake')
        ->and($data['existing_comments'])->toBe([
            ['comment' => 'posted_1', 'by' => 'person_1', 'seconds_after_post' => 900, 'text' => 'Such calm water here.'],
            ['comment' => 'posted_2', 'reply_to' => 'posted_1', 'by' => 'person_2', 'seconds_after_post' => 1200, 'text' => 'Thanks, it really was.'],
            ['comment' => 'posted_3', 'by' => 'poster', 'seconds_after_post' => 2400, 'text' => 'Where was this taken?'],
        ])
        ->and(array_column($data['slots'], 'reply_to'))->each->toBeIn(['posted_1', 'posted_3'])
        ->and($body)->not->toContain('lakeside_member')->not->toContain('early_member')->not->toContain('member@example.test')
        ->and($body)->not->toContain('"'.$this->first->id.'"');

    expect($generation->fresh()->status)->toBe(StudioDiscussionGenerationStatus::Completed);

    applyStudioDiscussion($this->admin, $this->boost, $generation->fresh());

    $nodes = StudioDiscussionNode::query()->where('studio_plan_id', $this->boost->id)->orderBy('id')->get();

    expect($nodes)->toHaveCount(2)
        ->and($nodes->pluck('parent_id')->filter()->all())->toBe([])
        ->and($nodes->pluck('reply_to_comment_id')->all())->each->toBeIn([$this->first->id, $this->second->id])
        // Nothing is written under the post while it is a draft.
        ->and(Comment::query()->where('post_id', $this->post->id)->count())->toBe(3);
});

it('writes a member\'s post without the adult register unless the administrator checked it for that request, the two closing lines whatever', function (?bool $checked, bool $register, string $basis) {
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    Log::spy();

    $generation = requestStudioDiscussion($this->admin, $this->boost, ['commentCount' => 1, 'adultsConfirmed' => $checked]);
    runStudioDiscussionJob($generation);
    $instructions = boostThreadRequest()->data()['instructions'];

    expect($generation->parameters)->toMatchArray(['adults_confirmed' => $register, 'adults_basis' => $basis])
        ->and($instructions)->toEndWith("- Never sexualise a minor, or anyone the photo or the data suggests may be one.\n- Nothing about force or lack of consent.");
    $register
        ? expect($instructions)->toContain(StudioProjectProfile::REGISTER)->toContain(StudioProjectProfile::VERIFIED_ADULTS)->not->toContain(StudioProjectProfile::NOTHING_SEXUAL)
        : expect($instructions)->not->toContain(StudioProjectProfile::REGISTER)->not->toContain(StudioProjectProfile::VERIFIED_ADULTS)->toContain(StudioProjectProfile::NOTHING_SEXUAL);

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'studio.discussion_generation.requested'
        && $context['kind'] === 'boost' && $context['target_post_id'] === $this->post->id
        && $context['adults_confirmed'] === $register && $context['adults_basis'] === $basis);
})->with([
    'checked' => [true, true, 'admin_checked'],
    'left unchecked' => [false, false, 'not_checked'],
    'not asked' => [null, false, 'not_checked'],
]);

it('writes Content Studio\'s own post as for verified adults, with no setting at all, never asking', function () {
    // The post a completed publication of Content Studio's made from this media.
    StudioPlan::factory()->status(StudioPlanStatus::Completed)->create(['image_asset_id' => $this->post->image_asset_id]);
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);

    // Whatever the page sends for it: nothing is asked about Studio's own media.
    $generation = requestStudioDiscussion($this->admin, $this->boost, ['commentCount' => 1, 'adultsConfirmed' => false]);
    runStudioDiscussionJob($generation);
    $instructions = boostThreadRequest()->data()['instructions'];

    expect($generation->parameters)->toMatchArray(['adults_confirmed' => null, 'adults_basis' => 'studio_media'])
        ->and($instructions)->toContain(StudioProjectProfile::VERIFIED_ADULTS)->toContain(StudioProjectProfile::REGISTER)
        ->not->toContain(StudioProjectProfile::NOTHING_SEXUAL)
        ->toEndWith("- Never sexualise a minor, or anyone the photo or the data suggests may be one.\n- Nothing about force or lack of consent.");
});

it('sends nothing once a comment its thread answers is hidden, and fails as written for what is no longer there', function () {
    $generation = requestStudioDiscussion($this->admin, $this->boost, ['commentCount' => 3]);
    $answered = collect($generation->parameters['slots'])->pluck('reply_to')->unique()->values();
    $hidden = $answered->contains('posted_1') ? $this->first : $this->second;

    app(HideCommentAction::class)->handle(User::factory()->admin()->create(), $hidden, 'spam');
    runStudioDiscussionJob($generation);

    Http::assertNothingSent();
    expect($generation->fresh())
        ->status->toBe(StudioDiscussionGenerationStatus::Failed)
        ->error_code->toBe(StudioDiscussionGenerationError::StaleContext);
});

it('takes a member\'s comment written meanwhile as no change: the thread is written as asked', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    $generation = requestStudioDiscussion($this->admin, $this->boost, ['commentCount' => 1]);

    postedComment($this->post, '2026-12-01 01:00:00', body: 'Gorgeous evening.');
    runStudioDiscussionJob($generation);

    expect($generation->fresh()->status)->toBe(StudioDiscussionGenerationStatus::Completed)
        // Only the comments it was asked with go with it, by their names.
        ->and(array_column(studioRequestData(boostThreadRequest())['existing_comments'], 'comment'))->toBe(['posted_1', 'posted_2', 'posted_3']);
});

it('sends at most the latest comments its configuration allows', function () {
    config(['content_studio.boost.context_comments' => 2]);
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);

    runStudioDiscussionJob(requestStudioDiscussion($this->admin, $this->boost, ['commentCount' => 1]));

    expect(array_column(studioRequestData(boostThreadRequest())['existing_comments'], 'text'))->toBe(['Thanks, it really was.', 'Where was this taken?']);
});

it('asks for nothing for a post no longer published', function () {
    app(HidePostAction::class)->handle(User::factory()->admin()->create(), $this->post, 'spam');

    expect(fn () => requestStudioDiscussion($this->admin, $this->boost, ['commentCount' => 1]))
        ->toThrow(fn (CannotRequestStudioDiscussionGenerationException $refusal) => expect($refusal->error)->toBe(StudioDiscussionGenerationError::PostUnavailable));

    expect(StudioPlanDiscussionGeneration::query()->exists())->toBeFalse();
});

it('writes a reply to a comment already there again, answering that comment by its name', function () {
    $node = StudioDiscussionNode::factory()->answering($this->first)->create(['studio_plan_id' => $this->boost->id, 'persona_user_id' => $this->boris->id, 'offset_seconds' => 900, 'body' => 'Calm indeed.']);
    Http::fake(['api.openai.com/*' => studioThreadResponder(['Truly serene.'])]);

    $generation = requestStudioDiscussion($this->admin, $this->boost, ['mode' => StudioDiscussionGenerationMode::RegenerateReply, 'targetNodeId' => $node->id]);
    runStudioDiscussionJob($generation);
    $data = studioRequestData(boostThreadRequest());

    expect($generation->parameters['slots'][0]['reply_to'])->toBe('posted_1')
        ->and($data['slots'][0]['reply_to'])->toBe('posted_1')
        ->and(array_column($data['existing_comments'], 'comment'))->toBe(['posted_1', 'posted_2', 'posted_3']);

    applyStudioDiscussion($this->admin, $this->boost, $generation->fresh());

    // Typed as its Persona types: its closing stop may go.
    expect($node->fresh())->body->toStartWith('Truly serene')->reply_to_comment_id->toBe($this->first->id);
});

it('leaves the post as the boost found it while it prepares nothing but a proposal', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    $before = Post::query()->find($this->post->id)->toArray();

    runStudioDiscussionJob(requestStudioDiscussion($this->admin, $this->boost, ['commentCount' => 2]));

    expect(Post::query()->find($this->post->id)->toArray())->toEqual($before);
});

it('decides a member\'s post\'s slots and the real comments it shows on the administrator\'s answer: nothing horny unless it was checked', function (?bool $checked, bool $horny) {
    // The plain replies of the library stay beside the horny ones, so a neutral slot still carries examples.
    keptStudioSamples(array_map(fn (int $i): array => ['text' => "Want you {$i}", 'kind' => StudioSampleKind::Reply, 'intents' => ['horny']], range(1, 12)));

    // Checked, the horny ones alone: the library hands its samples over in an order of its own, outside the seed
    // (StudioSamplesQuery::pick()), so beside the plain ones a thread of three draws none of them now and then.
    if ($checked === true) {
        StudioSample::query()->where('text', 'like', 'Agreed with you%')->delete();
    }
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);

    $generation = requestStudioDiscussion($this->admin, $this->boost, ['commentCount' => 3, 'mood' => StudioThreadMood::Horny, 'adultsConfirmed' => $checked]);
    runStudioDiscussionJob($generation);
    $slots = collect($generation->parameters['slots']);
    $examples = $slots->flatMap(fn (array $slot): array => $slot['examples']);
    $real = collect(studioRequestData(boostThreadRequest())['real_comments']);

    expect($slots->contains(fn (array $slot): bool => in_array('horny', $slot['intents'], true)))->toBe($horny)
        ->and($real->contains(fn (string $text): bool => str_starts_with($text, 'Want you')))->toBe($horny);

    if (! $horny) {
        // The neutral slots carry the plain replies as examples, and the request shows only those: no horny text goes.
        expect($examples)->not->toBeEmpty()
            ->and($examples->every(fn (string $text): bool => str_starts_with($text, 'Agreed with you')))->toBeTrue()
            ->and($real)->not->toBeEmpty()
            ->and($real->every(fn (string $text): bool => str_starts_with($text, 'Agreed with you')))->toBeTrue();
    }
})->with([
    'checked' => [true, true],
    'not checked' => [false, false],
    'not asked' => [null, false],
]);

it('gives no new comment to a Persona another approved plan of the post still has one of waiting', function () {
    $other = studioBoostOf($this->post, ['status' => StudioPlanStatus::Approved]);
    StudioAction::factory()->create([
        'studio_plan_id' => $other->id,
        'type' => StudioActionType::CreateComment,
        'actor_user_id' => $this->boris->id,
        'status' => StudioActionStatus::Pending,
        'payload' => ['discussion_node_id' => 1, 'body' => 'Later.'],
    ]);

    $generation = requestStudioDiscussion($this->admin, $this->boost, ['commentCount' => 3]);

    expect($generation->persona_user_ids)->not->toContain($this->boris->id)
        ->not->toContain($this->anna->id);
});

it('keeps the comments a generation named, however many came after them', function () {
    config(['content_studio.boost.context_comments' => 2]);
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    $generation = requestStudioDiscussion($this->admin, $this->boost, ['commentCount' => 1]);

    foreach (range(1, 3) as $minute) {
        postedComment($this->post, "2026-12-01 01:0{$minute}:00", body: "Late one {$minute}.");
    }

    runStudioDiscussionJob($generation);

    expect(array_column(studioRequestData(boostThreadRequest())['existing_comments'], 'text'))->toBe(['Thanks, it really was.', 'Where was this taken?']);
});

it('replaces the names of the people of the thread in what their comments say with their aliases', function () {
    $this->member->forceFill(['display_name' => 'Lake Lover'])->save();
    postedComment($this->post, '2026-12-01 00:50:00', body: '@early_member agreed! Ask LAKESIDE_MEMBER, or lake lover herself. Early_members unaffected.');
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);

    runStudioDiscussionJob(requestStudioDiscussion($this->admin, $this->boost, ['commentCount' => 1]));
    $texts = array_column(studioRequestData(boostThreadRequest())['existing_comments'], 'text');

    expect(end($texts))->toBe('person_1 agreed! Ask poster, or poster herself. Early_members unaffected.')
        ->and(json_encode(boostThreadRequest()->data()))->not->toContain('early_member')->not->toContain('lakeside_member');
});

it('counts the comments of the plan a request carries from the post, as it counts those already there', function () {
    $answering = StudioDiscussionNode::factory()->answering($this->first)->create(['studio_plan_id' => $this->boost->id, 'persona_user_id' => $this->boris->id, 'offset_seconds' => 900, 'body' => 'Calm indeed.']);
    StudioDiscussionNode::factory()->create(['studio_plan_id' => $this->boost->id, 'persona_user_id' => $this->carl->id, 'offset_seconds' => 1200, 'body' => 'Blue water.']);
    Http::fake(['api.openai.com/*' => studioThreadResponder(['Truly serene.'])]);

    runStudioDiscussionJob(requestStudioDiscussion($this->admin, $this->boost, ['mode' => StudioDiscussionGenerationMode::RegenerateReply, 'targetNodeId' => $answering->id]));
    $own = collect(studioRequestData(boostThreadRequest())['existing_comments'])->firstWhere('text', 'Blue water.');

    // The start is ten minutes after the post: twenty minutes after the start is thirty after the post.
    expect($own['seconds_after_post'])->toBe(1800);
});

it('shows an unchecked member\'s post only neutral real comments, every one of the post\'s language before any other\'s, however many horny ones the library has', function () {
    $language = $this->boost->language;
    $other = collect(supportedLocales())->first(fn (string $code): bool => $code !== $language);
    StudioSample::query()->delete();
    keptStudioSamples([
        ...array_map(fn (int $i): array => ['text' => "Want you {$i}", 'language' => $language, 'intents' => ['horny']], range(1, 40)),
        ...array_map(fn (int $i): array => ['text' => "Plain one {$i}", 'language' => $language, 'intents' => ['compliment'], 'abouts' => ['smile']], range(1, 5)),
        ...array_map(fn (int $i): array => ['text' => "Other want {$i}", 'language' => $other, 'intents' => ['proposal']], range(1, 10)),
        ...array_map(fn (int $i): array => ['text' => "Elsewhere {$i}", 'language' => $other, 'intents' => ['compliment'], 'abouts' => ['smile']], range(1, 20)),
    ]);
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);

    runStudioDiscussionJob(requestStudioDiscussion($this->admin, $this->boost, ['commentCount' => 1, 'adultsConfirmed' => false]));
    $real = collect(studioRequestData(boostThreadRequest())['real_comments']);

    // All five neutral comments of the post's language, then the other language's neutral ones to fill up: never a horny one.
    expect($real)->toHaveCount(StudioThreadBriefs::REAL_COMMENTS)
        ->and($real->filter(fn (string $text): bool => str_starts_with($text, 'Plain one'))->sort()->values()->all())->toBe(array_map(fn (int $i): string => "Plain one {$i}", range(1, 5)))
        ->and($real->reject(fn (string $text): bool => str_starts_with($text, 'Plain one'))->every(fn (string $text): bool => str_starts_with($text, 'Elsewhere')))->toBeTrue();
});

it('writes a comment of a member\'s post again on the word its tree was written with, saying so', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    $tree = requestStudioDiscussion($this->admin, $this->boost, ['commentCount' => 1, 'adultsConfirmed' => true]);
    runStudioDiscussionJob($tree);
    applyStudioDiscussion($this->admin, $this->boost, $tree->fresh());
    $node = StudioDiscussionNode::query()->where('studio_plan_id', $this->boost->id)->firstOrFail();

    $again = requestStudioDiscussion($this->admin, $this->boost, ['mode' => StudioDiscussionGenerationMode::RegenerateReply, 'targetNodeId' => $node->id, 'adultsConfirmed' => false]);

    expect($again->parameters)->toMatchArray(['adults_confirmed' => true, 'adults_basis' => 'kept_from_tree']);
});

it('writes a comment of a member\'s post again without the register when its tree was left unchecked or kept no answer, whatever the page sends', function (bool $treeChecked, bool $answerKept) {
    keptStudioSamples(array_map(fn (int $i): array => ['text' => "Want you {$i}", 'kind' => StudioSampleKind::Reply, 'intents' => ['horny']], range(1, 12)));
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    $tree = requestStudioDiscussion($this->admin, $this->boost, ['commentCount' => 1, 'mood' => StudioThreadMood::Horny, 'adultsConfirmed' => $treeChecked]);
    runStudioDiscussionJob($tree);
    applyStudioDiscussion($this->admin, $this->boost, $tree->fresh());

    if (! $answerKept) {
        // A tree taken in with no answer kept beside it: no answer is no.
        $tree = $tree->fresh();
        $tree->forceFill(['parameters' => array_diff_key($tree->parameters, ['adults_confirmed' => true, 'adults_basis' => true])])->save();
    }

    $node = StudioDiscussionNode::query()->where('studio_plan_id', $this->boost->id)->firstOrFail();
    $again = requestStudioDiscussion($this->admin, $this->boost, ['mode' => StudioDiscussionGenerationMode::RegenerateReply, 'targetNodeId' => $node->id, 'adultsConfirmed' => true]);
    runStudioDiscussionJob($again);
    $request = boostThreadRequest();
    $data = studioRequestData($request);

    expect($again->parameters)->toMatchArray(['adults_confirmed' => false, 'adults_basis' => 'kept_from_tree'])
        ->and($request->data()['instructions'])->toContain("Always:\n- ".StudioProjectProfile::NOTHING_SEXUAL."\n")
        ->not->toContain(StudioProjectProfile::REGISTER)->not->toContain(StudioProjectProfile::VERIFIED_ADULTS)
        ->toEndWith("- Never sexualise a minor, or anyone the photo or the data suggests may be one.\n- Nothing about force or lack of consent.")
        ->and($data['slots'])->toHaveCount(1)
        ->and($data['slots'][0]['intent'])->not->toContain('horny')
        ->and($data['slots'][0]['examples_like_this'])->not->toBeEmpty()
        ->and(collect($data['slots'][0]['examples_like_this'])->every(fn (string $text): bool => str_starts_with($text, 'Agreed with you')))->toBeTrue()
        ->and($data['real_comments'])->not->toBeEmpty()
        ->and(collect($data['real_comments'])->every(fn (string $text): bool => str_starts_with($text, 'Agreed with you')))->toBeTrue();
})->with([
    'its tree left unchecked' => [false, true],
    'its tree checked, but no answer kept with it' => [true, false],
]);

it('takes no writer\'s email, nor anyone\'s, to the request', function () {
    $this->member->forceFill(['email' => 'lake.owner@example.test'])->save();
    postedComment($this->post, '2026-12-01 00:50:00', body: 'Write to lake.owner@example.test or stranger@mail.example.org for prints.');
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);

    runStudioDiscussionJob(requestStudioDiscussion($this->admin, $this->boost, ['commentCount' => 1]));
    $texts = array_column(studioRequestData(boostThreadRequest())['existing_comments'], 'text');

    expect(end($texts))->toBe('Write to poster or [email] for prints.')
        ->and(json_encode(boostThreadRequest()->data()))->not->toContain('example.test')->not->toContain('mail.example.org');
});

it('writes a reply again to a comment older than the latest ones, in that comment\'s language', function () {
    config(['content_studio.boost.context_comments' => 1]);
    // Another language the site offers than the post's, as config/locales.php lists them.
    $other = collect(supportedLocales())->reject(fn (string $code): bool => $code === config('locales.default'))->first();
    $this->first->forceFill(['language' => $other])->save();
    $bilingual = studioPersonaWithProfile(['languages' => [config('locales.default'), $other]]);
    $node = StudioDiscussionNode::factory()->answering($this->first)->create(['studio_plan_id' => $this->boost->id, 'persona_user_id' => $bilingual->id, 'offset_seconds' => 900, 'body' => 'So ruhig.']);
    Http::fake(['api.openai.com/*' => studioThreadResponder(['Wirklich schön.'])]);

    $generation = requestStudioDiscussion($this->admin, $this->boost, ['mode' => StudioDiscussionGenerationMode::RegenerateReply, 'targetNodeId' => $node->id]);
    runStudioDiscussionJob($generation);

    expect($generation->parameters['slots'][0])->toMatchArray(['reply_to' => 'posted_1', 'language' => $other])
        ->and(collect($generation->parameters['anchors'])->pluck('comment_id')->all())->toContain($this->first->id)
        ->and($generation->fresh()->status)->toBe(StudioDiscussionGenerationStatus::Completed);
});

it('takes the addresses out before the names, so no name is read inside one', function () {
    $writer = User::factory()->create(['username' => 'gmail', 'display_name' => 'Gmail', 'email' => 'writer@example.test']);
    postedComment($this->post, '2026-12-01 00:50:00', $writer, body: 'Mail john.doe@gmail.com or writer@example.test, says Gmail.');
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);

    runStudioDiscussionJob(requestStudioDiscussion($this->admin, $this->boost, ['commentCount' => 1]));
    $texts = array_column(studioRequestData(boostThreadRequest())['existing_comments'], 'text');

    expect(end($texts))->toBe('Mail [email] or person_3, says person_3.');
});

it('takes the names of a member\'s post\'s people out of its title and description too', function () {
    $this->post->forceFill(['title' => 'Lakeside_member at sunset', 'description' => 'Thanks @early_member for the tip, mail member@example.test'])->save();
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);

    runStudioDiscussionJob(requestStudioDiscussion($this->admin, $this->boost, ['commentCount' => 1]));
    $post = studioRequestData(boostThreadRequest())['post'];

    expect($post['title'])->toBe('poster at sunset')
        ->and($post['description'])->toBe('Thanks person_1 for the tip, mail poster');
});

it('has a Persona that wrote a comment already on the post answer a reply in its own branch, taken in as a reply to that comment, warned of as nothing', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    $own = postedComment($this->post, '2026-12-01 00:30:00', $this->dora, body: 'Golden hour, right?');
    $answer = postedComment($this->post, '2026-12-01 00:35:00', $this->boris, $own, 'Looks like it.');
    // Enough Personas new to the post for the whole thread besides.
    studioPersonaWithProfile();
    studioPersonaWithProfile();
    $found = null;

    // Seeded, the draw is the same each time: the first seed whose thread gives Dora her branch.
    foreach (range(1, 12) as $seed) {
        app()->instance(StudioRandom::class, StudioRandom::seeded($seed));
        $boost = studioBoostOf($this->post, ['created_by_user_id' => $this->admin->id, 'publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => CarbonImmutable::parse('2026-12-01 00:10:00')]);
        $generation = requestStudioDiscussion($this->admin, $boost, ['commentCount' => 3]);

        if (in_array($this->dora->id, $generation->persona_user_ids, true)) {
            $found = [$boost, $generation];

            break;
        }
    }

    expect($found)->not->toBeNull();
    [$boost, $generation] = $found;
    $slot = collect($generation->parameters['slots'])->firstWhere('persona_user_id', $this->dora->id);

    // Anna and Boris wrote replies, not comments on the post: no branch of their own.
    expect($generation->persona_user_ids)->not->toContain($this->anna->id)->not->toContain($this->boris->id)
        ->and($slot['reply_to'])->toBe('posted_3');

    runStudioDiscussionJob($generation);
    applyStudioDiscussion($this->admin, $boost, $generation->fresh());

    $doras = StudioDiscussionNode::query()->where('studio_plan_id', $boost->id)->where('persona_user_id', $this->dora->id)->get();

    expect($doras)->toHaveCount(1)
        ->and($doras->sole())->reply_to_comment_id->toBe($own->id)->parent_id->toBeNull()
        // After the reply she answers, as everything in her branch before it.
        ->and(CarbonImmutable::parse('2026-12-01 00:10:00')->addSeconds($doras->sole()->offset_seconds)->greaterThan(CarbonImmutable::instance($answer->created_at)))->toBeTrue()
        ->and(app(StudioPlanApprovalPreflight::class)->warnings($boost->fresh()))->not->toContain(StudioPlanApprovalWarning::PersonaAlreadyCommented);
});
