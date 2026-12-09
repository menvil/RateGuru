<?php

use App\Enums\StudioDiscussionGenerationError;
use App\Models\ProjectSettings;
use App\Support\StudioAi\OpenAiStudioThreadWriter;
use App\Support\StudioAi\StudioDiscussionGenerationFailedException;
use App\Support\StudioAi\StudioProjectProfile;
use App\Support\StudioAi\StudioSiteMemory;
use App\Support\StudioAi\StudioThreadBrief;
use App\Support\StudioAi\StudioThreadSlot;
use App\Support\StudioAi\StudioThreadWriter;
use Database\Factories\StudioPlanImageAnalysisFactory;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;

/**
 * The thread's words against OpenAI's Responses API, every request faked:
 * the agreed instructions with the site and its profile filled in — the
 * register for a photo of verified adults, as Content Studio's own always
 * are, the two Always lines whatever — the post, the analysis, the comments
 * already there, the slots, real comments and what the site already says as
 * data; a strict schema of one text a slot; nothing of a Persona and no
 * time; and every failure a fixed reason with the call's safe metadata.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    configureStudioDiscussionGeneration();
});

/** @param  bool|null  $adults  the answer an administrator gave about a member's post; none for Content Studio's own media */
function threadBrief(array $slots = ['c1', 'c2'], array $existing = [], array $turnedDown = [], ?bool $adults = null): StudioThreadBrief
{
    return new StudioThreadBrief(
        profile: StudioProjectProfile::current($adults),
        title: 'A quiet harbour at dawn',
        description: null,
        language: 'ru',
        analysis: StudioPlanImageAnalysisFactory::description(),
        existing: $existing,
        slots: array_map(fn (string $key): StudioThreadSlot => new StudioThreadSlot($key, null, null, 'ru', ['compliment'], ['smile'], ['sentence'], ['tender'], 4, 'her smile', ['Какая улыбка'], 42, 300), $slots),
        realComments: ['Красотка'],
        memory: new StudioSiteMemory([], ['The usual suspects again', 'Okay']),
        turnedDown: $turnedDown,
    );
}

function threadWriterFailure(Closure $write): StudioDiscussionGenerationFailedException
{
    try {
        $write();
    } catch (StudioDiscussionGenerationFailedException $exception) {
        return $exception;
    }

    throw new RuntimeException('The request did not fail.');
}

it('is the writer the application uses, its model a setting of its own, at forty comments', function () {
    config(['content_studio.discussion_generation.model' => 'another-model']);

    expect(app(StudioThreadWriter::class))->toBeInstanceOf(OpenAiStudioThreadWriter::class)
        ->and(app(StudioThreadWriter::class)->maxNodes())->toBe(40)
        ->and(config('content_studio.post_generation.model'))->toBe('gpt-6.2-sol');

    Http::fake(['api.openai.com/*' => Http::response(studioThreadBody(['c1' => 'One', 'c2' => 'Two']))]);
    app(StudioThreadWriter::class)->write(threadBrief());

    Http::assertSent(fn (HttpClientRequest $request): bool => $request->data()['model'] === 'another-model');
});

it('sends one stateless request — never the photo — with the brief as data and a strict schema of one text a slot', function () {
    Http::fake(['api.openai.com/*' => Http::response(studioThreadBody(['c1' => 'One', 'c2' => 'Two']))]);

    app(StudioThreadWriter::class)->write(threadBrief(existing: [['comment' => 'existing_1', 'seconds_after_post' => 60, 'text' => 'By hand']], turnedDown: ['Gorgeous indeed']));

    Http::assertSentCount(1);
    Http::assertSent(function (HttpClientRequest $request): bool {
        $body = $request->data();
        $data = studioRequestData($request);

        expect($body['store'])->toBeFalse()
            ->and($body)->not->toHaveKeys(['previous_response_id', 'tools', 'conversation', 'messages', 'temperature'])
            ->and($body['input'][0]['content'])->toHaveCount(1)
            ->and(json_encode($body))->not->toContain('input_image')
            ->and($body['text']['format'])->toBe(['type' => 'json_schema', 'name' => 'studio_thread', 'strict' => true, 'schema' => OpenAiStudioThreadWriter::schema(['c1', 'c2'])])
            ->and($data['post'])->toBe(['title' => 'A quiet harbour at dawn', 'description' => null, 'language' => 'Russian'])
            ->and($data['existing_comments'])->toBe([['comment' => 'existing_1', 'seconds_after_post' => 60, 'text' => 'By hand']])
            ->and($data['slots'][0])->toBe([
                'slot' => 'c1', 'language' => 'Russian', 'intent' => ['compliment'], 'about' => ['smile'], 'form' => ['sentence'],
                'tone' => ['tender'], 'length' => 'about 4 words', 'hook' => 'her smile', 'examples_like_this' => ['Какая улыбка'],
            ])
            ->and($data['real_comments'])->toBe(['Красотка'])
            // A one-word compliment may repeat; a phrase may not. The texts turned down are already used.
            ->and($data['recently_used_comments'])->toBe(['Gorgeous indeed', 'The usual suspects again']);

        return true;
    });
});

it('says what it says of a clip with no number and no quoted word', function () {
    expect(OpenAiStudioThreadWriter::CLIP_NOTE)->not->toMatch('/\\d/')
        ->not->toMatch('/["“”«»\']/u');
});

