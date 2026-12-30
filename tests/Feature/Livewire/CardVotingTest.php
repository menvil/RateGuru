<?php

use App\Enums\PostStatus;
use App\Enums\VoteType;
use App\Livewire\Posts\PostVoting;
use App\Livewire\Votes\WaitingVotesBar;
use App\Livewire\Voting\CardVoting;
use App\Livewire\Voting\RatingVoting;
use App\Models\Post;
use App\Models\PostSave;
use App\Models\PostVote;
use App\Models\ProjectSettings;
use App\Models\RatingGroup;
use App\Models\RatingVote;
use App\Models\User;
use App\Models\WaitingVote;
use Database\Seeders\DefaultRatingConfigurationSeeder;
use Livewire\Livewire;

/*
 * A list's one voting for its post cards (docs/architecture/performance.md, "One voting per list"): a card draws its
 * arrows and its questions itself and hands each vote here with its post. The votes are the ones the post's own
 * buttons cast (CastsPostVotes, AnswersRatingQuestions, tested through PostVoting and RatingVoting); what is tested
 * here is that a card's vote goes through them, and what the card is given back to draw.
 */

const CARD_VOTING_TOKEN = 'CardVotingToken0000000000000000000000001';

/** @return array{up: ?string, down: ?string, score: string, disabled: bool, unavailable: bool} a card's arrows as drawn */
function drawnCardArrows(string $html, int $postId): array
{
    $dom = livewireDom($html);
    $up = $dom->query("//*[@data-testid='post-upvote-button-{$postId}']")->item(0);
    $down = $dom->query("//*[@data-testid='post-downvote-button-{$postId}']")->item(0);

    return [
        'up' => $up?->getAttribute('aria-pressed'),
        'down' => $down?->getAttribute('aria-pressed'),
        'score' => trim((string) $dom->query("//*[@data-testid='post-upvote-count-{$postId}']")->item(0)?->textContent),
        'disabled' => $up?->hasAttribute('disabled') === true && $down?->hasAttribute('disabled') === true,
        'unavailable' => $dom->query("//*[@data-testid='post-voting-unavailable']")->length === 1,
    ];
}

beforeEach(fn () => $this->seed(DefaultRatingConfigurationSeeder::class));

it('draws no voting component on a card: a list of cards carries one voting for all of them', function (Closure $page) {
    $member = User::factory()->create(['username' => 'card_lister']);
    ProjectSettings::factory()->create(['feature_flags' => ['show_saved_posts' => true]]);
    $posts = Post::factory()->count(3)->published()->for($member)->create();
    $posts->each(fn (Post $post) => PostSave::create(['user_id' => $member->id, 'post_id' => $post->id]));
    $this->actingAs($member);

    $html = (string) $this->get($page())->assertOk()->getContent();
    preg_match_all('/wire:name="([^"]+)"/', $html, $names);
    $components = array_count_values($names[1]);

    expect($components)->not->toHaveKey('posts.post-voting')
        ->not->toHaveKey('voting.rating-voting')
        ->and($components['voting.card-voting'] ?? 0)->toBe(1);

    // Each card still draws its arrows and every question, for its own post.
    foreach ($posts as $post) {
        expect($html)->toContain('data-testid="post-upvote-button-'.$post->id.'"')
            ->toContain('data-testid="rating-voting-type-'.$post->id.'"')
            ->toContain('data-testid="rating-voting-attribute-'.$post->id.'"')
            ->toContain('rgPostCard('.$post->id.', false)');
    }

    // The card's data keeps its votes (card-voting.js), for the post it names.
    expect(file_get_contents(resource_path('js/post-card.js')))->toContain('window.rgCardVoting(postId)');
})->with([
    'the feed' => [fn () => route('feed')],
    'a profile' => [fn () => route('profile.show', 'card_lister')],
    'the saved posts' => [fn () => route('saved-posts.index')],
]);

