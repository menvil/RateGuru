<?php

use App\Enums\StudioSampleImportError;
use App\Enums\StudioSampleKind;
use App\Support\StudioAi\OpenAiStudioSampleReader;
use App\Support\StudioAi\StudioSampleAnswer;
use App\Support\StudioAi\StudioSampleLabels;
use App\Support\StudioAi\StudioSamplePiece;
use App\Support\StudioAi\StudioSampleReader;
use App\Support\StudioAi\StudioSampleReadFailedException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;

/**
 * The sample library's reader against OpenAI's Responses API, with every
 * request faked: what is sent — the instructions with the label lists, the
 * piece as text or a screenshot as a data URL, no provider-side storage, a
 * strict schema, the shared key and model with the library's own settings —
 * and how every answer is read: the samples, checked, or a fixed reason with
 * the call's safe metadata.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    configureStudioImageAnalysis();
});

function textSamplePiece(string $content = '[{"body":"nice smile"}]', int $index = 0, int $total = 1): StudioSamplePiece
{
    return new StudioSamplePiece('comments.json', 'application/json', $index, $total, $content);
}

/** Runs the reader on a piece and returns the failure it reports. */
function studioSampleReadFailure(?StudioSamplePiece $piece = null): StudioSampleReadFailedException
{
    try {
        app(StudioSampleReader::class)->read($piece ?? textSamplePiece());
    } catch (StudioSampleReadFailedException $exception) {
        return $exception;
    }

    throw new RuntimeException('Reading did not fail.');
}

it('is the reader the application uses', function () {
    expect(app(StudioSampleReader::class))->toBeInstanceOf(OpenAiStudioSampleReader::class);
});

it('sends one stateless Responses request with the piece, the instructions and a strict schema', function () {
    configureStudioImageAnalysis(['model' => 'gpt-4.1-mini', 'base_url' => 'https://api.openai.com/v1/']);
    config(['content_studio.sample_library.max_output_tokens' => 16000]);
    Http::fake(['api.openai.com/*' => Http::response(studioSamplesBody([answeredSample('nice smile')]))]);

    app(StudioSampleReader::class)->read(textSamplePiece('[{"body":"nice smile"}]', 1, 3));

    Http::assertSentCount(1);
    Http::assertSent(function (HttpClientRequest $request): bool {
        $body = $request->data();
        $content = $body['input'][0]['content'];

        expect($request->url())->toBe('https://api.openai.com/v1/responses')
            ->and($request->header('Authorization'))->toBe(['Bearer '.STUDIO_ANALYSIS_TEST_API_KEY])
            ->and(array_keys($body))->toBe(['model', 'store', 'instructions', 'max_output_tokens', 'input', 'text'])
            ->and($body['model'])->toBe('gpt-4.1-mini')
            ->and($body['store'])->toBeFalse()
            ->and($body['max_output_tokens'])->toBe(16000)
            ->and(array_column($content, 'type'))->toBe(['input_text', 'input_text'])
            ->and($content[0]['text'])->toBe('Extract the writing samples from this file (application/json, part 2 of 3), named "comments.json". Its content follows.')
            ->and($content[1]['text'])->toBe('[{"body":"nice smile"}]')
            ->and($body['text']['format'])->toBe([
                'type' => 'json_schema',
                'name' => 'studio_samples',
                'strict' => true,
                'schema' => StudioSampleAnswer::schema(),
            ]);

        foreach (['tools', 'previous_response_id', 'conversation', 'background', 'include'] as $key) {
            expect($body)->not->toHaveKey($key);
        }

        return true;
    });
});

it('says when it sends a section of a piece', function (int $total, string $about) {
    Http::fake(['api.openai.com/*' => Http::response(studioSamplesBody([]))]);

    app(StudioSampleReader::class)->read(new StudioSamplePiece('notes.txt', 'text/plain', 1, $total, 'text', '1.0.1'));

    Http::assertSent(fn (HttpClientRequest $request): bool => $request->data()['input'][0]['content'][0]['text'] === $about);
})->with([
    'of several pieces' => [3, 'Extract the writing samples from this file (text/plain, a section of part 2 of 3), named "notes.txt". Its content follows.'],
    'of the only one' => [1, 'Extract the writing samples from this file (text/plain, a section of it), named "notes.txt". Its content follows.'],
]);

it('takes NUL out of a sample’s text, keeping none that is only NUL', function () {
    Http::fake(['api.openai.com/*' => Http::response(studioSamplesBody([answeredSample("nice\u{0000} one"), answeredSample("\u{0000}")]))]);

    $result = app(StudioSampleReader::class)->read(textSamplePiece());

    expect(array_map(fn ($sample): string => $sample->text, $result->samples))->toBe(['nice one']);
});

