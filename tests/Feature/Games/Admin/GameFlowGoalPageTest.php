<?php

use App\Enums\BuiltInGoal;
use App\Enums\FunnelStepType;
use App\Enums\GameFlowGoal;
use App\Enums\GameFlowStepType;
use App\Filament\Resources\Games\GameResource;
use App\Filament\Resources\Games\Pages\EditGameFlow;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Support\Analytics\Funnels\FunnelAudience;
use Livewire\Livewire;

beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->draft = publishableGameDraft(1);
    $this->actingAs($this->draft['admin']);
});

it('shows the goal of a flow that follows its steps, and the step that reaches it', function () {
    $this->get(GameResource::getUrl('flow', ['record' => $this->draft['game']]))
        ->assertOk()
        ->assertSee('Goal of this flow')
        ->assertSeeInOrder(['Follow the steps', 'Now Account confirmed'])
        ->assertSee('Counted on step 3 · Full Result.')
        ->assertSee('One goal per flow. A published version keeps its goal; a change here counts from the next version you publish.')
        ->assertSee('data-testid="game-flow-goal-chip"', false);
});

it('saves the goal chosen, and offers the step a goal out of reach needs', function () {
    $page = Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->set('goal', 'email')
        ->assertSee('Nothing in this flow can reach this goal. Add an Email Capture step, or choose another goal.')
        ->assertSee('The goal “'.GameFlowGoal::Email->label().'” needs an Email Capture step.')
        ->assertSeeHtml('data-testid="game-flow-goal-fix"')
        ->call('addGoalStep');

    expect(collect($page->get('steps'))->pluck('type')->all())->toContain(GameFlowStepType::EmailCapture->value);

    $page->call('save')->assertHasNoErrors();

    expect($this->draft['flow']->fresh()->goal?->value)->toBe('email');

    $page->set('goal', '')->call('save');

    expect($this->draft['flow']->fresh()->goal)->toBeNull();
});

it('offers no step a goal needs while it doesn’t fit, and says what to change first', function () {
    // With no sign-up on Full Result, Registration CTA fits only once Full Result hands sign-up to a separate step.
    Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->set('steps.2.settings.signup', 'none')
        ->set('goal', 'account')
        ->assertSee('Nothing in this flow can reach this goal.')
        ->assertDontSeeHtml('data-testid="game-flow-goal-fix"')
        ->assertSeeHtml('data-testid="game-flow-goal-fix-hint"')
        ->assertSee('Set Full Result’s sign-up to a separate step first, then add Registration CTA.');
});

it('links a post to a Go to Post step by its address, and finds one by words of its title', function () {
    $post = Post::factory()->published()->create(['title' => 'A very fluffy cat']);
    $host = parse_url((string) config('app.url'), PHP_URL_HOST);

    $page = Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('insertStep', 'go_to_post')
        ->set('steps.3.settings.post_target', 'chosen')
        ->set('postLink', 'https://elsewhere.example/posts/'.$post->id)
        ->call('linkPost')
        ->assertSet('postLinkError', 'No post with that link on '.$host.'. Only posts on this site can be linked.')
        ->set('postLink', 'fluffy')
        ->call('linkPost')
        ->assertSee('A very fluffy cat')
        ->call('choosePost', $post->id)
        ->assertSet('steps.3.settings.post_id', $post->id)
        ->assertSee('data-testid="game-flow-linked-post"', false)
        ->assertDispatched('rg-admin-toast');

    $page->call('unlinkPost')->assertSet('steps.3.settings.post_id', null)
        ->set('postLink', 'https://'.$host.'/posts/'.$post->id)
        ->call('linkPost')
        ->assertSet('steps.3.settings.post_id', $post->id)
        ->set('postLink', 'no such words here')
        ->call('linkPost')
        ->assertSet('postLinkError', 'No post title or author has these words.');
});

it('asks for a rating group on the post, and stops asking', function () {
    RatingOption::factory()->for(RatingGroup::factory()->create(['key' => 'cuteness']), 'group')->create();

    Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('insertStep', 'go_to_post')
        ->call('toggleAsk', 'cuteness')
        ->assertSet('steps.3.settings.ask_groups', 'cuteness')
        ->call('toggleAsk', 'cuteness')
        ->assertSet('steps.3.settings.ask_groups', '');
});

