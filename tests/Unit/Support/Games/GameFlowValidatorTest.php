<?php

use App\Enums\GameAudience;
use App\Enums\GameFlowGoal;
use App\Enums\GameFlowStepType;
use App\Enums\GameSignupMode;
use App\Enums\GameStepAudience;
use App\Rules\UniqueEffectiveTagSlug;
use App\Support\Games\Flow\FlowFacts;
use App\Support\Games\Flow\FlowIssue;
use App\Support\Games\Flow\FlowStepDraft;
use App\Support\Games\Flow\FlowVisitor;
use App\Support\Games\Flow\GameFlowRunner;
use App\Support\Games\Flow\GameFlowStepSettings;
use App\Support\Games\Flow\GameFlowValidator;

/** @param  list<FlowIssue>  $issues */
function flowMessages(array $issues): array
{
    return array_map(fn (FlowIssue $issue): string => ($issue->index >= 0 ? ($issue->index + 1).': ' : '').$issue->message, $issues);
}

it('accepts the three starting flows', function (array $types, array $settings) {
    expect(GameFlowValidator::issues(flowOf($types, $settings)))->toBe([]);
})->with([
    'result first' => [[GameFlowStepType::Landing, GameFlowStepType::Game, GameFlowStepType::FullResult], []],
    'email before result' => [[
        GameFlowStepType::Landing, GameFlowStepType::Game, GameFlowStepType::ResultPreview,
        GameFlowStepType::EmailCapture, GameFlowStepType::FullResult, GameFlowStepType::Registration,
    ], ['full_result' => ['signup' => GameSignupMode::Step->value]]],
    'direct play' => [[GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::Share, GameFlowStepType::Feed], []],
]);

it('needs the game exactly once and a result after it', function () {
    expect(flowMessages(GameFlowValidator::issues(flowOf([GameFlowStepType::Landing]))))->toBe([
        'Missing Game step. Every flow plays the game exactly once.',
        'Missing Full Result. Players never see their result; add a Full Result after the game.',
    ]);

    expect(flowMessages(GameFlowValidator::issues(flowOf([GameFlowStepType::Game, GameFlowStepType::Game, GameFlowStepType::FullResult]))))
        ->toBe(['2: Second Game step. A flow plays the game once; remove this one.']);
});

it('keeps every step in its place around the game', function () {
    $issues = flowMessages(GameFlowValidator::issues(flowOf([
        GameFlowStepType::FullResult, GameFlowStepType::Game, GameFlowStepType::Intro, GameFlowStepType::Feed, GameFlowStepType::Share,
    ])));

    expect($issues)->toBe([
        '1: Full Result comes before the Game step. Results can only follow gameplay.',
        '3: Intro comes after the Game step. Move it before the game.',
        '4: Go to Feed ends the flow, so it must be the last step.',
    ]);
});

it('orders the result steps', function () {
    $issues = flowMessages(GameFlowValidator::issues(flowOf([
        GameFlowStepType::Game, GameFlowStepType::Share, GameFlowStepType::FullResult, GameFlowStepType::ResultPreview,
    ])));

    expect($issues)->toBe([
        '2: Share comes before the result. Players can only share a result they have seen.',
        '4: Result Preview comes after the Full Result. A preview has to come first.',
    ]);
});

it('allows one exit and no step twice', function () {
    $issues = flowMessages(GameFlowValidator::issues(flowOf([
        GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::Share, GameFlowStepType::Share, GameFlowStepType::NextGame, GameFlowStepType::Feed,
    ], ['next_game' => ['next_game_id' => 9]])));

    expect($issues)->toBe([
        '4: Duplicate Share step. Step 3 already does this.',
        '5: Next Game ends the flow, so it must be the last step.',
        '6: Use one exit step: Next Game, Go to Feed, Go to Post or Go to Page.',
    ]);
});