it('sends a screenshot inline as a data URL, never a link', function () {
    Http::fake(['api.openai.com/*' => Http::response(studioSamplesBody([]))]);
    $bytes = jpegMarkerBytes(20, 10);

    app(StudioSampleReader::class)->read(new StudioSamplePiece('thread.jpg', 'image/jpeg', 0, 1, $bytes));

    Http::assertSent(function (HttpClientRequest $request) use ($bytes): bool {
        $content = $request->data()['input'][0]['content'];

        expect(array_column($content, 'type'))->toBe(['input_text', 'input_image'])
            ->and($content[0]['text'])->toBe('Extract the writing samples from this screenshot (image/jpeg), named "thread.jpg".')
            ->and($content[1]['image_url'])->toBe('data:image/jpeg;base64,'.base64_encode($bytes));

        return true;
    });
});

it('gives the model the instructions as written, with every label list filled in', function () {
    Http::fake(['api.openai.com/*' => Http::response(studioSamplesBody([]))]);

    app(StudioSampleReader::class)->read(textSamplePiece());

    Http::assertSent(function (HttpClientRequest $request): bool {
        $instructions = $request->data()['instructions'];

        expect($instructions)
            ->toStartWith('You extract writing samples from a file a site administrator uploaded.')
            ->toContain('no usernames, links, metadata, navigation, ads, or bot and moderator notices, and no deleted or removed placeholders.')
            ->toContain('- text: exactly as written, with emoji, casing and typos kept.')
            ->toContain('- reply_to: for a reply, the index (0-based, in your list) of the sample it answers when it is in your list; otherwise -1.')
            ->toContain('  intent: '.implode(', ', StudioSampleLabels::INTENTS))
            ->toContain('  about: '.implode(', ', StudioSampleLabels::ABOUTS))
            ->toContain('  form: '.implode(', ', StudioSampleLabels::FORMS))
            ->toContain('  tone: '.implode(', ', StudioSampleLabels::TONES))
            ->not->toContain('{intents}');

        return true;
    });
});

it('asks for every field of a sample, strictly, its kinds and labels as enums', function () {
    $schema = StudioSampleAnswer::schema();
    $item = $schema['properties']['samples']['items'];

    expect($schema['required'])->toBe(['samples'])
        ->and($schema['additionalProperties'])->toBeFalse()
        ->and($item['required'])->toBe(['kind', 'text', 'reply_to', 'language', 'intent', 'about', 'form', 'tone'])
        ->and(array_keys($item['properties']))->toBe($item['required'])
        ->and($item['additionalProperties'])->toBeFalse()
        ->and($item['properties']['kind']['enum'])->toBe(['title', 'description', 'comment', 'reply'])
        ->and($item['properties']['reply_to'])->toBe(['type' => 'integer'])
        ->and($item['properties']['intent'])->toBe(['type' => 'array', 'items' => ['type' => 'string', 'enum' => StudioSampleLabels::INTENTS]])
        ->and($item['properties']['tone']['items']['enum'])->toBe(StudioSampleLabels::TONES);
});

it('keeps the label lists the generation reads too', function () {
    expect(StudioSampleLabels::INTENTS)->toBe(['compliment', 'horny', 'rating', 'question', 'joke', 'observation', 'disagreement', 'sound', 'emoji_only', 'to_poster', 'confession', 'proposal', 'exaggeration', 'comparison', 'self_irony', 'title_riff', 'reply_to_other'])
        ->and(StudioSampleLabels::ABOUTS)->toBe(['face', 'eyes', 'lips', 'smile', 'hair', 'breasts', 'butt', 'legs', 'figure', 'skin_tan', 'tattoo_piercing', 'clothing_lingerie', 'pose', 'gaze', 'setting', 'title', 'other_commenter', 'nothing_specific'])
        ->and(StudioSampleLabels::FORMS)->toBe(['one_word', 'exclamation', 'fragment', 'sentence', 'question', 'two_sentences', 'sound', 'emoji'])
        ->and(StudioSampleLabels::TONES)->toBe(['tender', 'enthusiastic', 'crude', 'playful', 'dry', 'sarcastic', 'funny', 'naive']);
});