it('casts a member\'s vote one step at a time, drawing the arrows as each vote left them', function () {
    $member = User::factory()->create();
    $post = Post::factory()->published()->create(['upvotes_count' => 0, 'downvotes_count' => 0]);
    $voting = Livewire::actingAs($member)->test(CardVoting::class);

    $voting->call('vote', $post->id, VoteType::Up->value)
        ->assertDispatched('post-voted', postId: $post->id)
        ->assertDispatched('post-voted.'.$post->id, postId: $post->id)
        ->assertReturned(fn (string $html): bool => drawnCardArrows($html, $post->id) === ['up' => 'true', 'down' => 'false', 'score' => '1', 'disabled' => false, 'unavailable' => false]);

    // Down after up takes the up back; down again is a down.
    $voting->call('vote', $post->id, VoteType::Down->value)
        ->assertReturned(fn (string $html): bool => drawnCardArrows($html, $post->id)['score'] === '0' && drawnCardArrows($html, $post->id)['down'] === 'false');

    expect(PostVote::query()->exists())->toBeFalse();

    $voting->call('vote', $post->id, VoteType::Down->value)
        ->assertReturned(fn (string $html): bool => drawnCardArrows($html, $post->id)['score'] === '-1' && drawnCardArrows($html, $post->id)['down'] === 'true');

    // The same arrow again changes nothing, and tells nobody of a vote.
    $voting->call('vote', $post->id, VoteType::Down->value)
        ->assertNotDispatched('post-voted')
        ->assertReturned(fn (string $html): bool => drawnCardArrows($html, $post->id)['score'] === '-1');

    $voting->call('vote', $post->id, 'sideways')->assertNotDispatched('post-voted');

    expect(PostVote::query()->sole()->type)->toBe(VoteType::Down)
        ->and($post->fresh()->downvotes_count)->toBe(1);
});

it('draws the card\'s arrows anew in one row, as the card shows them, when Project settings put a card\'s votes under the post', function () {
    $post = Post::factory()->published()->create(['upvotes_count' => 0, 'downvotes_count' => 0]);
    putFeedVotesUnderPost();

    Livewire::actingAs(User::factory()->create())->test(CardVoting::class)
        ->call('vote', $post->id, VoteType::Up->value)
        ->assertReturned(fn (string $html): bool => str_contains($html, 'data-card-arrows class="shrink-0"')
            && str_contains($html, 'data-testid="post-voting-pill"')
            && ! str_contains($html, 'data-testid="post-voting-rail"')
            && drawnCardArrows($html, $post->id) === ['up' => 'true', 'down' => 'false', 'score' => '1', 'disabled' => false, 'unavailable' => false]);
});

it('refuses a vote on the member\'s own post, and on a post gone, as the post\'s own arrows do', function () {
    $member = User::factory()->create();
    $own = Post::factory()->published()->for($member)->create();
    $gone = Post::factory()->published()->create();
    $gone->update(['status' => PostStatus::Hidden]);

    Livewire::actingAs($member)->test(CardVoting::class)
        ->call('vote', $own->id, VoteType::Up->value)
        ->assertNotDispatched('post-voted')
        ->assertReturned(fn (string $html): bool => drawnCardArrows($html, $own->id)['disabled'])
        ->call('vote', $gone->id, VoteType::Up->value)
        ->assertNotDispatched('post-vote-error')
        ->assertReturned(fn (string $html): bool => drawnCardArrows($html, $gone->id)['unavailable']);

    expect(PostVote::query()->exists())->toBeFalse();
});

it('asks a guest to sign in on a vote while guest votes are off, the reason for the card to show', function () {
    $post = Post::factory()->published()->create();

    Livewire::test(CardVoting::class)
        ->call('vote', $post->id, VoteType::Up->value)
        ->assertDispatched('post-vote-error', postId: $post->id, message: __('ui.voting.sign_in_to_vote'))
        ->assertDispatched('open-auth-modal', mode: 'login', trigger: 'vote')
        ->assertNotDispatched('post-voted');

    expect(PostVote::query()->exists())->toBeFalse()
        ->and(WaitingVote::query()->exists())->toBeFalse();
});

it('keeps a guest\'s vote waiting for an account, drawn as theirs in a dashed ring and never in the counts', function () {
    turnGuestVotesOn();
    asGuestBrowser(CARD_VOTING_TOKEN);
    $post = Post::factory()->published()->create(['upvotes_count' => 0]);

    Livewire::withCookie((string) config('games.visitor_cookie.name'), CARD_VOTING_TOKEN)
        ->test(CardVoting::class)
        ->call('vote', $post->id, VoteType::Up->value)
        ->assertDispatched('post-voted', postId: $post->id)
        ->assertDispatched(WaitingVotesBar::CAST)
        ->assertNotDispatched('open-auth-modal')
        ->assertReturned(fn (string $html): bool => drawnCardArrows($html, $post->id)['up'] === 'true'
            && drawnCardArrows($html, $post->id)['score'] === '0'
            && str_contains($html, 'data-testid="post-waiting-mark-'.$post->id.'"')
            && str_contains($html, 'outline-dashed'));

    expect(WaitingVote::query()->sole()->vote_type)->toBe(VoteType::Up)
        ->and($post->fresh()->upvotes_count)->toBe(0);
});

