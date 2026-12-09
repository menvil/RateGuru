<?php

use App\Enums\MediaStatus;
use App\Enums\PersonaEmojiFrequency;
use App\Models\MediaAsset;
use App\Models\PersonaProfile;
use App\Models\StudioPlan;
use App\Support\StudioAi\StudioDiscussionGenerationCall;
use App\Support\StudioAi\StudioGenerationDryRun;
use App\Support\StudioAi\StudioGenerationMeasurement;
use App\Support\StudioAi\StudioGenerationSample;
use App\Support\StudioAi\StudioImageAnalysisCall;
use App\Support\StudioAi\StudioRandom;
use Database\Factories\StudioPlanTextGenerationFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * studio:generation:measure: the post and the thread written for existing
 * plans as Generate post writes them — the same providers, planners and
 * checks — printed and counted, never kept. Nothing reaches the database,
 * and nothing is sent while Content Studio AI is not configured. Every
 * request here is faked; none reaches OpenAI.
 */
beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
    Http::preventStrayRequests();
    configureStudioDiscussionGeneration();
    app()->instance(StudioRandom::class, StudioRandom::seeded(9));
    [studioPersonaWithProfile(), studioPersonaWithProfile(), studioPersonaWithProfile()];
});

/**
 * OpenAI as the measurement meets it: the post's request answered with the
 * factory's post — or refused, for the first `$refused` of them — and the
 * thread's with a text a slot.
 */
function measuredOpenAi(int $refused = 0): void
{
    $thread = studioThreadResponder();
    $posts = 0;

    Http::fake(['api.openai.com/*' => function (HttpClientRequest $request) use ($thread, $refused, &$posts) {
        if (! isset(studioRequestData($request)['title_slots'])) {
            return $thread($request);
        }

        return ++$posts <= $refused
            ? Http::response(openAiResponseBody('', ['model' => 'gpt-4.1-mini-2025-04-14', 'output' => [['type' => 'message', 'content' => [['type' => 'refusal', 'refusal' => 'No.']]]]]))
            : Http::response(studioImageDescriptionBody());
    }]);
}

/**
 * Every statement that would write, run while the closure runs.
 *
 * @return list<string>
 */
function writesDuring(Closure $run): array
{
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete|replace|truncate|alter|create|drop)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    $run();

    return $writes;
}

it('refuses to run, sending nothing, while Content Studio AI is not configured', function () {
    configureStudioImageAnalysis(['api_key' => null]);
    studioPlanWithStoredPhoto();

    $this->artisan('studio:generation:measure', ['--latest' => 1])
        ->expectsOutputToContain('Content Studio AI is not configured')
        ->assertFailed();

    Http::assertNothingSent();
});

it('asks for the plans by id or the latest ones, and for counts and moods it can run', function (array $options, string $says) {
    $this->artisan('studio:generation:measure', $options)->expectsOutputToContain($says)->assertExitCode(2);

    Http::assertNothingSent();
})->with([
    'neither' => [[], 'Name the plans with --plans=1,2,3, or take the latest ones with --latest=N.'],
    'both' => [['--plans' => '1', '--latest' => 2], 'Name the plans with --plans=1,2,3'],
    'no ids' => [['--plans' => 'one,two'], 'Name 1 to 100 plans by id'],
    'too many latest' => [['--latest' => 101], 'Take 1 to 100 of the latest plans.'],
    'no comments' => [['--latest' => 1, '--comments' => 0], 'Ask for 1 to 40 comments a thread.'],
    'no mood' => [['--latest' => 1, '--mood' => 'shouty'], 'Pin one of the moods: admiring, horny, playful, mixed.'],
]);

it('writes each plan\'s post and thread, prints them with the totals and the model names, and writes nothing to the database', function () {
    measuredOpenAi();
    // No rates for the model that answered: its cost is said to be unknown, never guessed at.
    config(['content_studio.pricing' => []]);
    [$first, $second] = [studioPlanWithStoredPhoto(['language' => 'en']), studioPlanWithStoredPhoto(['language' => 'en'])];
    $rows = fn (): array => collect(['studio_plans', 'studio_plan_image_analyses', 'studio_plan_text_generations', 'studio_plan_discussion_generations', 'studio_plan_discussion_nodes', 'studio_plan_votes', 'studio_plan_actions', 'posts', 'comments'])
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
    $before = $rows();
    $plans = StudioPlan::query()->orderBy('id')->get()->map->getAttributes()->all();

    $writes = writesDuring(fn () => $this->artisan('studio:generation:measure', ['--plans' => "{$first->id},{$second->id}", '--comments' => 3])
        ->expectsOutputToContain('Post model: gpt-6.2-sol · Thread model: gpt-6.2-sol')
        ->expectsOutputToContain("Plans: #{$first->id}, #{$second->id} · 3 comments a thread · mood: drawn for each thread")
        ->expectsOutputToContain("#{$first->id} · English")
        ->expectsOutputToContain('1. '.StudioPlanTextGenerationFactory::titles()[0])
        ->expectsOutputToContain('Thread for "'.StudioPlanTextGenerationFactory::titles()[0].'"')
        ->expectsOutputToContain('Lovely indeed')
        ->expectsOutputToContain('Totals')
        // The same fake post for both: the second leaves out the first one's kept title, the run's memory,
        // and every other title repeats the other post's; no comment of three words does.
        ->expectsOutputToContain('18 of 19 (95%)')
        ->expectsOutputToContain('0 of 6 (0%)')
        // Both posts open their titles alike, and their threads' comments the same three ways.
        ->expectsOutputToContain('Titles open with: a ×2, footprints ×2')
        ->expectsOutputToContain('Comments open with: gorgeous ×2, lovely ×2, stunning ×2')
        ->expectsOutputToContain('Failures: none')
        ->expectsOutputToContain('unknown (content_studio.pricing)')
        ->assertSuccessful());

    expect($writes)->toBe([])
        ->and($rows())->toBe($before)
        ->and(StudioPlan::query()->orderBy('id')->get()->map->getAttributes()->all())->toBe($plans);
    // Two requests a plan: the post with its photo, then the thread.
    Http::assertSentCount(4);
    Queue::assertNothingPushed();
});

