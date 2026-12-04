{{--
    A Full Result hiding the result from guests until they sign up: the words
    of its lock, then what it offers them meanwhile under "Not now?" — each
    switched on or off, moved up or down, its own settings under it while it
    is on — and last the result without an account.
--}}
@use('App\Enums\GameFlowStepType')
@use('App\Enums\GameResultOffer')
@use('App\Support\Games\Flow\GameFlowStepSettings')
@php
    $settings = GameFlowStepSettings::normalize(GameFlowStepType::FullResult, (array) ($step['settings'] ?? []));
    $order = array_map(fn (string $value): GameResultOffer => GameResultOffer::from($value), explode(',', (string) $settings['offer_order']));
    $hasDuel = collect($steps)->slice($selected + 1, 1)->contains(fn (array $next): bool => ($next['type'] ?? null) === GameFlowStepType::Duel->value);
    $way = $settings['onward'];
    $notes = [
        'duel' => $hasDuel ? 'The challenge the result shows: the first rival, the target and Accept the challenge. The Duel’s gate asks for an account again before the boss.' : 'No Duel follows this step: add one right after it to offer its challenge.',
        'post' => 'The post block the result shows as a way on, its button going to the post. A vote there asks for an account, and one within 7 days counts for this game.',
        'feed' => 'Three votes in the feed within 30 minutes count as Voted in the feed.',
        'replay' => 'Play the game again, the result still waiting.',
    ];
@endphp
<div class="rg-admin-field rg-admin-games__hidden-result" data-testid="game-flow-hidden-result">
    <span class="rg-admin-games__note">The headline shows the player’s numbers while Show score is on; the line below while it is off.</span>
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
                        @if ($way === 'post')
                            <span class="rg-admin-games__note">The post is the one set under Way on.</span>
                        @else
                            @include('filament.pages.games.flow.post-settings')
                        @endif
                    @elseif ($offer === GameResultOffer::Feed)
                        @if ($way === 'feed')
                            <span class="rg-admin-games__note">The feed is the one set under Way on.</span>
                        @else
                            @include('filament.pages.games.flow.choice', ['label' => 'Which feed', 'options' => $feedSorts, 'value' => $settings['feed_sort'], 'model' => $path.'.settings.feed_sort'])
                        @endif
                    @endif
                @endif
            </div>
        @endforeach
    </fieldset>

    <x-admin.ui.switch label="Not now — show my result" id="rg-admin-step-offer-result" :checked="(bool) $settings['offer_result']" on-hint="Last, under the rest: the result without an account, kept theirs on this attempt." off-hint="The result waits for an account. Visitors can still take what is offered above, or leave." wire:model.live="{{ $path }}.settings.offer_result" />
    <span class="rg-admin-games__note">Nothing offered and no Not now: the sign-up alone. Two versions that differ here can share the traffic, to see which brings more accounts.</span>
</div>
