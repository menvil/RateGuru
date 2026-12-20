<div>
    @if($group !== null && $post !== null)
        <div data-testid="rating-voting-{{ $group->key }}-{{ $post->id }}">
            <x-voting.rating-options
                :group="$group"
                :options="$options"
                :reading="$reading"
                :scale="$scale"
                :selected-option-id="$selectedOptionId"
                :guest="! auth()->check()"
                :waiting="$waiting"
                :disabled="$votingDisabled"
                :is-own-post="$isOwnPost"
                :error="$error"
                :distribution="$distribution"
                :variant="$buttonVariant"
                test-id-prefix="rating-option-{{ $post->id }}"
            />
        </div>
    @endif
</div>
