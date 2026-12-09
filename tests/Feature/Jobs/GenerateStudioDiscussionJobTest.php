<?php

use App\Actions\Studio\DeleteStudioPlanDraftAction;
use App\Enums\MediaType;
use App\Enums\PersonaCasing;
use App\Enums\StudioDiscussionGenerationError;
use App\Enums\StudioDiscussionGenerationMode;
use App\Enums\StudioDiscussionGenerationStatus;
use App\Enums\StudioPlanPublicationMode;
use App\Enums\StudioPlanStatus;
use App\Enums\StudioThreadMood;
use App\Jobs\Studio\GenerateStudioDiscussionJob;
use App\Models\Comment;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\StudioAction;
use App\Models\StudioDiscussionNode;
use App\Models\StudioPlanDiscussionGeneration;
use App\Models\StudioPlanImageAnalysis;
use App\Models\User;
use App\Support\StudioAi\OpenAiStudioThreadWriter;
use App\Support\StudioAi\StudioLanguage;
use App\Support\StudioAi\StudioProjectProfile;
use App\Support\StudioAi\StudioRandom;
use Database\Factories\StudioPlanImageAnalysisFactory;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/**
 * The job that writes one thread generation: one request for the words of
 * every slot — the post, the analysis and the slots as data, never the photo
 * and never a Persona — one more only for the slots the checks turned down,
 * each comment typed as its Persona types, and a proposal kept only when it
 * is a valid one for the plan as it still is. Nothing reaches the plan's
 * discussion, and nothing is sent twice.
 */
beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    configureStudioDiscussionGeneration();
    app()->instance(StudioRandom::class, StudioRandom::seeded(11));
    $this->admin = User::factory()->admin()->create();
    $this->plan = discussionReadyStudioPlan(['created_by_user_id' => $this->admin->id, 'description' => 'Boats asleep in the morning mist.']);
    $this->anna = studioPersonaWithProfile([], ['display_name' => 'Anna the Sailor', 'username' => 'anna_private_handle']);
    $this->boris = studioPersonaWithProfile([], ['display_name' => 'Boris']);
    $this->clara = studioPersonaWithProfile([], ['display_name' => 'Clara']);
});

/** Asks for a whole thread of three comments, admiring. */
function requestThreeComments($test): StudioPlanDiscussionGeneration
{
    return requestStudioDiscussion($test->admin, $test->plan, ['commentCount' => 3, 'mood' => StudioThreadMood::Admiring]);
}

/** The slots a generation was asked with, by key. */
function slotsOf(StudioPlanDiscussionGeneration $generation): array
{
    return collect($generation->parameters['slots'])->keyBy('key')->all();
}

it('runs within the queue\'s timings, once, failing on its timeout', function () {
    $job = new GenerateStudioDiscussionJob(1, 'attempt');

    expect($job->tries)->toBe(1)
        ->and($job->timeout)->toBe(80)
        ->and($job->failOnTimeout)->toBeTrue()
        // Stopped with a margin before Redis could hand the job to another worker.
        ->and($job->timeout)->toBeLessThanOrEqual(config('queue.connections.redis.retry_after') - 10)
        ->and(config('content_studio.discussion_generation.timeout'))->toBe(70)
        ->and(config('content_studio.discussion_generation.connect_timeout') + config('content_studio.discussion_generation.timeout'))->toBeLessThan($job->timeout);
});

it('tells a video\'s thread what the clip is, and how comments under a clip are, beside an analysis that says what moves', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    MediaAsset::query()->whereKey($this->plan->image_asset_id)->update(['media_type' => MediaType::Video, 'duration_ms' => 24_400, 'has_audio' => true]);
    $clipAnalysis = StudioPlanImageAnalysisFactory::description(['viewer_notes' => StudioPlanImageAnalysisFactory::viewerNotes(['motion' => 'she turns slowly towards the camera'])]);
    StudioPlanImageAnalysis::query()->where('studio_plan_id', $this->plan->id)->sole()->forceFill(['result' => $clipAnalysis])->save();

    runStudioDiscussionJob(requestThreeComments($this));

    Http::assertSent(function (HttpClientRequest $request) use ($clipAnalysis): bool {
        expect(studioRequestData($request)['post']['media'])->toBe(['kind' => 'video', 'seconds' => 24, 'sound' => true])
            ->and(studioRequestData($request)['photo_analysis']['viewer_notes']['motion'])->toBe($clipAnalysis['viewer_notes']['motion'])
            ->and($request->data()['instructions'])->toBe(OpenAiStudioThreadWriter::instructions(StudioProjectProfile::current(true), clip: true))
            ->toContain("way people comment on a shared photo.\n".OpenAiStudioThreadWriter::CLIP_NOTE."\n");

        return true;
    });
});