it('groups each setting’s radios by their own name, so the arrow keys move within one setting', function () {
    Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('selectStep', 2)
        ->assertSeeHtml('name="steps.2.settings.onward" value="next"')
        ->assertSeeHtml('name="steps.2.settings.signup" value="none"')
        ->call('selectStep', 1)
        ->assertSeeHtml('name="steps.1.settings.advance" value="button"');
});

it('blocks sign-up and sharing while Full Result sends visitors on', function () {
    Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('selectStep', 2)
        ->set('steps.2.settings.onward', 'feed')
        ->assertSee('Three votes in the feed within 30 minutes count as Voted in the feed.')
        ->assertSee('Which feed')
        ->assertDontSee('Sign-up for anonymous visitors');
});

it('prices each step on its card and in its panel, mobile and desktop, from the worked-out chances', function () {
    $game = $this->draft['game'];
    finishedChanceRun([
        'g'.$game->id.'|d:mobile' => ['opened' => ['chance' => 0.1], 'started' => ['chance' => 0.2], 'completed' => ['chance' => 0.4]],
        'g'.$game->id.'|d:desktop' => ['opened' => ['chance' => 0.1], 'started' => ['chance' => 0.3], 'completed' => ['chance' => 0.6]],
    ]);

    $page = Livewire::test(EditGameFlow::class, ['record' => $game->id])->call('selectStep', 1);
    $cards = collect($page->viewData('cards'))->keyBy('label');

    // An account is $0.50 before bonuses: a step is worth its chance of one, a step with several rows its best.
    expect($cards['Landing']['worth']['text'])->toBe('$0.050')
        ->and($cards['Game']['worth']['text'])->toBe('up to $0.20 / $0.30')
        ->and($cards['Game']['worth']['tip'])->toContain('Round 1 answered · game finished $0.20 / $0.30');

    $page->assertSee('What this step is worth')
        ->assertSeeInOrder(['When reached', 'Game started', '$0.10', '$0.15', 'game finished', '$0.20', '$0.30'])
        ->assertSee('All prices');
});

it('prices only what reaches an account while nothing is worked out', function () {
    $page = Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])->call('selectStep', 0);
    $cards = collect($page->viewData('cards'))->keyBy('label');

    // The account is worth its price whatever the chances; the steps before it are worth nothing yet.
    expect($cards['Landing']['worth'])->toBeNull()
        ->and($cards['Game']['worth'])->toBeNull()
        ->and($cards['Full Result']['worth']['text'])->toBe('up to $0.50')
        ->and($page->html())->toContain('Not worked out yet');
});

it('chooses a goal from the menu, and goes back to the steps', function () {
    Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->assertSeeHtml('data-testid="game-flow-goal-option-email"')
        ->assertSee('Needs an Email Capture step')
        ->set('goal', 'email')
        ->assertSee('Nothing in this flow can reach this goal.')
        ->set('goal', '')
        ->assertSet('goal', '')
        ->assertDontSee('Nothing in this flow can reach this goal.');
});

it('looks a post up by its title as it is typed, and links the one picked', function () {
    $post = gamePost(900, 100);
    $post->forceFill(['title' => 'A very particular puppy'])->save();

    Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('insertStep', 'go_to_post')
        ->set('steps.3.settings.post_target', 'chosen')
        ->set('postLink', 'particular pup')
        ->assertSet('postMatches.0.id', $post->id)
        ->assertSee('A very particular puppy')
        ->call('choosePost', $post->id)
        ->assertSet('steps.3.settings.post_id', $post->id)
        ->assertSet('postMatches', [])
        ->assertSee('#'.$post->id.' · by');
});

it('asks for rating groups on a Full Result saved before it could send to a post', function () {
    RatingGroup::factory()->create(['key' => 'cuteness']);
    $page = Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->call('selectStep', 2)
        ->set('steps.2.settings', ['show_score' => true, 'show_profile' => true, 'share_enabled' => true, 'signup' => 'inline', 'onward' => 'post']);

    $page->call('toggleAsk', 'cuteness')->assertSet('steps.2.settings.ask_groups', 'cuteness');
});