it('ties the registration step to how the result invites sign-up', function () {
    $stepWithout = GameFlowValidator::issues(flowOf([GameFlowStepType::Game, GameFlowStepType::FullResult], ['full_result' => ['signup' => 'step']]));
    $inlineWith = GameFlowValidator::issues(flowOf([GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::Registration]));

    expect(flowMessages($stepWithout))->toBe(['2: Full Result sends sign-up to a Registration step, but the flow has none. Add Registration or show sign-up on the result.'])
        ->and(flowMessages($inlineWith))->toBe(['3: Sign-up is already on Full Result. Remove this step, or set Full Result to a separate Registration step.']);
});

it('asks for the texts each step needs, as it is set', function () {
    $steps = flowOf([GameFlowStepType::Game, GameFlowStepType::EmailCapture, GameFlowStepType::FullResult]);
    $email = $steps[1];
    $steps[1] = new FlowStepDraft($email->key, $email->type, $email->audience, $email->settings, ['title' => '', 'secondary_label' => '', 'consent_label' => '']);

    expect(flowMessages(GameFlowValidator::issues($steps)))
        ->toBe(['2: Missing settings: Title, Email field label, Submit button, Skip link label, Privacy notice, Consent label.']);
});

it('asks for the teaser only while it stands in for the player\'s numbers', function () {
    $teaserless = function (bool $partial): FlowStepDraft {
        $preview = GameFlowValidator::fresh(GameFlowStepType::ResultPreview, 'p');

        return new FlowStepDraft($preview->key, $preview->type, $preview->audience, ['show_partial' => $partial], [...$preview->texts, 'body' => '']);
    };

    expect($teaserless(true)->missingTexts())->toBe([])
        ->and($teaserless(false)->requiredTexts())->toBe(['title', 'body', 'button_label'])
        ->and($teaserless(false)->missingTexts())->toBe(['Teaser message']);
});

it('keeps every offer of a hidden result in the order, each once, those left out after in their own order', function (mixed $order, string $kept) {
    expect(GameFlowStepSettings::normalize(GameFlowStepType::FullResult, ['offer_order' => $order])['offer_order'])->toBe($kept)
        ->and(GameFlowStepSettings::normalize(GameFlowStepType::FullResult, ['guest_result' => 'sideways'])['guest_result'])->toBe('shown');
})->with([
    'as written' => ['feed,replay,duel,post', 'feed,replay,duel,post'],
    'some, others after' => ['post', 'post,duel,feed,replay'],
    'repeats and strangers dropped' => ['feed, feed,nonsense,duel', 'feed,duel,post,replay'],
    'nothing' => [null, 'duel,post,feed,replay'],
]);

it('offers a guest what a hidden result has switched on, in its order, and the result only while Not now is on', function () {
    [$result] = flowOf([GameFlowStepType::FullResult], ['full_result' => [
        'guest_result' => 'hidden', 'offer_order' => 'replay,feed,post,duel',
        'offer_duel' => true, 'offer_post' => false, 'offer_feed' => true, 'offer_replay' => true, 'offer_result' => false,
    ]]);
    [$shown] = flowOf([GameFlowStepType::FullResult], ['full_result' => ['offer_feed' => true]]);

    expect($result->hidesResult())->toBeTrue()
        ->and(array_map(fn ($offer) => $offer->value, $result->offers()))->toBe(['replay', 'feed', 'duel'])
        ->and($result->offersResult())->toBeFalse()
        // Hidden, it asks for an account whatever way on it sends people by.
        ->and($result->asksForAccount())->toBeTrue()
        ->and($shown->hidesResult())->toBeFalse()
        ->and($shown->offers())->toBe([]);
});

it('asks for the Continue button only while no sign-up stands in its place', function () {
    $buttonless = function (bool $asks): FlowStepDraft {
        $preview = GameFlowValidator::fresh(GameFlowStepType::ResultPreview, 'p');

        return new FlowStepDraft($preview->key, $preview->type, $preview->audience, [...$preview->settings, 'ask_signup' => $asks], [...$preview->texts, 'button_label' => '']);
    };

    expect($buttonless(false)->missingTexts())->toBe(['Continue button'])
        // The prompt and Not now have the site's own words when left empty.
        ->and($buttonless(true)->requiredTexts())->toBe(['title'])
        ->and($buttonless(true)->missingTexts())->toBe([]);
});

