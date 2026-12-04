@props(['messages'])

{{-- What the server refused, as it came back: a screen that moves on past it can take it away (data-server-error). --}}
@if ($messages)
    <ul {{ $attributes->merge(['class' => 'text-sm text-rg-danger space-y-1']) }} data-server-error>
        @foreach ((array) $messages as $message)
            <li>{{ $message }}</li>
        @endforeach
    </ul>
@endif
