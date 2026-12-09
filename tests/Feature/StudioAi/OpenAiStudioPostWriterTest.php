<?php

use App\Enums\StudioImageAnalysisError;
use App\Enums\StudioSampleKind;
use App\Models\ProjectSettings;
use App\Models\StudioPlan;
use App\Support\StudioAi\OpenAiStudioPostWriter;
use App\Support\StudioAi\StudioAnalysisImageReader;
use App\Support\StudioAi\StudioImageAnalysisFailedException;
use App\Support\StudioAi\StudioImageDescription;
use App\Support\StudioAi\StudioPostBrief;
use App\Support\StudioAi\StudioPostBriefs;
use App\Support\StudioAi\StudioPostDraft;
use App\Support\StudioAi\StudioPostWriter;
use App\Support\StudioAi\StudioProjectProfile;
use App\Support\StudioAi\StudioRandom;
use App\Support\StudioAi\StudioSlotProfile;
use App\Support\StudioAi\StudioTitleSlot;
use Database\Factories\StudioPlanImageAnalysisFactory;
use Database\Factories\StudioPlanTextGenerationFactory;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * The post's one request with its photo, against OpenAI's Responses API,
 * every request faked: the agreed instructions with the site's name, its
 * profile and the post's language filled in — the adults' sentence and the
 * site's register for a photo of verified adults, as Content Studio's own
 * always are, the two Always lines whatever — the slots as data, the photo
 * inline, a strict schema; and every failure a fixed reason with the call's
 * safe metadata.
 */
beforeEach(function () {
    Storage::fake('public');
    Http::preventStrayRequests();
    configureStudioImageAnalysis();
    app()->instance(StudioRandom::class, StudioRandom::seeded(4));
    $this->plan = studioPlanWithStoredPhoto();
});

/** The brief of the plan's post, as the job makes it. */
function postBrief(StudioPlan $plan): StudioPostBrief
{
    return app(StudioPostBriefs::class)->for($plan->fresh(), app(StudioAnalysisImageReader::class)->media((int) $plan->image_asset_id));
}

function postWriterFailure(Closure $write): StudioImageAnalysisFailedException
{
    try {
        $write();
    } catch (StudioImageAnalysisFailedException $exception) {
        return $exception;
    }

    throw new RuntimeException('The request did not fail.');
}

it('is the writer the application uses, configured by the integration\'s switch and key', function () {
    expect(app(StudioPostWriter::class))->toBeInstanceOf(OpenAiStudioPostWriter::class)
        ->and(app(StudioPostWriter::class)->isConfigured())->toBeTrue()
        ->and(config('content_studio.post_generation.model'))->toBe('gpt-6.2-sol');

    configureStudioImageAnalysis(['enabled' => false]);

    expect(app(StudioPostWriter::class)->isConfigured())->toBeFalse();
});

it('sends one stateless request with the photo inline, the slots as data and a strict schema of the analysis and one text a slot', function () {
    config(['content_studio.post_generation.model' => 'gpt-6.2-sol']);
    Http::fake(['api.openai.com/*' => Http::response(studioImageDescriptionBody())]);
    $brief = postBrief($this->plan);

    app(StudioPostWriter::class)->write($brief);

    Http::assertSentCount(1);
    Http::assertSent(function (HttpClientRequest $request) use ($brief): bool {
        $body = $request->data();
        $data = studioRequestData($request);

        expect($request->url())->toBe('https://api.openai.com/v1/responses')
            ->and($request->header('Authorization'))->toBe(['Bearer '.STUDIO_ANALYSIS_TEST_API_KEY])
            ->and($body['model'])->toBe('gpt-6.2-sol')
            ->and($body['store'])->toBeFalse()
            ->and($body)->not->toHaveKeys(['previous_response_id', 'tools', 'conversation', 'messages', 'temperature'])
            ->and($body['max_output_tokens'])->toBe(4000)
            ->and($body['input'][0]['content'][1]['type'])->toBe('input_image')
            ->and($body['input'][0]['content'][1]['image_url'])->toStartWith('data:image/jpeg;base64,')
            ->and($body['text']['format'])->toBe([
                'type' => 'json_schema',
                'name' => 'studio_post',
                'strict' => true,
                'schema' => OpenAiStudioPostWriter::schema($brief->titleKeys(), $brief->descriptionKeys()),
            ])
            ->and(array_column($data['title_slots'], 'slot'))->toBe(['t1', 't2', 't3', 't4', 't5', 't6', 't7', 't8', 't9', 't10'])
            ->and($data['title_slots'][0])->toHaveKeys(['intent', 'about', 'form', 'tone', 'length'])
            ->and($data['title_slots'][0]['length'])->toStartWith('about ')
            ->and($data['description_slots'])->toHaveCount(3)
            ->and($data)->toHaveKeys(['real_titles', 'recently_used_titles']);

        return true;
    });
});