it('tells a video\'s thread nothing of the clip when its analysis says nothing of what moves: one of its poster, or written before', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    MediaAsset::query()->whereKey($this->plan->image_asset_id)->update(['media_type' => MediaType::Video, 'duration_ms' => 24_400, 'has_audio' => true]);
    StudioPlanImageAnalysis::query()->where('studio_plan_id', $this->plan->id)->sole()->forceFill(['result' => StudioPlanImageAnalysisFactory::description(['viewer_notes' => StudioPlanImageAnalysisFactory::viewerNotes()])])->save();

    runStudioDiscussionJob(requestThreeComments($this));

    Http::assertSent(function (HttpClientRequest $request): bool {
        expect(studioRequestData($request)['post'])->not->toHaveKey('media')
            ->and($request->data()['instructions'])->toBe(OpenAiStudioThreadWriter::instructions(StudioProjectProfile::current(true)))
            ->not->toContain(OpenAiStudioThreadWriter::CLIP_NOTE);

        return true;
    });
});

it('writes a whole thread on its slots and keeps it as a proposal with the call\'s metadata, the plan and its discussion untouched', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    $generation = requestThreeComments($this);
    $before = DB::table('studio_plans')->where('id', $this->plan->id)->first();

    runStudioDiscussionJob($generation);

    $slots = slotsOf($generation);
    $nodes = $generation->fresh()->result['nodes'];

    expect($generation->fresh())
        ->status->toBe(StudioDiscussionGenerationStatus::Completed)
        ->error_code->toBeNull()
        ->model->toBe('gpt-4.1-mini-2025-04-14')
        ->request_id->toBe('resp_studio_discussion_test')
        ->input_tokens->toBe(120)
        ->applied_at->toBeNull()
        ->and($generation->fresh()->result['flagged'])->toBe([])
        ->and(array_column($nodes, 'key'))->toBe(array_keys($slots))
        ->and(array_column($nodes, 'body'))->toBe(array_map(fn (int $index): string => STUDIO_THREAD_OPENINGS[$index].' indeed', array_keys(array_values($slots))));

    // Each comment by its slot's Persona, at its slot's time, answering its slot's comment.
    foreach ($nodes as $node) {
        expect($node['persona_user_id'])->toBe($slots[$node['key']]['persona_user_id'])
            ->and($node['offset_seconds'])->toBe($slots[$node['key']]['offset_seconds'])
            ->and($node['parent_key'])->toBe($slots[$node['key']]['reply_to']);
    }

    // Completed is a proposal, not a discussion: nothing of it is in the plan.
    expect(StudioDiscussionNode::query()->exists())->toBeFalse()
        ->and(DB::table('studio_plans')->where('id', $this->plan->id)->first())->toEqual($before)
        ->and(Comment::query()->exists())->toBeFalse()
        ->and(Post::query()->exists())->toBeFalse()
        ->and(StudioAction::query()->exists())->toBeFalse();
});

it('sends the post, the analysis and the slots as data — never the photo, a Persona or anything private of an account', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    $generation = requestThreeComments($this);

    runStudioDiscussionJob($generation);

    Http::assertSentCount(1);
    Http::assertSent(function (HttpClientRequest $request) use ($generation): bool {
        $body = $request->data();
        $data = studioRequestData($request);
        $encoded = json_encode($body);

        expect($body['store'])->toBeFalse()
            ->and($body['model'])->toBe('gpt-6.2-sol')
            ->and($body)->not->toHaveKeys(['previous_response_id', 'tools', 'conversation', 'messages', 'temperature'])
            ->and($body['max_output_tokens'])->toBe(8000)
            ->and($body['instructions'])->toBe(OpenAiStudioThreadWriter::instructions(StudioProjectProfile::current(true)))
            ->and($body['text']['format'])->toBe([
                'type' => 'json_schema',
                'name' => 'studio_thread',
                'strict' => true,
                'schema' => OpenAiStudioThreadWriter::schema(array_keys(slotsOf($generation))),
            ])
            ->and($encoded)->not->toContain('input_image')->not->toContain('data:image')
            ->and($data['post'])->toBe(['title' => 'A quiet harbour at dawn', 'description' => 'Boats asleep in the morning mist.', 'language' => 'English'])
            ->and($data['photo_analysis'])->toBe(StudioPlanImageAnalysisFactory::description())
            ->and($data['existing_comments'])->toBe([])
            ->and(array_column($data['slots'], 'slot'))->toBe(array_keys(slotsOf($generation)))
            ->and($data['slots'][0])->toHaveKeys(['language', 'intent', 'about', 'form', 'tone', 'length', 'examples_like_this'])
            ->and($data['slots'][0])->not->toHaveKeys(['persona_user_id', 'offset_seconds'])
            ->and($encoded)->not->toContain('anna_private_handle')
            ->not->toContain('Anna the Sailor')
            ->not->toContain($this->anna->email)
            ->not->toContain('user_id');

        return true;
    });
});