it('returns the samples, checked, with the model, request id, tokens and latency of the call', function () {
    Http::fake(['api.openai.com/*' => Http::response(studioSamplesBody([
        answeredSample('Best smile on the sub 😍', 'comment', ['intent' => ['compliment', 'made_up'], 'language' => 'EN']),
        answeredSample('  agreed, totally  ', 'reply', ['reply_to' => 0, 'tone' => ['dry', 'dry']]),
        answeredSample('', 'comment'),
        answeredSample('answers nobody', 'reply', ['reply_to' => 2]),
        answeredSample('A title', 'title', ['reply_to' => 0, 'language' => 'not a language']),
    ], ['usage' => ['input_tokens' => 30000, 'output_tokens' => 1200, 'total_tokens' => 31200]]))]);

    $result = app(StudioSampleReader::class)->read(textSamplePiece());

    expect($result->samples)->toHaveCount(4)
        ->and($result->samples[0]->kind)->toBe(StudioSampleKind::Comment)
        ->and($result->samples[0]->text)->toBe('Best smile on the sub 😍')
        ->and($result->samples[0]->intents)->toBe(['compliment'])
        ->and($result->samples[0]->language)->toBe('en')
        ->and($result->samples[1]->text)->toBe('agreed, totally')
        ->and($result->samples[1]->replyTo)->toBe(0)
        ->and($result->samples[1]->tones)->toBe(['dry'])
        // An empty entry is dropped, and a reply to it answers nothing.
        ->and($result->samples[2]->index)->toBe(3)
        ->and($result->samples[2]->replyTo)->toBeNull()
        // Only a reply answers anything.
        ->and($result->samples[3]->replyTo)->toBeNull()
        ->and($result->samples[3]->language)->toBe('und')
        ->and($result->call->model)->toBe('gpt-4.1-mini-2025-04-14')
        ->and($result->call->requestId)->toBe('resp_studio_samples_test')
        ->and($result->call->inputTokens)->toBe(30000)
        ->and($result->call->totalTokens)->toBe(31200)
        ->and($result->call->latencyMs)->toBeGreaterThanOrEqual(0);
});

it('maps each failure to its reason and keeps the call’s metadata, nothing the provider said', function (int $status, StudioSampleImportError $error) {
    Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'secret detail']], $status, ['x-request-id' => 'req_header'])]);

    $failure = studioSampleReadFailure();

    expect($failure->error)->toBe($error)
        ->and($failure->call?->requestId)->toBe('req_header')
        ->and($failure->call?->httpStatus)->toBe($status)
        ->and($failure->getMessage())->not->toContain('secret detail');
})->with([
    'unauthorised' => [401, StudioSampleImportError::AuthenticationFailed],
    'forbidden' => [403, StudioSampleImportError::AuthenticationFailed],
    'rate limited' => [429, StudioSampleImportError::RateLimited],
    'gateway timeout' => [504, StudioSampleImportError::ProviderTimeout],
    'bad request' => [400, StudioSampleImportError::ProviderRejected],
    'server error' => [500, StudioSampleImportError::ProviderUnavailable],
]);

it('refuses an answer that is not a completed list of samples, keeping the tokens it spent', function (array $body, StudioSampleImportError $error) {
    Http::fake(['api.openai.com/*' => Http::response($body)]);

    $failure = studioSampleReadFailure();

    expect($failure->error)->toBe($error)
        ->and($failure->call?->totalTokens)->toBe(150);
})->with([
    'cut short' => [fn (): array => studioSamplesBody([], ['status' => 'incomplete']), StudioSampleImportError::ProviderIncomplete],
    'failed' => [fn (): array => studioSamplesBody([], ['status' => 'failed']), StudioSampleImportError::InvalidProviderResponse],
    'not JSON' => [fn (): array => openAiResponseBody('Here you go: samples'), StudioSampleImportError::InvalidProviderResponse],
    'no list' => [fn (): array => openAiResponseBody('{"samples": "none"}'), StudioSampleImportError::InvalidProviderResponse],
    'refused' => [fn (): array => array_replace(studioSamplesBody([]), ['output' => [['type' => 'message', 'content' => [['type' => 'refusal', 'refusal' => 'No.']]]]]), StudioSampleImportError::ProviderRefused],
]);

it('says a timeout or an unreachable provider apart, with no request id', function (string $message, StudioSampleImportError $error) {
    Http::fake(fn () => throw new ConnectException($message, new PsrRequest('POST', 'https://api.openai.com/v1/responses')));

    $failure = studioSampleReadFailure();

    expect($failure->error)->toBe($error)
        ->and($failure->call?->requestId)->toBeNull();
})->with([
    'timeout' => ['cURL error 28: Operation timed out', StudioSampleImportError::ProviderTimeout],
    'unreachable' => ['cURL error 6: Could not resolve host', StudioSampleImportError::ProviderUnavailable],
]);

it('sends nothing while it is switched off or lacks a setting', function (Closure $unset) {
    $unset();
    Http::fake();

    expect(app(StudioSampleReader::class)->isConfigured())->toBeFalse()
        ->and(studioSampleReadFailure()->error)->toBe(StudioSampleImportError::NotConfigured);

    Http::assertNothingSent();
})->with([
    'switched off' => [fn () => configureStudioImageAnalysis(['enabled' => false])],
    'no key' => [fn () => configureStudioImageAnalysis(['api_key' => null])],
    'no timeout' => [fn () => config(['content_studio.sample_library.timeout' => null])],
    'no token ceiling' => [fn () => config(['content_studio.sample_library.max_output_tokens' => 0])],
    'a base URL that would leak the key' => [fn () => configureStudioImageAnalysis(['base_url' => 'http://api.openai.com/v1'])],
]);
