{{--
    A link had already gone out within the last minute, so no other was sent:
    when another can be asked for. Said beside the words that the link was
    sent, not as an error. It goes by itself once the wait is over, and with
    whatever else the server said of the last try (data-server-error).
--}}
@props(['minutes'])

@if ($minutes !== null)
    <p
        x-data
        x-init="setTimeout(() => $el.remove(), {{ $minutes * 60_000 }})"
        {{ $attributes->merge(['class' => 'text-sm text-rg-text2']) }}
        data-server-error
    >{{ __('auth.verify_email.throttled', ['minutes' => \App\Support\Locale\LocalNumber::format((int) $minutes)]) }}</p>
@endif