it('offers the goals of the list beside the game’s own, each with what it needs of the flow', function () {
    $voters = votersGoal();
    $mail = keptFunnel('Left an email, then voted', [FunnelStepType::Landed, FunnelStepType::GameEmail, FunnelStepType::Voted], ['is_goal' => true]);
    keptFunnel('Only a funnel');
    keptFunnel('Archived goal', attributes: ['is_goal' => true, 'archived_at' => now()]);

    $page = Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id]);
    $groups = collect($page->viewData('goalCard')['groups'])->mapWithKeys(fn (array $group): array => [(string) $group['title'] => collect($group['choices'])->pluck('status', 'label')->all()]);

    expect($groups->keys()->all())->toBe(['', 'Your goals', 'In the game', 'On the whole site'])
        ->and($groups['Your goals'])->toBe(['Left an email, then voted' => 'Needs an Email Capture step', 'Voted within a week' => 'Reached on the site'])
        ->and($groups['In the game'])->toHaveCount(count(GameFlowGoal::cases()))
        ->and($groups['On the whole site'])->toHaveCount(9)->toHaveKey(builtIn(BuiltInGoal::Published)->name)
        ->and($page->html())->not->toContain('Only a funnel')->not->toContain('Archived goal');

    $page->set('goal', 'funnel:'.$voters->id)
        ->assertSeeHtml('data-testid="game-flow-goal-steps"')
        ->assertSeeInOrder(['Started a game: ', 'Voted'])
        ->assertSee('Within 7 days of the start of this game.')
        ->assertDontSee('Nothing in this flow can reach this goal.')
        ->call('save')->assertHasNoErrors();

    expect($this->draft['flow']->fresh()->goal_id)->toBe($voters->id);

    // The step the goal needs, added from the card.
    $page->set('goal', 'funnel:'.$mail->id)
        ->assertSee('Nothing in this flow can reach this goal. Add an Email Capture step, or choose another goal.')
        ->call('addGoalStep')
        ->assertDontSee('Nothing in this flow can reach this goal.')
        ->call('save')->assertHasNoErrors();

    expect($this->draft['flow']->fresh()->goal_id)->toBe($mail->id);
});

it('says whom a goal is of, where that isn’t everyone', function () {
    $paid = keptFunnel('Paid voters', attributes: ['is_goal' => true, 'definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::Voted], audience: ['traffic' => FunnelAudience::PAID])->toArray()]);
    $everyones = votersGoal();

    Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->set('goal', 'funnel:'.$paid->id)
        ->assertSee('Only these visitors can reach it: Paid traffic. A play begun on no recorded visit reaches nothing.')
        ->set('goal', 'funnel:'.$everyones->id)
        ->assertDontSee('Only these visitors can reach it');
});

it('says why a goal can’t be a game’s, and shows one archived only where it is in use', function () {
    $ofGame = keptFunnel('The game’s own', [FunnelStepType::Landed, FunnelStepType::GameGoal], ['is_goal' => true]);
    $page = Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->set('goal', 'funnel:'.$ofGame->id)
        ->assertSee('This goal can’t be the goal of a game. It asks for the goal of a game itself. Choose another goal.')
        ->assertDontSeeHtml('data-testid="game-flow-goal-steps"')
        ->assertDontSeeHtml('data-testid="game-flow-goal-fix"');

    // One that can be, archived before it was saved.
    $voters = votersGoal();
    $page->set('goal', 'funnel:'.$voters->id)->assertDontSee('This goal can’t be the goal of a game');
    $voters->forceFill(['archived_at' => now()])->save();
    $page->call('$refresh')->assertSee('Archived: offered to no other flow')
        ->call('save')->assertHasErrors('goal')
        ->set('goal', '')->assertDontSee('Archived: offered to no other flow')
        ->call('save')->assertHasNoErrors();
});

it('says a goal chosen is gone', function () {
    Livewire::test(EditGameFlow::class, ['record' => $this->draft['game']->id])
        ->set('goal', 'funnel:999999')
        ->assertSeeHtml('data-testid="game-flow-goal-gone"')
        ->call('save')->assertHasErrors('goal');
});