it('answers a question for a member, drawing the answers so far: two sides for two answers, bars for more', function () {
    $member = User::factory()->create();
    $post = Post::factory()->published()->create();
    $type = RatingGroup::query()->where('key', 'type')->firstOrFail()->options()->ordered()->firstOrFail();
    $attribute = RatingGroup::query()->where('key', 'attribute')->firstOrFail()->options()->ordered()->firstOrFail();
    $voting = Livewire::actingAs($member)->test(CardVoting::class);

    // Unanswered, many answers share the row closely, as the card's compact question does; two do not.
    $voting->call('question', $post->id, 'attribute')->assertReturned(fn (string $html): bool => str_contains($html, 'rg-tap-row'));
    $voting->call('question', $post->id, 'type')->assertReturned(fn (string $html): bool => ! str_contains($html, 'rg-tap-row'));

    $voting->call('answer', $post->id, 'type', $type->id)
        ->assertDispatched('rating-voted.'.$post->id.'.type', postId: $post->id, groupKey: 'type')
        ->assertReturned(fn (string $html): bool => str_contains($html, 'data-testid="rating-option-'.$post->id.'-results"') && str_contains($html, '100% (1)'));

    $voting->call('answer', $post->id, 'attribute', $attribute->id)
        ->assertDispatched('rating-voted.'.$post->id.'.attribute', postId: $post->id, groupKey: 'attribute')
        ->assertReturned(fn (string $html): bool => ! str_contains($html, '-results"')
            && livewireDom($html)->query("//*[@data-testid='rating-option-{$post->id}-{$attribute->id}']//*[@aria-current='true']")->length === 1
            && ! str_contains($html, 'answerQuestion('));

    expect(RatingVote::query()->where('user_id', $member->id)->count())->toBe(2);
});

it('refuses an answer on a post no longer published, drawing its question bare under the message', function (PostStatus $status) {
    $member = User::factory()->create();
    $post = Post::factory()->published()->create();
    $type = RatingGroup::query()->where('key', 'type')->firstOrFail();
    [$first, $second] = $type->options()->ordered()->get()->all();
    // An answer of theirs from while it was published: not shown, nor any other.
    RatingVote::factory()->for($post)->for($type, 'group')->for($first, 'option')->create(['user_id' => $member->id]);
    $post->update(['status' => $status]);

    Livewire::actingAs($member)->test(CardVoting::class)
        ->call('answer', $post->id, 'type', $second->id)
        ->assertNotDispatched('rating-voted.'.$post->id.'.type')
        ->assertReturned(fn (string $html): bool => str_contains($html, 'data-testid="rating-voting-type-'.$post->id.'"')
            && str_contains($html, e(__('ui.post.unavailable')))
            && ! str_contains($html, '-results"')
            && ! str_contains($html, 'answerQuestion(')
            && livewireDom($html)->query("//button[@data-testid='rating-option-{$post->id}-{$second->id}'][@disabled]")->length === 1);

    expect(RatingVote::query()->sole()->rating_option_id)->toBe($first->id);
})->with([PostStatus::Draft, PostStatus::Pending, PostStatus::Hidden, PostStatus::Rejected]);

it('refuses an answer from another of the post\'s questions', function () {
    $member = User::factory()->create();
    $post = Post::factory()->published()->create();
    $attribute = RatingGroup::query()->where('key', 'attribute')->firstOrFail()->options()->ordered()->firstOrFail();

    Livewire::actingAs($member)->test(CardVoting::class)
        ->call('answer', $post->id, 'type', $attribute->id)
        ->assertNotDispatched('rating-voted.'.$post->id.'.type')
        ->assertReturned(fn (string $html): bool => str_contains($html, e(__('ui.voting.option_unavailable')))
            && str_contains($html, 'answerQuestion(')
            && ! str_contains($html, '-results"'));

    expect(RatingVote::query()->exists())->toBeFalse();
});