it('never shows an email or sign-up step to signed-in players', function () {
    $steps = flowOf([GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::Registration], ['full_result' => ['signup' => 'step']]);
    $registration = $steps[2];
    $steps[2] = new FlowStepDraft($registration->key, $registration->type, GameStepAudience::All, $registration->settings, $registration->texts);

    expect(flowMessages(GameFlowValidator::issues($steps)))
        ->toBe(['3: Registration CTA is shown to anonymous visitors only. A signed-in player already has an account and an email.']);
});

it('offers only the steps that fit where an editor adds one', function () {
    $steps = flowOf([GameFlowStepType::Landing, GameFlowStepType::Game, GameFlowStepType::FullResult]);

    expect(GameFlowValidator::insertableAt($steps, 0))->toContain(GameFlowStepType::Intro)
        ->not->toContain(GameFlowStepType::Share)
        ->and(GameFlowValidator::insertableAt($steps, 3))->toContain(GameFlowStepType::Share, GameFlowStepType::Feed)
        ->not->toContain(GameFlowStepType::Intro)
        // Full Result invites sign-up on itself, so a Registration step would be a second invitation.
        ->not->toContain(GameFlowStepType::Registration)
        ->and(GameFlowValidator::defaultPosition($steps, GameFlowStepType::ResultPreview))->toBe(2);
});

it('never offers a step that settles one problem by causing another', function () {
    $gameless = flowOf([GameFlowStepType::Landing, GameFlowStepType::FullResult]);
    $resultless = flowOf([GameFlowStepType::Landing, GameFlowStepType::Game, GameFlowStepType::Share]);

    expect(GameFlowValidator::insertableAt($gameless, 2))->not->toContain(GameFlowStepType::Game)
        ->and(GameFlowValidator::defaultPosition($gameless, GameFlowStepType::Game))->toBe(1)
        ->and(GameFlowValidator::insertableAt($resultless, 3))->not->toContain(GameFlowStepType::FullResult)
        ->and(GameFlowValidator::defaultPosition($resultless, GameFlowStepType::FullResult))->toBe(2);
});

it('offers a Full Result back to a flow with a Registration step, sending sign-up to that step', function () {
    $resultless = flowOf([
        GameFlowStepType::Landing, GameFlowStepType::Game, GameFlowStepType::ResultPreview,
        GameFlowStepType::EmailCapture, GameFlowStepType::Registration,
    ]);
    $added = $resultless;
    array_splice($added, 4, 0, [GameFlowValidator::fresh(GameFlowStepType::FullResult, 'r', $resultless)]);

    expect(GameFlowValidator::insertableAt($resultless, 4))->toContain(GameFlowStepType::FullResult)
        ->and(GameFlowValidator::defaultPosition($resultless, GameFlowStepType::FullResult))->toBe(4)
        ->and($added[4]->signup())->toBe(GameSignupMode::Step)
        ->and(GameFlowValidator::issues($added))->toBe([])
        // Without a Registration step, a new Full Result invites sign-up on itself.
        ->and(GameFlowValidator::fresh(GameFlowStepType::FullResult)->signup())->toBe(GameSignupMode::Inline);
});

it('still offers a step before a duplicate, whose step number it only moves', function () {
    $steps = flowOf([GameFlowStepType::Landing, GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::Share, GameFlowStepType::Share]);

    expect(GameFlowValidator::insertableAt($steps, 0))->toContain(GameFlowStepType::Intro);
});