it('sends nothing, and ends the generation, when the brief leaves the job too little time for a request', function () {
    Http::fake();
    $generation = requestThreeComments($this);
    $job = new GenerateStudioDiscussionJob($generation->id, $generation->attempt_id);
    $job->timeout = GenerateStudioDiscussionJob::MARGIN_SECONDS + GenerateStudioDiscussionJob::LEAST_SECONDS_FOR_THE_REQUEST - 1;

    app()->call([$job, 'handle']);

    Http::assertNothingSent();
    expect($generation->fresh())->status->toBe(StudioDiscussionGenerationStatus::Failed)->error_code->toBe(StudioDiscussionGenerationError::UnexpectedFailure);
});

it('sends nothing when the job is delivered again, or after its generation has ended', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    $generation = requestThreeComments($this);

    runStudioDiscussionJob($generation);
    runStudioDiscussionJob($generation);

    // Another of the plan's, ended before its job ran.
    $ended = StudioPlanDiscussionGeneration::factory()->failed()->create(['studio_plan_id' => $this->plan->id]);
    runStudioDiscussionJob($ended);

    Http::assertSentCount(1);
    expect($generation->fresh()->status)->toBe(StudioDiscussionGenerationStatus::Completed);
});

it('sends nothing, and ends the generation with the reason, when what it is written from changed before the job ran', function (Closure $change, StudioDiscussionGenerationError $error) {
    Http::fake();
    $generation = requestThreeComments($this);

    $change($this);
    runStudioDiscussionJob($generation);

    Http::assertNothingSent();
    expect($generation->fresh())->status->toBe(StudioDiscussionGenerationStatus::Failed)->error_code->toBe($error);
})->with([
    'the title' => [fn ($test) => $test->plan->forceFill(['title' => 'Another title'])->save(), StudioDiscussionGenerationError::StaleContext],
    'the description' => [fn ($test) => $test->plan->forceFill(['description' => 'Another description.'])->save(), StudioDiscussionGenerationError::StaleContext],
    'the language' => [fn ($test) => $test->plan->forceFill(['language' => 'ru'])->save(), StudioDiscussionGenerationError::StaleContext],
    'the photo\'s analysis' => [fn ($test) => StudioPlanImageAnalysis::query()->where('studio_plan_id', $test->plan->id)->update(['result' => json_encode(StudioPlanImageAnalysisFactory::description(['summary' => 'A cat on a roof, seen from below.']))]), StudioDiscussionGenerationError::StaleContext],
    'a Persona\'s habits' => [fn ($test) => collect([$test->anna, $test->boris, $test->clara])->each(fn (User $persona) => $persona->personaProfile->forceFill(['casing' => PersonaCasing::Caps])->save()), StudioDiscussionGenerationError::StaleContext],
    'the discussion' => [fn ($test) => saveStudioDiscussion($test->admin, $test->plan, [discussionNode(['personaUserId' => $test->anna->id, 'body' => 'By hand.'])]), StudioDiscussionGenerationError::StaleContext],
    'the plan approved' => [fn ($test) => $test->plan->forceFill(['status' => StudioPlanStatus::Approved])->save(), StudioDiscussionGenerationError::PlanClosed],
    'the integration switched off' => [fn () => config(['content_studio.image_analysis.enabled' => false]), StudioDiscussionGenerationError::NotConfigured],
]);

