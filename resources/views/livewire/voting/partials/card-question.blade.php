{{-- A post card's rating question, as the question's own component draws it (livewire:voting.rating-voting):
     drawn with the card, and again by the list's one voting (livewire:voting.card-voting) after each answer,
     which the card puts in place of this (docs/architecture/performance.md, "One voting per list"). The list's
     own redrawing leaves it alone (wire:ignore), as it left the component alone. --}}
<div data-testid="post-card-rating-{{ $groupKey }}" data-card-question="{{ $groupKey }}" wire:ignore>
    @if($group !== null && $post !== null)
        <div data-testid="rating-voting-{{ $group->key }}-{{ $post->id }}">
            <x-voting.rating-options
                :group="$group"
                :options="$group->options"
                :selected-option-id="$selectedOptionId"
                :guest="! auth()->check()"
                :waiting="$waiting"
                :disabled="! $canVote"
                :is-own-post="auth()->check() && (int) $post->user_id === (int) auth()->id()"
                :error="$error"
                :distribution="$distribution"
                :variant="$group->options->count() > 2 ? 'compact' : 'default'"
                test-id-prefix="rating-option-{{ $post->id }}"
                wiring="card"
            />
        </div>
    @endif
</div>