it('keeps only the settings a type takes, within their bounds', function () {
    expect(GameFlowStepSettings::normalize(GameFlowStepType::Game, ['advance' => 'later', 'advance_seconds' => 30, 'evil' => 1]))
        ->toBe(['advance' => 'auto', 'advance_seconds' => 8.0])
        ->and(GameFlowStepSettings::normalize(GameFlowStepType::Game, ['advance' => 'auto', 'advance_seconds' => 0]))
        ->toBe(['advance' => 'auto', 'advance_seconds' => 1.5])
        // Rounded to the half second first, to 1.0, then held at the lower bound.
        ->and(GameFlowStepSettings::normalize(GameFlowStepType::Game, ['advance' => 'auto', 'advance_seconds' => '1.2']))
        ->toBe(['advance' => 'auto', 'advance_seconds' => 1.5])
        ->and(GameFlowStepSettings::normalize(GameFlowStepType::Game, ['advance' => 'button', 'advance_seconds' => '2.3']))
        ->toBe(['advance' => 'button', 'advance_seconds' => 2.5])
        ->and(GameFlowStepSettings::normalize(GameFlowStepType::EmailCapture, ['required' => '1']))
        ->toBe(['required' => true, 'skip_known' => true, 'consent_enabled' => true]);
});

it('keeps a category or tag slug as long as its own editor allows, and drops a longer one', function (string $destination) {
    $slug = fn (int $length): string => GameFlowStepSettings::normalize(GameFlowStepType::GoToPage, ['destination' => $destination, $destination => str_repeat('a', $length)])[$destination];

    expect(UniqueEffectiveTagSlug::MOST_CHARACTERS)->toBe(100)
        ->and($slug(100))->toBe(str_repeat('a', 100))
        ->and($slug(101))->toBe('');
})->with(['category', 'tag']);

it('skips the steps a visitor should not see', function () {
    $steps = flowOf([
        GameFlowStepType::Landing, GameFlowStepType::Game, GameFlowStepType::EmailCapture,
        GameFlowStepType::FullResult, GameFlowStepType::Registration, GameFlowStepType::NextGame,
    ], ['full_result' => ['signup' => 'step'], 'next_game' => ['next_game_id' => 4]]);
    $types = fn (array $visible): array => array_map(fn (FlowStepDraft $step): string => $step->type->value, $visible);

    expect($types(GameFlowRunner::visible($steps, new FlowVisitor(GameAudience::Anonymous))))
        ->toBe(['landing', 'game', 'email_capture', 'full_result', 'registration', 'next_game'])
        ->and($types(GameFlowRunner::visible($steps, new FlowVisitor(GameAudience::Anonymous, emailKnown: true, nextGameAvailable: false))))
        ->toBe(['landing', 'game', 'full_result', 'registration'])
        ->and($types(GameFlowRunner::visible($steps, new FlowVisitor(GameAudience::Authenticated, emailKnown: true))))
        ->toBe(['landing', 'game', 'full_result', 'next_game']);
});

it('passes a signed-in player by a Result Preview that asks for an account, and only that one', function (bool $asks, array $authenticated) {
    $steps = flowOf([GameFlowStepType::Game, GameFlowStepType::ResultPreview, GameFlowStepType::FullResult], ['result_preview' => ['ask_signup' => $asks, 'not_now' => false]]);
    $types = fn (array $visible): array => array_map(fn (FlowStepDraft $step): string => $step->type->value, $visible);

    expect($types(GameFlowRunner::visible($steps, new FlowVisitor(GameAudience::Anonymous))))->toBe(['game', 'result_preview', 'full_result'])
        ->and($types(GameFlowRunner::visible($steps, new FlowVisitor(GameAudience::Authenticated))))->toBe($authenticated)
        // A guest who signed up on it goes on to the result.
        ->and(GameFlowRunner::after($steps, new FlowVisitor(GameAudience::Authenticated), 's1')?->type)->toBe(GameFlowStepType::FullResult);
})->with([
    'asking' => [true, ['game', 'full_result']],
    'not asking' => [false, ['game', 'result_preview', 'full_result']],
]);