it('sends nothing, and ends the generation as stale, for a slot in another language than the post\'s — even one its Persona writes', function () {
    Http::fake();
    // Every Persona writes another language besides the post's, as it did when the thread was asked for.
    $other = collect(supportedLocales())->first(fn (string $code): bool => $code !== $this->plan->language);
    collect([$this->anna, $this->boris, $this->clara])->each(fn (User $persona) => $persona->personaProfile->forceFill(['languages' => [...$persona->personaProfile->languageCodes(), $other]])->save());
    $generation = requestThreeComments($this);
    $parameters = $generation->parameters;
    $parameters['slots'][0]['language'] = $other;
    $generation->forceFill(['parameters' => $parameters])->save();

    runStudioDiscussionJob($generation);

    Http::assertNothingSent();
    expect($generation->fresh())->status->toBe(StudioDiscussionGenerationStatus::Failed)->error_code->toBe(StudioDiscussionGenerationError::StaleContext);
});

it('sends every slot in the post\'s language, a Persona who does not write it — nobody left who does — writing it all the same', function () {
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    // A post in another language than the three Personas' own, and one Persona who writes it.
    $post = collect(supportedLocales())->first(fn (string $code): bool => ! in_array($code, $this->anna->personaProfile->languageCodes(), true));
    $this->plan->forceFill(['language' => $post])->save();
    $writer = studioPersonaWithProfile(['languages' => [$post]]);

    $generation = requestThreeComments($this);
    $slots = slotsOf($generation);

    expect(array_column($slots, 'persona_user_id'))->toContain($writer->id)
        ->and(array_unique(array_column($slots, 'language')))->toBe([$post]);

    runStudioDiscussionJob($generation);

    Http::assertSent(function (HttpClientRequest $request) use ($post): bool {
        expect(array_unique(array_column(studioRequestData($request)['slots'], 'language')))->toBe([StudioLanguage::name($post)]);

        return true;
    });
    expect($generation->fresh()->status)->toBe(StudioDiscussionGenerationStatus::Completed);
});

it('sends nothing for a plan deleted before the job ran, and leaves nothing behind', function () {
    Http::fake();
    $generation = requestThreeComments($this);

    app(DeleteStudioPlanDraftAction::class)->handle($this->admin, $this->plan, 1);
    runStudioDiscussionJob($generation);

    Http::assertNothingSent();
    expect(StudioPlanDiscussionGeneration::query()->exists())->toBeFalse();
});

it('ends the generation with the provider\'s reason, keeping the call\'s metadata and nothing it said', function (Closure $response, StudioDiscussionGenerationError $error) {
    Http::fake(['api.openai.com/*' => $response]);
    $generation = requestThreeComments($this);

    runStudioDiscussionJob($generation);

    expect($generation->fresh())->status->toBe(StudioDiscussionGenerationStatus::Failed)->error_code->toBe($error)->result->toBeNull()
        ->and(StudioDiscussionNode::query()->exists())->toBeFalse();
})->with([
    'HTTP 401' => [fn () => Http::response(['error' => ['message' => 'Incorrect API key sk-live-oops']], 401), StudioDiscussionGenerationError::AuthenticationFailed],
    'HTTP 429' => [fn () => Http::response(['error' => ['message' => 'Slow down.']], 429), StudioDiscussionGenerationError::RateLimited],
    'HTTP 500' => [fn () => Http::response('Oops', 500), StudioDiscussionGenerationError::ProviderUnavailable],
    'HTTP 400' => [fn () => Http::response(['error' => ['message' => 'Bad model.']], 400), StudioDiscussionGenerationError::ProviderRejected],
    'a timeout' => [fn () => throw new ConnectException('cURL error 28: Operation timed out', new PsrRequest('POST', 'https://api.openai.com/v1/responses')), StudioDiscussionGenerationError::ProviderTimeout],
    'a refusal' => [fn () => Http::response(openAiResponseBody('', ['output' => [['type' => 'message', 'content' => [['type' => 'refusal', 'refusal' => 'No.']]]]])), StudioDiscussionGenerationError::ProviderRefused],
    'an incomplete answer' => [fn () => Http::response(studioThreadBody(['c1' => 'One.'], ['status' => 'incomplete'])), StudioDiscussionGenerationError::InvalidProviderResponse],
    'no comment at all, twice' => [fn () => Http::response(studioThreadBody([])), StudioDiscussionGenerationError::InvalidProviderResponse],
]);