it('keeps each of a card\'s questions with its own block by its key, drawn with the card or anew', function () {
    $post = Post::factory()->published()->create();
    $html = (string) $this->get(route('feed'))->assertOk()->getContent();

    foreach (['type', 'attribute'] as $key) {
        expect($html)->toContain('wire:key="post-card-rating-'.$key.'-'.$post->id.'"');
    }

    Livewire::test(CardVoting::class)
        ->call('question', $post->id, 'attribute')
        ->assertReturned(fn (string $html): bool => str_contains($html, 'wire:key="post-card-rating-attribute-'.$post->id.'"')
            && str_contains($html, 'x-init="watchQuestion(\'attribute\')"'));
});

it('asks a guest to sign in on an answer, saying why under the question', function () {
    $post = Post::factory()->published()->create();
    $option = RatingGroup::query()->where('key', 'type')->firstOrFail()->options()->ordered()->firstOrFail();

    Livewire::test(CardVoting::class)
        ->call('answer', $post->id, 'type', $option->id)
        ->assertDispatched('open-auth-modal', mode: 'login', trigger: 'rating')
        ->assertNotDispatched('post-vote-error')
        ->assertNotDispatched('rating-voted.'.$post->id.'.type')
        ->assertReturned(fn (string $html): bool => str_contains($html, e(__('ui.voting.sign_in_to_vote')))
            && str_contains($html, 'answerQuestion(')
            && ! str_contains($html, '-results"'));

    expect(RatingVote::query()->exists())->toBeFalse();
});

it('keeps a guest\'s answer waiting for an account, marked as not counted yet', function () {
    turnGuestVotesOn();
    asGuestBrowser(CARD_VOTING_TOKEN);
    $post = Post::factory()->published()->create();
    $option = RatingGroup::query()->where('key', 'type')->firstOrFail()->options()->ordered()->firstOrFail();

    Livewire::withCookie((string) config('games.visitor_cookie.name'), CARD_VOTING_TOKEN)
        ->test(CardVoting::class)
        ->call('answer', $post->id, 'type', $option->id)
        ->assertDispatched(WaitingVotesBar::CAST)
        ->assertReturned(fn (string $html): bool => str_contains($html, 'data-testid="rating-option-'.$post->id.'-waiting"'));

    expect(WaitingVote::query()->sole()->rating_option_id)->toBe($option->id)
        ->and(RatingVote::query()->exists())->toBeFalse();
});

it('draws a card\'s arrows and questions as they are now, for a vote on its post elsewhere', function () {
    $member = User::factory()->create();
    $post = Post::factory()->published()->create();
    $option = RatingGroup::query()->where('key', 'type')->firstOrFail()->options()->ordered()->firstOrFail();

    // Voted and answered in the open panel, through the post's own components.
    Livewire::actingAs($member)->test(PostVoting::class, ['postId' => $post->id, 'variant' => 'pill'])->call('vote', VoteType::Up->value);
    Livewire::actingAs($member)->test(RatingVoting::class, ['post' => $post, 'groupKey' => 'type'])->call('vote', $option->id);

    $voting = Livewire::actingAs($member)->test(CardVoting::class)
        ->call('arrows', $post->id)
        ->assertReturned(fn (string $html): bool => drawnCardArrows($html, $post->id)['up'] === 'true' && drawnCardArrows($html, $post->id)['score'] === '1')
        ->call('question', $post->id, 'type')
        ->assertReturned(fn (string $html): bool => str_contains($html, 'data-testid="rating-option-'.$post->id.'-results"'));

    // A post taken down meanwhile: its arrows say so, and its question is drawn no more, as the post's own copy
    // reads it again only while it is published.
    $post->update(['status' => PostStatus::Hidden]);

    $voting->call('arrows', $post->id)
        ->assertReturned(fn (string $html): bool => drawnCardArrows($html, $post->id)['unavailable'])
        ->call('question', $post->id, 'type')
        ->assertReturned(fn (string $html): bool => ! str_contains($html, 'rating-voting-type-'));
});

it('keeps nothing of any card, draws nothing of itself on a call, and queues only the calls that cast', function () {
    $post = Post::factory()->published()->create();
    $voting = Livewire::actingAs(User::factory()->create())->test(CardVoting::class);

    expect($voting->snapshot['data'])->toBe([])
        // A guest's first votes one after another, the second carrying the visitor cookie the first gave; a redraw beside them.
        ->and($voting->snapshot['memo']['async'] ?? [])->toEqualCanonicalizing(['arrows', 'question']);

    $voting->call('vote', $post->id, VoteType::Up->value);

    expect($voting->effects)->not->toHaveKey('html');
});