it('holds each post against what the run wrote before it, as the site would once kept, still writing nothing', function () {
    measuredOpenAi();
    [$first, $second] = [studioPlanWithStoredPhoto(), studioPlanWithStoredPhoto()];

    $this->artisan('studio:generation:measure', ['--plans' => "{$first->id},{$second->id}", '--comments' => 2])->assertSuccessful();

    $data = collect(Http::recorded())->map(fn (array $pair): array => studioRequestData($pair[0]))->values();
    [$firstPost, $firstThread, $secondPost, $secondThread] = $data->all();

    // The first post is held against the site alone; the second against the first post's title and thread too.
    expect($firstPost['recently_used_titles'])->not->toContain(StudioPlanTextGenerationFactory::titles()[0])
        ->and($secondPost['recently_used_titles'][0])->toBe(StudioPlanTextGenerationFactory::titles()[0])
        ->and($firstThread['recently_used_comments'])->toBe([])
        ->and($secondThread['recently_used_comments'])->toEqualCanonicalizing(['Lovely indeed', 'Gorgeous indeed'])
        ->and(DB::table('studio_plan_text_generations')->count())->toBe(0);
});

it('counts refusals and failures by step, and prices the calls where the model is priced', function () {
    measuredOpenAi(refused: 1);
    config(['content_studio.pricing' => ['gpt-4.1-mini' => ['input' => '1.00', 'output' => '2.00']]]);
    studioPlanWithStoredPhoto();
    studioPlanWithStoredPhoto();

    $this->artisan('studio:generation:measure', ['--latest' => 2, '--comments' => 2, '--mood' => 'admiring'])
        ->expectsOutputToContain('mood: admiring')
        ->expectsOutputToContain("The post wasn't written: provider_refused")
        ->expectsOutputToContain('Failures: post: provider_refused ×1')
        ->expectsOutputToContain('$0.0')
        ->assertSuccessful();
});

it('skips a plan whose media is not ready, or that is not there, saying so', function () {
    measuredOpenAi();
    $ready = studioPlanWithStoredPhoto();
    $processing = StudioPlan::factory()->withImage()->create();
    MediaAsset::query()->whereKey($processing->image_asset_id)->update(['status' => MediaStatus::Processing->value]);

    $this->artisan('studio:generation:measure', ['--plans' => "{$processing->id},{$ready->id},999999", '--comments' => 1])
        ->expectsOutputToContain("Skipped #{$processing->id}: no such plan, or its media is not ready.")
        ->expectsOutputToContain('Skipped #999999')
        ->expectsOutputToContain("Plans: #{$ready->id} · 1 comments a thread")
        ->assertSuccessful();

    Http::assertSentCount(2);
});

it('sends nothing when no plan has ready media', function () {
    StudioPlan::factory()->create();

    $this->artisan('studio:generation:measure', ['--latest' => 5])
        ->expectsOutputToContain('No plan with ready media to write for. Nothing was sent.')
        ->assertSuccessful();

    Http::assertNothingSent();
});

it('writes for a plan named twice once, however its id is written', function () {
    measuredOpenAi();
    $plan = studioPlanWithStoredPhoto();

    $this->artisan('studio:generation:measure', ['--plans' => "{$plan->id},0{$plan->id}, {$plan->id}", '--comments' => 1])
        ->expectsOutputToContain("Plans: #{$plan->id} · 1 comments a thread")
        ->assertSuccessful();

    Http::assertSentCount(2);
});

it('takes the newest plans by when they were made', function () {
    measuredOpenAi();
    // Made later, yet given the lower id — an id is no date.
    $newer = studioPlanWithStoredPhoto(['created_at' => now()]);
    $older = studioPlanWithStoredPhoto(['created_at' => now()->subDay()]);

    $this->artisan('studio:generation:measure', ['--latest' => 1, '--comments' => 1])
        ->expectsOutputToContain("Plans: #{$newer->id} ·")
        ->assertSuccessful();

    expect($newer->id)->toBeLessThan($older->id);
});