it('drops a proposal that came back after the post, a Persona or the discussion changed', function (Closure $change) {
    $generation = requestThreeComments($this);
    $respond = studioThreadResponder();
    Http::fake(['api.openai.com/*' => function (HttpClientRequest $request) use ($change, $respond) {
        // Meanwhile, while the provider writes.
        $change($this);

        return $respond($request);
    }]);

    runStudioDiscussionJob($generation);

    expect($generation->fresh())->status->toBe(StudioDiscussionGenerationStatus::Failed)->error_code->toBe(StudioDiscussionGenerationError::StaleContext)->result->toBeNull()
        ->and($generation->fresh()->model)->toBe('gpt-4.1-mini-2025-04-14');
})->with([
    'the title' => [fn ($test) => $test->plan->forceFill(['title' => 'Changed meanwhile'])->save()],
    'a Persona\'s typos' => [fn ($test) => collect([$test->anna, $test->boris, $test->clara])->each(fn (User $persona) => $persona->personaProfile->forceFill(['typos' => 'many'])->save())],
    'the discussion' => [fn ($test) => saveStudioDiscussion($test->admin, $test->plan, [discussionNode(['personaUserId' => $test->anna->id, 'body' => 'By hand.'])])],
]);

it('keeps the proposal when only the plan\'s date was saved meanwhile — the discussion is relative to it', function () {
    $generation = requestThreeComments($this);
    $respond = studioThreadResponder();
    Http::fake(['api.openai.com/*' => function (HttpClientRequest $request) use ($respond) {
        $this->plan->forceFill(['publication_mode' => StudioPlanPublicationMode::AtDate, 'publish_at' => '2024-01-01 10:00:00', 'lock_version' => 5])->save();

        return $respond($request);
    }]);

    runStudioDiscussionJob($generation);

    expect($generation->fresh()->status)->toBe(StudioDiscussionGenerationStatus::Completed);
});

it('holds no transaction open while it waits for the provider', function () {
    $generation = requestThreeComments($this);
    $outside = DB::transactionLevel();
    $during = null;
    $respond = studioThreadResponder();

    Http::fake(['api.openai.com/*' => function (HttpClientRequest $request) use (&$during, $respond) {
        $during = DB::transactionLevel();

        return $respond($request);
    }]);

    runStudioDiscussionJob($generation);

    expect($during)->toBe($outside);
});

it('asks once more, for the turned-down comments alone, and keeps what it writes then', function () {
    $generation = requestThreeComments($this);
    $keys = array_keys(slotsOf($generation));
    $first = array_combine($keys, ['Gorgeous light today', 'Gorgeous mist too', 'Lovely boats here']);

    Http::fakeSequence('api.openai.com/*')
        // The second opens with the same word as the first.
        ->push(studioThreadBody($first))
        ->push(studioThreadBody([$keys[1] => 'Stunning mist too']));

    runStudioDiscussionJob($generation);

    $requests = Http::recorded();
    $again = studioRequestData($requests[1][0]);

    expect($requests)->toHaveCount(2)
        ->and(array_column($again['slots'], 'slot'))->toBe([$keys[1]])
        // The comments kept are the thread now; the one turned down is already used.
        ->and(array_column($again['existing_comments'], 'text'))->toBe(['Gorgeous light today', 'Lovely boats here'])
        ->and($again['recently_used_comments'])->toContain('Gorgeous mist too')
        ->and(array_column($generation->fresh()->result['nodes'], 'body'))->toBe(['Gorgeous light today', 'Stunning mist too', 'Lovely boats here'])
        ->and($generation->fresh()->result['flagged'])->toBe([])
        ->and($generation->fresh()->input_tokens)->toBe(240);
});

it('keeps a comment that fails the checks twice, flagged for the editor', function () {
    $generation = requestThreeComments($this);
    $keys = array_keys(slotsOf($generation));

    Http::fakeSequence('api.openai.com/*')
        ->push(studioThreadBody(array_combine($keys, ['Solid 9/10', 'Easily 10/10', 'Lovely boats here'])))
        ->push(studioThreadBody([$keys[1] => 'Another 10/10']));

    runStudioDiscussionJob($generation);

    expect(Http::recorded())->toHaveCount(2)
        ->and($generation->fresh()->status)->toBe(StudioDiscussionGenerationStatus::Completed)
        ->and(array_column($generation->fresh()->result['nodes'], 'body'))->toBe(['Solid 9/10', 'Another 10/10', 'Lovely boats here'])
        ->and($generation->fresh()->result['flagged'])->toBe([$keys[1]]);
});