it('moves on from a step that has just become invisible', function () {
    $steps = flowOf([GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::Registration, GameFlowStepType::Feed], ['full_result' => ['signup' => 'step']]);

    // A guest registered on step s2 and is now signed in.
    expect(GameFlowRunner::after($steps, new FlowVisitor(GameAudience::Authenticated), 's2')?->type)->toBe(GameFlowStepType::Feed)
        ->and(GameFlowRunner::after($steps, new FlowVisitor(GameAudience::Authenticated), 's3'))->toBeNull();
});

it('names the four exit steps when a flow has two', function () {
    expect(flowMessages(GameFlowValidator::issues(flowOf([GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::GoToPost, GameFlowStepType::Feed]))))
        ->toContain('4: Use one exit step: Next Game, Go to Feed, Go to Post or Go to Page.');
});

it('refuses a goal the flow cannot reach', function () {
    expect(flowMessages(GameFlowValidator::issues(flowOf([GameFlowStepType::Game, GameFlowStepType::FullResult]), GameFlowGoal::Email)))
        ->toBe(['The goal “'.GameFlowGoal::Email->label().'” needs an Email Capture step. Add it, or choose another goal.']);
});

it('marks the steps after a Full Result that sends visitors on as never shown', function () {
    $issues = GameFlowValidator::issues(flowOf([GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::Share], ['full_result' => ['onward' => 'feed']]));

    expect(flowMessages($issues))->toBe(['3: Full Result already sends visitors on to the feed, so this step is never shown. Remove it, or set Full Result to go on to the next step.']);
});

it('asks for the settings a way into the site needs', function () {
    $issues = flowMessages(GameFlowValidator::issues(flowOf([GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::GoToPage])));

    expect(implode("\n", $issues))->toContain('Missing settings:')->toContain('Category');
});

it('checks the linked post, the groups asked, the category, the tag and the page against the site', function () {
    $facts = new FlowFacts(
        posts: [7 => ['title' => 'Hidden one', 'published' => false]],
        ratingGroups: ['cuteness'],
        categories: ['cats'],
        tags: ['kittens'],
        paths: ['/nowhere' => false],
    );
    $post = flowOf([GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::GoToPost], ['go_to_post' => ['post_target' => 'chosen', 'post_id' => 7, 'ask_groups' => 'cuteness,gone']]);
    $missing = flowOf([GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::GoToPost], ['go_to_post' => ['post_target' => 'chosen', 'post_id' => 8]]);
    $page = fn (array $settings): array => flowMessages(GameFlowValidator::issues(flowOf([GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::GoToPage], ['go_to_page' => $settings]), null, $facts));

    expect(flowMessages(GameFlowValidator::issues($post, null, $facts)))->toBe([
        '3: The linked post “Hidden one” is hidden, so visitors can’t open it. Link another post, or publish it again.',
        '3: The post asks for the rating group “gone”, which is no longer active. Untick it.',
    ])
        ->and(flowMessages(GameFlowValidator::issues($missing, null, $facts)))->toBe(['3: The linked post no longer exists. Link another post.'])
        ->and($page(['destination' => 'category', 'category' => 'dogs']))->toBe(['3: The category “dogs” isn’t active on the site. Choose another category.'])
        ->and($page(['destination' => 'tag', 'tag' => 'puppies']))->toBe(['3: There is no tag “puppies” on the site. Choose another tag.'])
        ->and($page(['destination' => 'page', 'path' => '/nowhere']))->toBe(['3: “/nowhere” isn’t a page of this site. Use the address of the feed, a post, a profile, a game or a static page.'])
        ->and($page(['destination' => 'category', 'category' => 'cats']))->toBe([]);
});