it('prices no call at a rate below zero, and says when a call reported no tokens', function () {
    config(['content_studio.pricing' => ['gpt-4.1-mini' => ['input' => '-1.00', 'output' => '2.00']]]);

    expect(StudioGenerationMeasurement::cost('gpt-4.1-mini-2025-04-14', 1000, 1000))->toBeNull()
        ->and(StudioGenerationMeasurement::cost('gpt-4.1-mini-2025-04-14', -5, 1000))->toBeNull();

    config(['content_studio.pricing' => ['gpt-4.1-mini' => ['input' => '1.00', 'output' => '2.00']]]);

    expect((string) StudioGenerationMeasurement::cost('gpt-4.1-mini-2025-04-14', 1_000_000, 500_000))->toBe('2.000000000000');

    $measurement = new StudioGenerationMeasurement([
        new StudioGenerationSample(1, 'en', ['A title'], [], new StudioImageAnalysisCall('gpt-4.1-mini', 900, inputTokens: 100, outputTokens: 50)),
        new StudioGenerationSample(2, 'en', ['B title'], [], new StudioImageAnalysisCall('gpt-4.1-mini', 800)),
    ]);

    expect($measurement->step('post'))->toMatchArray(['calls' => 2, 'input_tokens' => 100, 'output_tokens' => 50, 'unreported' => 1, 'cost' => null]);

    // A thread asked again is two requests; the second one's missing usage is not hidden by the first one's.
    $first = new StudioDiscussionGenerationCall('gpt-4.1-mini', 4000, inputTokens: 100, outputTokens: 50);
    $again = $first->and(new StudioDiscussionGenerationCall('gpt-4.1-mini', 2000));
    $thread = new StudioGenerationMeasurement([new StudioGenerationSample(1, 'en', threadCall: $again), new StudioGenerationSample(2, 'en', threadCall: $first)]);

    expect($thread->step('thread'))->toMatchArray(['calls' => 3, 'latency_ms' => 10000, 'average_ms' => 3333, 'input_tokens' => 200, 'unreported' => 1, 'cost' => null])
        ->and($again->requests)->toBe(2)
        ->and($again->requestsWithoutUsage())->toBe(1);

    $priced = new StudioGenerationMeasurement([new StudioGenerationSample(1, 'en', threadCall: $first->and($first))]);
    expect($priced->step('thread'))->toMatchArray(['calls' => 2, 'unreported' => 0])
        ->and($priced->step('thread')['cost'])->not->toBeNull();
});

it('prices gpt-6.2-sol, and a dated snapshot of it, at the rates the configuration ships', function () {
    // Input and output priced apart: a million in at 2.00, a hundred thousand out at 10.00 a million.
    expect((string) StudioGenerationMeasurement::cost('gpt-6.2-sol', 1_000_000, 100_000))->toBe('3.000000000000')
        ->and((string) StudioGenerationMeasurement::cost('gpt-6.2-sol-2026-11-20', 1_000_000, 100_000))->toBe('3.000000000000');
});

it('holds the run\'s comments newest first by when they come, a reply after a later comment included', function () {
    $sample = new StudioGenerationSample(1, 'en', comments: [
        ['key' => 'c1', 'reply_to' => null, 'persona_user_id' => 1, 'language' => 'en', 'text' => 'First on the post', 'flagged' => false, 'offset_seconds' => 60],
        ['key' => 'c2', 'reply_to' => null, 'persona_user_id' => 2, 'language' => 'en', 'text' => 'Second on the post', 'flagged' => false, 'offset_seconds' => 600],
        ['key' => 'c3', 'reply_to' => 'c1', 'persona_user_id' => 3, 'language' => 'en', 'text' => 'A late reply to the first', 'flagged' => false, 'offset_seconds' => 3600],
    ]);

    expect($sample->commentTextsNewestFirst())->toBe(['A late reply to the first', 'Second on the post', 'First on the post']);
});

it('counts no request for a thread of emoji alone, which the code types', function () {
    // A library of emoji alone, and a Persona who types emoji: every slot is the code's to type.
    keptStudioSamples([['text' => '🔥🔥🔥', 'intents' => ['emoji_only', 'compliment'], 'abouts' => ['nothing_specific'], 'forms' => ['emoji']]]);
    PersonaProfile::query()->update(['emoji_frequency' => PersonaEmojiFrequency::Frequent->value]);
    Http::fake(['api.openai.com/*' => Http::response(studioImageDescriptionBody())]);

    $sample = app(StudioGenerationDryRun::class)->run(studioPlanWithStoredPhoto(), 1);

    expect($sample->threadError)->toBeNull()
        ->and($sample->comments)->toHaveCount(1)
        ->and($sample->threadCall)->toBeNull()
        ->and((new StudioGenerationMeasurement([$sample]))->step('thread'))->toMatchArray(['calls' => 0]);
    // The post's request alone.
    Http::assertSentCount(1);
});