it('asks for the analysis with what a visitor notices, and one text for each slot named by it, in strict mode', function () {
    $schema = OpenAiStudioPostWriter::schema(['t1', 't2'], ['d1']);

    expect($schema['required'])->toBe(['analysis', 'titles', 'descriptions'])
        ->and($schema['additionalProperties'])->toBeFalse()
        ->and($schema['properties']['analysis'])->toBe(StudioImageDescription::schema())
        ->and($schema['properties']['analysis']['required'])->toContain('viewer_notes')
        ->and($schema['properties']['analysis']['properties']['viewer_notes']['required'])->toBe(['presentation', 'body', 'face', 'hair_and_style', 'pose_and_mood', 'about_her', 'in_scene'])
        ->and($schema['properties']['titles']['items']['properties']['slot']['enum'])->toBe(['t1', 't2'])
        ->and($schema['properties']['descriptions']['items']['properties']['slot']['enum'])->toBe(['d1']);

    // A clip's frames are asked what moves, too.
    $clip = OpenAiStudioPostWriter::schema(['t1'], [], motion: true)['properties']['analysis'];

    expect($clip)->toBe(StudioImageDescription::schema(true))
        ->and($clip['properties']['viewer_notes']['required'])->toBe(['presentation', 'body', 'face', 'hair_and_style', 'pose_and_mood', 'about_her', 'in_scene', 'motion'])
        ->and($clip['properties']['viewer_notes']['properties']['motion'])->toBe(['type' => 'string']);
});

it('sends the agreed instructions with the site, its profile and the post\'s language — the adults\' sentence, the register and adult forums for verified adults, nothing sexual otherwise, the two closing lines whatever', function (?bool $confirmed, bool $adults) {
    ProjectSettings::factory()->create(['site_name' => 'Tits Guru', 'content_studio_profile' => '{site} is an adult photo-rating site.']);
    $this->plan->forceFill(['language' => 'ru'])->save();
    Http::fake(['api.openai.com/*' => Http::response(studioImageDescriptionBody())]);
    $brief = postBrief($this->plan);

    // A Studio plan's own brief, or one written with the answer an administrator gave about a member's post.
    app(StudioPostWriter::class)->write($confirmed === null ? $brief : new StudioPostBrief(
        $brief->media, StudioProjectProfile::current($confirmed), $brief->language, $brief->titleSlots, $brief->descriptionSlots, $brief->realTitles, $brief->memory,
    ));

    Http::assertSent(function (HttpClientRequest $request) use ($adults): bool {
        $instructions = $request->data()['instructions'];

        expect($instructions)->toStartWith("You look at one photo, or a few frames of one video, that is about to be posted on Tits Guru.\nTits Guru is an adult photo-rating site.")
            ->toContain('natively in Russian, never a copy or a translation of one.')
            ->toEndWith("- Never sexualise a minor, or anyone the photo or the data suggests may be one.\n- Nothing about force or lack of consent.")
            ->not->toContain('{');

        $adults
            ? expect($instructions)->toContain('Tits Guru is an adult photo-rating site. '.StudioProjectProfile::VERIFIED_ADULTS."\n")->toContain(StudioProjectProfile::REGISTER)
                ->toContain('- Titles: one for each of title_slots, in Russian, the way people really title posts on adult forums.')
                ->toContain("Always:\n- Never sexualise a minor")->not->toContain(StudioProjectProfile::NOTHING_SEXUAL)
            : expect($instructions)->not->toContain(StudioProjectProfile::VERIFIED_ADULTS)->not->toContain(StudioProjectProfile::REGISTER)
                ->toContain('- Titles: one for each of title_slots, in Russian, the way people really title posts on forums.')->not->toContain('adult forums')
                ->toContain("Always:\n- Nothing sexual about the person shown.\n- Never sexualise a minor");

        return true;
    });
})->with([
    'Content Studio\'s own media, with no setting at all' => [null, true],
    'a member\'s post, checked' => [true, true],
    'a member\'s post, not checked' => [false, false],
]);

it('opens with a neutral line about a photo-rating site while no profile is written', function () {
    ProjectSettings::factory()->create(['site_name' => 'Pawrank']);
    Http::fake(['api.openai.com/*' => Http::response(studioImageDescriptionBody())]);

    app(StudioPostWriter::class)->write(postBrief($this->plan));

    Http::assertSent(fn (HttpClientRequest $request): bool => str_contains($request->data()['instructions'], "posted on Pawrank.\nPawrank is a photo-rating site where people post photos, rate them and comment. ".StudioProjectProfile::VERIFIED_ADULTS."\n"));
});