it('types each comment as its Persona types', function () {
    collect([$this->anna, $this->boris, $this->clara])->each(fn (User $persona) => $persona->personaProfile->forceFill(['casing' => PersonaCasing::Lower])->save());
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    $generation = requestThreeComments($this);

    runStudioDiscussionJob($generation);

    expect(array_column($generation->fresh()->result['nodes'], 'body'))->toBe(['lovely indeed', 'gorgeous indeed', 'stunning indeed']);
});

it('writes one comment again on its slot, with the rest of the thread as it is', function (StudioDiscussionGenerationMode $mode, string $target, ?string $replyTo) {
    $saved = savedStudioBranchFixture($this->admin, $this->plan, $this->anna, $this->boris);
    Http::fake(['api.openai.com/*' => Http::response(studioThreadBody(['c1' => 'Such light this morning']))]);
    $generation = requestStudioDiscussion($this->admin, $this->plan, ['mode' => $mode, 'targetNodeId' => $saved->ids[$target]]);

    runStudioDiscussionJob($generation);

    expect($generation->fresh()->status)->toBe(StudioDiscussionGenerationStatus::Completed)
        ->and($generation->fresh()->result['bodies'])->toBe([['node_id' => $saved->ids[$target], 'body' => 'Such light this morning']]);
    Http::assertSent(function (HttpClientRequest $request) use ($replyTo, $target): bool {
        $data = studioRequestData($request);
        $old = ['a' => 'Lovely light.', 'a2' => 'Thank you.'][$target];

        // Every other comment, by its alias, so the model knows what it answers.
        expect(array_column($data['existing_comments'], 'text'))->not->toContain($old)
            ->and($data['existing_comments'])->toHaveCount(3)
            ->and($data['slots'])->toHaveCount(1)
            ->and($data['slots'][0]['slot'])->toBe('c1')
            ->and($data['slots'][0]['reply_to'] ?? null)->toBe($replyTo)
            ->and($data['recently_used_comments'])->toContain($old);

        return true;
    });
})->with([
    'a comment' => [StudioDiscussionGenerationMode::RegenerateComment, 'a', null],
    'a reply' => [StudioDiscussionGenerationMode::RegenerateReply, 'a2', 'existing_1'],
]);

it('ends its generation, and only its own unfinished one, when the job fails', function () {
    $generation = requestThreeComments($this);
    $earlier = StudioPlanDiscussionGeneration::factory()->completed()->create(['studio_plan_id' => $this->plan->id]);

    (new GenerateStudioDiscussionJob($generation->id, $generation->attempt_id))->failed(new RuntimeException('Boom.'));
    (new GenerateStudioDiscussionJob($earlier->id, $earlier->attempt_id))->failed(new RuntimeException('Boom.'));

    expect($generation->fresh())->status->toBe(StudioDiscussionGenerationStatus::Failed)->error_code->toBe(StudioDiscussionGenerationError::UnexpectedFailure)
        ->and($earlier->fresh()->status)->toBe(StudioDiscussionGenerationStatus::Completed);
});

it('logs its start and end with metadata only — no key, no post, no comment', function () {
    Log::spy();
    Http::fake(['api.openai.com/*' => studioThreadResponder()]);
    $generation = requestThreeComments($this);

    runStudioDiscussionJob($generation);

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'studio.discussion_generation.started'
        && $context['generation_id'] === $generation->id && $context['mode'] === 'full_discussion');
    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'studio.discussion_generation.completed'
        && $context['generation_id'] === $generation->id
        && $context['nodes'] === 3
        && $context['flagged'] === 0
        && $context['model'] === 'gpt-4.1-mini-2025-04-14'
        && $context['provider_request_id'] === 'resp_studio_discussion_test'
        && $context['input_tokens'] === 120
        && is_int($context['latency_ms']));
    Log::shouldNotHaveReceived('info', fn (string $message, array $context): bool => str_contains(json_encode($context), STUDIO_ANALYSIS_TEST_API_KEY)
        || str_contains(json_encode($context), 'harbour')
        || str_contains(json_encode($context), 'indeed'));
});

it('logs a failure with its reason', function () {
    Log::spy();
    Http::fake(['api.openai.com/*' => Http::response('Oops', 503)]);

    runStudioDiscussionJob(requestThreeComments($this));

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'studio.discussion_generation.failed'
        && $context['error_code'] === 'provider_unavailable'
        && $context['http_status'] === 503);
});
