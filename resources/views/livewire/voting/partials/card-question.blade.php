{{-- A post card's rating question, as the question's own component draws it (livewire:voting.rating-voting):
     drawn with the card, and again by the list's one voting (livewire:voting.card-voting) after each answer,
     which the card puts in place of this (docs/architecture/performance.md, "One voting per list"). The list's
     own redrawing leaves it alone (wire:ignore), as it left the component alone, and keeps each question with
     its own block by its key, as it kept each component. The card hears its answers while it is drawn
     (watchQuestion). A post no longer published draws its question bare: no answers, nothing to press. --}}
<div
    data-testid="post-card-rating-{{ $groupKey }}"
    data-card-question="{{ $groupKey }}"
    wire:key="post-card-rating-{{ $groupKey }}-{{ $postId }}"
    wire:ignore
    x-init="watchQuestion({{ \Illuminate\Support\Js::from((string) $groupKey) }})"
>
    @if($group !== null && $drawn)
        @php($buttons = $options ?? $group->options)
        <div data-testid="rating-voting-{{ $group->key }}-{{ $postId }}">
            <x-voting.rating-options
                :group="$group"
                :options="$buttons"
                :reading="$reading ?? []"
                :scale="$scale ?? null"
                :selected-option-id="$selectedOptionId"
                :guest="! auth()->check()"
                :waiting="$waiting"
                :disabled="! $canVote"
                :is-own-post="$ownPost"
                :error="$error"
                :distribution="$distribution"
                :variant="$buttons->count() > 2 ? 'compact' : 'default'"
                test-id-prefix="rating-option-{{ $postId }}"
                wiring="card"
            />
        </div>
    @endif
</div>