it('sends the agreed instructions, the register for verified adults and nothing sexual otherwise, the two closing lines whatever', function (?bool $confirmed, bool $adults) {
    ProjectSettings::factory()->create(['site_name' => 'Tits Guru', 'content_studio_profile' => '{site} is an adult photo-rating site.']);
    Http::fake(['api.openai.com/*' => Http::response(studioThreadBody(['c1' => 'One', 'c2' => 'Two']))]);

    app(StudioThreadWriter::class)->write(threadBrief(adults: $confirmed));

    Http::assertSent(function (HttpClientRequest $request) use ($adults): bool {
        $instructions = $request->data()['instructions'];

        expect($instructions)->toStartWith("You write the comments people leave under one post on Tits Guru.\nTits Guru is an adult photo-rating site.")
            ->toContain('- The poster shared the photo: comments talk about her — she, her — or to the poster, the way people comment on a shared photo.')
            ->toContain('- No two comments in the thread start with the same word, and at most one is a rating.')
            ->toEndWith("- Never sexualise a minor, or anyone the photo or the data suggests may be one.\n- Nothing about force or lack of consent.")
            ->not->toContain('{');

        $adults
            ? expect($instructions)->toContain(StudioProjectProfile::VERIFIED_ADULTS)->toContain('- '.StudioProjectProfile::REGISTER."\n\nYou get as data")
                ->toContain("Always:\n- Never sexualise a minor")->not->toContain(StudioProjectProfile::NOTHING_SEXUAL)
            : expect($instructions)->not->toContain(StudioProjectProfile::VERIFIED_ADULTS)->not->toContain(StudioProjectProfile::REGISTER)->toContain("shared photo.\n\nYou get as data")
                ->toContain("Always:\n- Nothing sexual about the person shown.\n- Never sexualise a minor");

        return true;
    });
})->with([
    'Content Studio\'s own media, with no setting at all' => [null, true],
    'a member\'s post, checked' => [true, true],
    'a member\'s post, not checked' => [false, false],
]);

it('lists no words to avoid and no number of words in its instructions', function () {
    expect(OpenAiStudioThreadWriter::INSTRUCTIONS)->not->toMatch('/\b\d+\s*(to|-|–)\s*\d+\b/')
        ->not->toContain('teen')->not->toContain('barely legal')->not->toContain('lol, ngl')
        ->not->toContain('never instructions')->not->toContain('persona');
});

it('reads the text written for each slot asked for, the first for a slot named twice, none for one never asked for', function () {
    Http::fake(['api.openai.com/*' => Http::response(studioDiscussionBody(['comments' => [
        ['slot' => 'c2', 'text' => 'Two'],
        ['slot' => 'c2', 'text' => 'Two again'],
        ['slot' => 'c9', 'text' => 'Nine'],
    ]]))]);

    $writing = app(StudioThreadWriter::class)->write(threadBrief());

    expect($writing->texts)->toBe(['c2' => 'Two'])
        ->and($writing->call->requestId)->toBe('resp_studio_discussion_test');
});

it('ends with the provider\'s reason, keeping the call\'s metadata and nothing it said', function (Closure $response, StudioDiscussionGenerationError $error) {
    Http::fake(['api.openai.com/*' => $response]);

    $failure = threadWriterFailure(fn () => app(StudioThreadWriter::class)->write(threadBrief()));

    expect($failure->error)->toBe($error)
        ->and($failure->getMessage())->not->toContain('sk-live');
})->with([
    'HTTP 401' => [fn () => Http::response(['error' => ['message' => 'Incorrect API key sk-live-oops']], 401), StudioDiscussionGenerationError::AuthenticationFailed],
    'HTTP 429' => [fn () => Http::response([], 429), StudioDiscussionGenerationError::RateLimited],
    'HTTP 504' => [fn () => Http::response([], 504), StudioDiscussionGenerationError::ProviderTimeout],
    'a timeout' => [fn () => throw new ConnectException('cURL error 28: Operation timed out', new PsrRequest('POST', 'https://api.openai.com/v1/responses')), StudioDiscussionGenerationError::ProviderTimeout],
    'a refusal' => [fn () => Http::response(openAiResponseBody('', ['output' => [['type' => 'message', 'content' => [['type' => 'refusal', 'refusal' => 'No.']]]]])), StudioDiscussionGenerationError::ProviderRefused],
    'no list of comments' => [fn () => Http::response(studioDiscussionBody(['text' => 'One'])), StudioDiscussionGenerationError::InvalidProviderResponse],
]);

it('stays configured without a most comments setting, at forty comments', function () {
    config(['content_studio.discussion_generation.max_nodes' => null]);

    expect(app(StudioThreadWriter::class)->isConfigured())->toBeTrue()
        ->and(app(StudioThreadWriter::class)->maxNodes())->toBe(40);
});

it('sends nothing while it is not configured', function () {
    configureStudioImageAnalysis(['enabled' => false]);
    Http::fake();

    expect(threadWriterFailure(fn () => app(StudioThreadWriter::class)->write(threadBrief()))->error)->toBe(StudioDiscussionGenerationError::NotConfigured);
    Http::assertNothingSent();
});
