{{--
    A Full Result hiding the result from guests until they sign up: what its
    lock shows of the result — the score, the profile's name — and its words,
    then what it offers them meanwhile under "Not now?" — each
    switched on or off, moved up or down, its own settings under it while it
    is on: Rate a post holds which post and what is asked there, Go to the
    feed which feed — the same ones Way on uses, so Way on points here
    while they are on — then the result without an account, and last
    Google's sign-in card offered by itself.
--}}
@use('App\Enums\GameFlowStepType')
@use('App\Enums\GameResultOffer')
@use('App\Support\Games\Flow\GameFlowStepSettings')
@php
    $settings = GameFlowStepSettings::normalize(GameFlowStepType::FullResult, (array) ($step['settings'] ?? []));
    $order = array_map(fn (string $value): GameResultOffer => GameResultOffer::from($value), explode(',', (string) $settings['offer_order']));
    $hasDuel = collect($steps)->slice($selected + 1, 1)->contains(fn (array $next): bool => ($next['type'] ?? null) === GameFlowStepType::Duel->value);
    $notes = [
        'duel' => $hasDuel ? 'The challenge the result shows: the first rival, the target and Accept the challenge. The Duel’s own account gate, if it has one, still asks where its settings put it.' : 'No Duel follows this step: add one right after it to offer its challenge.',
        'post' => 'The post block the result shows as a way on, its button going to the post. A vote there asks for an account, and one within 7 days counts for this game.',
        'feed' => 'Three votes in the feed within 30 minutes count as Voted in the feed.',
        'replay' => 'Play the game again, the result still waiting.',
    ];
@endphp
<div class="rg-admin-field rg-admin-games__hidden-result" data-testid="game-flow-hidden-result">
    <span class="rg-admin-games__note">What a guest sees before signing up. Once the result is theirs — signed up, logged in or Not now chosen — the card shows it all: the score and the profile.</span>
    <x-admin.ui.switch label="Score before sign-up" id="rg-admin-step-lock-score" :checked="(bool) $settings['lock_shows_score']" on-hint="The player’s numbers: the headline, or under your own headline." off-hint="No numbers before signing up." wire:model.live="{{ $path }}.settings.lock_shows_score" data-testid="game-flow-lock-score" />
    <x-admin.ui.switch label="Title before sign-up" id="rg-admin-step-lock-profile" :checked="(bool) $settings['lock_shows_profile']" on-hint="The profile the player earned, named in the locked card; its picture and description wait for the account." off-hint="The locked card names nothing." wire:model.live="{{ $path }}.settings.lock_shows_profile" data-testid="game-flow-lock-profile" />
    <span class="rg-admin-games__note">Your headline leads, the numbers under it while Score before sign-up is on. Left empty, the numbers are the headline — or “Your result is ready” while it is off.</span>
    @include('filament.pages.games.flow.texts', ['columns' => ['locked_title', 'locked_prompt', 'locked_more']])

    <fieldset class="rg-admin-field rg-admin-games__offers">
        <legend class="rg-admin-label">Offered under “Not now?”, in this order</legend>
        @foreach ($order as $position => $offer)
            @php($on = (bool) $settings[$offer->setting()])
            <div @class(['rg-admin-games__offer', 'rg-admin-games__offer--on' => $on]) data-testid="game-flow-offer-{{ $offer->value }}">
                <div class="rg-admin-games__offer-head">
                    <x-admin.ui.switch :label="$offer->label()" :id="'rg-admin-step-offer-'.$offer->value" :checked="$on" wire:model.live="{{ $path }}.settings.{{ $offer->setting() }}" />
                    <span class="rg-admin-games__offer-moves">
                        <x-admin.ui.icon-button icon="chevron-up" :label="'Move '.$offer->label().' up'" size="sm" :disabled="$position === 0" wire:click="moveOffer('{{ $offer->value }}', -1)" />
                        <x-admin.ui.icon-button icon="chevron-down" :label="'Move '.$offer->label().' down'" size="sm" :disabled="$position === count($order) - 1" wire:click="moveOffer('{{ $offer->value }}', 1)" />
                    </span>
                </div>
                @if ($on)
                    <span class="rg-admin-games__note">{{ $notes[$offer->value] }}</span>
                    @if ($offer === GameResultOffer::Post)
                        @include('filament.pages.games.flow.post-settings')
                    @elseif ($offer === GameResultOffer::Feed)
                        @include('filament.pages.games.flow.choice', ['label' => 'Which feed', 'options' => $feedSorts, 'value' => $settings['feed_sort'], 'model' => $path.'.settings.feed_sort'])
                    @endif
                @endif
            </div>
        @endforeach
    </fieldset>

    <x-admin.ui.switch label="Not now — show my result" id="rg-admin-step-offer-result" :checked="(bool) $settings['offer_result']" on-hint="Last, under the rest: the result without an account, kept theirs on this attempt." off-hint="The result waits for an account. Visitors can still take what is offered above, or leave." wire:model.live="{{ $path }}.settings.offer_result" />
    <x-admin.ui.switch label="Google’s sign-in card" id="rg-admin-step-google-card" :checked="(bool) $settings['google_card']" on-hint="Google offers its sign-in card by itself as the lock shows — at the foot of a phone’s screen, at the top right of a computer’s — to a visitor signed in to Google in their browser; one tap makes the account and opens the result. Closing it holds it back for that visitor a while, longer each time. Only while Project settings → Sign in with Google without leaving the page is on." off-hint="Only the sign-up below the headline, Google’s button among it." wire:model.live="{{ $path }}.settings.google_card" data-testid="game-flow-google-card" />
    <span class="rg-admin-games__note">Nothing offered and no Not now: the sign-up alone. Two versions that differ here can share the traffic, to see which brings more accounts.</span>
</div>
