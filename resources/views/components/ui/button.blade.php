@props([
    'variant' => 'primary',
    'size' => 'md',
    'type' => 'button',
    'disabled' => false,
    'fullWidth' => false,
    'elevated' => false,
])

@php
    $type = in_array($type, ['button', 'submit'], true) ? $type : 'button';
@endphp

<button
    {{ $attributes
        ->class(\App\Support\View\ButtonLook::classes((string) $variant, (string) $size, (bool) $fullWidth, (bool) $elevated))
        ->merge(['type' => $type]) }}
    @disabled($disabled)
>
    {{ $slot }}
</button>