it('puts a Duel right after the Full Result, and asks for its ladder', function () {
    $ladder = ['duel' => ['rungs' => '1:10,2:11']];

    expect(GameFlowValidator::issues(flowOf([GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::Duel], $ladder)))->toBe([])
        ->and(flowMessages(GameFlowValidator::issues(flowOf([GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::Share, GameFlowStepType::Duel], $ladder))))
        ->toBe(['4: Duel comes right after the Full Result: its challenge shows on the result.'])
        ->and(flowMessages(GameFlowValidator::issues(flowOf([GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::Duel]))))
        ->toBe(['3: Missing settings: Ladder.']);
});

it('offers a Duel only right after the Full Result, and only while the result goes on to the next step', function () {
    $steps = flowOf([GameFlowStepType::Landing, GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::Share]);
    $sentOn = flowOf([GameFlowStepType::Game, GameFlowStepType::FullResult], ['full_result' => ['onward' => 'feed']]);

    expect(GameFlowValidator::insertableAt($steps, 3))->toContain(GameFlowStepType::Duel)
        ->and(GameFlowValidator::insertableAt($steps, 4))->not->toContain(GameFlowStepType::Duel)
        ->and(GameFlowValidator::defaultPosition($steps, GameFlowStepType::Duel))->toBe(3)
        ->and(GameFlowValidator::defaultPosition($sentOn, GameFlowStepType::Duel))->toBeNull();
});

it('gives each rival a Persona and a set of its own, and plays rematches on other sets', function () {
    $steps = flowOf([GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::Duel], ['duel' => ['rungs' => '1:10,1:10', 'rematch_sets' => '10']]);

    expect(flowMessages(GameFlowValidator::issues($steps)))->toBe([
        '3: Two rivals play the same content set. Each rival needs a set of its own, so a player never meets the same pairs twice.',
        '3: The same Persona stands twice on the ladder. Choose another rival for one of them.',
        '3: A rematch set is also a rival’s set. A rematch is played on pairs the ladder doesn’t use.',
    ]);
});

it('checks the ladder against the game: Personas still Personas, sets there and answered whole', function () {
    $steps = flowOf([GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::Duel], ['duel' => ['rungs' => '1:10,2:11,3:12,4:13,5:16', 'rematch_sets' => '14,15']]);
    $facts = new FlowFacts(
        sets: [
            10 => ['name' => 'Duel A', 'archived' => false, 'rounds' => 5, 'scored' => 5, 'answered' => [1]],
            11 => ['name' => 'Duel B', 'archived' => true, 'rounds' => 5, 'scored' => 5, 'answered' => [2]],
            12 => ['name' => 'Duel C', 'archived' => false, 'rounds' => 5, 'scored' => 5, 'answered' => []],
            13 => ['name' => 'Duel D', 'archived' => false, 'rounds' => 0, 'scored' => 0, 'answered' => []],
            15 => ['name' => 'Duel F', 'archived' => true, 'rounds' => 5, 'scored' => 5, 'answered' => [1]],
            16 => ['name' => 'Duel G', 'archived' => false, 'rounds' => 3, 'scored' => 0, 'answered' => [5]],
        ],
        personas: [
            1 => ['name' => '@alex', 'persona' => true],
            2 => ['name' => '@mike', 'persona' => false],
            3 => ['name' => '@jessica', 'persona' => true],
            4 => ['name' => '@nora', 'persona' => true],
            5 => ['name' => '@tom', 'persona' => true],
        ],
    );

    expect(flowMessages(GameFlowValidator::issues($steps, facts: $facts)))->toBe([
        '3: Rival 2 is no longer a Persona. Choose another rival.',
        '3: Rival 2 plays “Duel B”, which is archived. Restore it, or choose another set.',
        '3: @jessica hasn’t chosen in every round of “Duel C”. Choose in Content → Personas.',
        '3: Rival 4 plays “Duel D”, which has no rounds yet.',
        '3: Rival 5 plays “Duel G”, none of whose rounds scores: a player could never lose to them.',
        '3: A rematch set is no longer one of this game’s. Untick it.',
        '3: The rematch set “Duel F” is archived. Restore it, or untick it.',
    ]);
});
