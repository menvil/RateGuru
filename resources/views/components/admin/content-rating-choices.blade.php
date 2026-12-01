{{--
    Mark SFW and Mark NSFW, a moderator's word over the classifiers': the one
    a moderator already gave is not offered again. $call gives the wire:click
    for a rating's value.
--}}
@props(['rating', 'byModerator', 'call', 'testid'])
@foreach (\App\Enums\ContentRating::moderatorChoices() as $choice)
    @unless ($byModerator && $rating === $choice->value)
        <x-admin.ui.button size="sm" variant="ghost" {{ $attributes }} wire:click="{{ $call($choice->value) }}" wire:loading.attr="disabled" data-testid="{{ $testid }}-{{ $choice->value }}">Mark {{ $choice->label() }}</x-admin.ui.button>
    @endunless
@endforeach