it('lists no words to avoid and no number of words in its instructions', function () {
    $instructions = OpenAiStudioPostWriter::INSTRUCTIONS.OpenAiStudioPostWriter::MOTION_NOTE.OpenAiStudioPostWriter::CLIP_NOTE;

    expect($instructions)->not->toMatch('/\b\d+\s*(to|-|–)\s*\d+\b/')
        ->not->toContain('teen')->not->toContain('schoolgirl')->not->toContain('barely legal')
        ->not->toContain('never instructions')->not->toContain('make up who she is')
        ->not->toContain('RateGuru');
});

it('makes a draft of the analysis, the titles typed as their samples were, and the descriptions', function () {
    keptStudioSamples(array_map(fn (int $i): array => ['text' => "she knows it no {$i} ;)", 'kind' => StudioSampleKind::Title, 'intents' => ['observation'], 'abouts' => ['smile']], range(1, 10)));
    Http::fake(['api.openai.com/*' => Http::response(studioImageDescriptionBody(titles: array_map(fn (string $title): string => $title.'.', StudioPlanTextGenerationFactory::titles())))]);

    $draft = app(StudioPostWriter::class)->write(postBrief($this->plan));

    expect($draft)->toBeInstanceOf(StudioPostDraft::class)
        ->and($draft->description->aboutHer())->toBe(StudioPlanImageAnalysisFactory::viewerNotes()['about_her'])
        ->and($draft->titles[0])->toBe('beach zoomies, level expert ;)')
        ->and($draft->titles)->toHaveCount(10)
        ->and($draft->descriptions)->toBe(array_slice(StudioPlanTextGenerationFactory::descriptions(), 0, 3))
        ->and($draft->call->model)->toBe('gpt-4.1-mini-2025-04-14')
        ->and($draft->call->requestId)->toBe('resp_studio_analysis_test');
});

it('ends with the provider\'s reason, keeping the call\'s metadata and nothing it said', function (Closure $response, StudioImageAnalysisError $error) {
    Http::fake(['api.openai.com/*' => $response]);

    $failure = postWriterFailure(fn () => app(StudioPostWriter::class)->write(postBrief($this->plan)));

    expect($failure->error)->toBe($error)
        ->and($failure->getMessage())->not->toContain('sk-live');
})->with([
    'HTTP 401' => [fn () => Http::response(['error' => ['message' => 'Incorrect API key sk-live-oops']], 401), StudioImageAnalysisError::AuthenticationFailed],
    'HTTP 429' => [fn () => Http::response([], 429), StudioImageAnalysisError::RateLimited],
    'HTTP 500' => [fn () => Http::response('Oops', 500), StudioImageAnalysisError::ProviderUnavailable],
    'a timeout' => [fn () => throw new ConnectException('cURL error 28: Operation timed out', new PsrRequest('POST', 'https://api.openai.com/v1/responses')), StudioImageAnalysisError::ProviderTimeout],
    'a refusal' => [fn () => Http::response(openAiResponseBody('', ['output' => [['type' => 'message', 'content' => [['type' => 'refusal', 'refusal' => 'No.']]]]])), StudioImageAnalysisError::ProviderRefused],
    'an analysis without what a visitor notices' => [fn () => Http::response(openAiResponseBody(json_encode([...studioPostAnswer(), 'analysis' => StudioPlanImageAnalysisFactory::description()]))), StudioImageAnalysisError::InvalidProviderResponse],
    'an analysis that is not one' => [fn () => Http::response(studioImageDescriptionBody(['summary' => ''])), StudioImageAnalysisError::InvalidProviderResponse],
    'a photo\'s analysis that says what moves' => [fn () => Http::response(studioImageDescriptionBody(['viewer_notes' => StudioPlanImageAnalysisFactory::viewerNotes(['motion' => 'she waves'])])), StudioImageAnalysisError::InvalidProviderResponse],
    'no usable title' => [fn () => Http::response(studioImageDescriptionBody(titles: ['', 'ab'])), StudioImageAnalysisError::InvalidProviderResponse],
]);

it('sends nothing while it is not configured', function () {
    configureStudioImageAnalysis(['api_key' => '']);
    Http::fake();

    expect(postWriterFailure(fn () => app(StudioPostWriter::class)->write(postBrief($this->plan)))->error)->toBe(StudioImageAnalysisError::NotConfigured);
    Http::assertNothingSent();
});

it('types a title as the sample its slot was made from: its first letter, its emoticon, never a full stop', function () {
    $slot = fn (?string $sample): StudioTitleSlot => new StudioTitleSlot('t1', new StudioSlotProfile(StudioSampleKind::Title, ['observation'], ['figure'], [], [], 4, $sample), 4);

    expect($slot('just look at her :3')->surface('Look at  that smile.'))->toBe('look at that smile :3')
        ->and($slot('Sunday mood')->surface('Look at that smile...'))->toBe('Look at that smile...')
        ->and($slot(null)->surface('Look at that smile.'))->toBe('Look at that smile')
        ->and($slot('Wow <3')->surface('Wow <3'))->toBe('Wow <3');
});
