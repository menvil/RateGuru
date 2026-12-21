@props([
    'src' => null,
    'srcset' => null,
    // The srcset's AVIF copies (resolved_avatar_avif_srcset), when it has them.
    'avifSrcset' => null,
    'name' => '',
    'size' => 'md',
    'color' => 'purple',
    // Lazy unless the caller draws it above the fold, as the signed-in header and a profile's header do.
    'loading' => 'lazy',
])

@php
    use Illuminate\Support\Str;

    $sizeClass = [
        'sm' => 'size-6 text-[10px]',
        'md' => 'size-7 text-[11px]',
        'base' => 'size-8 text-[13px]',
        'lg' => 'size-9 text-sm',
        'xl' => 'size-[42px] text-base',
        '2xl' => 'size-16 text-[25px]',
    ][$size] ?? 'size-7 text-[11px]';

    // The size drawn, in CSS pixels: what the srcset is chosen for (without it a browser takes the picture
    // as wide as the screen and fetches its biggest size), and the box the img holds before it loads.
    $pixels = ['sm' => 24, 'md' => 28, 'base' => 32, 'lg' => 36, 'xl' => 42, '2xl' => 64][$size] ?? 28;

    $colors = [
        'purple' => 'from-rg-accent to-rg-accent2',
        'blue' => 'from-[#2563eb] to-[#60a5fa]',
        'sky' => 'from-[#0284c7] to-[#7dd3fc]',
        'yellow' => 'from-[#b45309] to-[#facc15]',
        'green' => 'from-[#15803d] to-[#86efac]',
    ];

    $colorClass = $colors[$color] ?? $colors['purple'];

    $displayName = trim((string) $name);
    $initials = Str::of($displayName)->substr(0, 1)->upper()->toString();
    $initials = $initials !== '' ? $initials : '?';
    $accessibleName = $displayName !== '' ? $displayName : $initials;
@endphp

<span
    {{ $attributes->merge([
        'class' => "{$sizeClass} inline-flex shrink-0 items-center justify-center overflow-hidden rounded-full bg-gradient-to-br {$colorClass} font-bold text-white ring-1 ring-rg-borderSoft",
    ]) }}
    @if (blank($src))
        role="img"
        aria-label="{{ $accessibleName }}"
    @endif
>
    @if (filled($src))
        <x-media.picture :avif-srcset="$srcset ? $avifSrcset : null" :sizes="$srcset ? $pixels.'px' : null">
            <img
                src="{{ $src }}"
                @if($srcset) srcset="{{ $srcset }}" sizes="{{ $pixels }}px" @endif
                width="{{ $pixels }}"
                height="{{ $pixels }}"
                alt="{{ $displayName }}"
                loading="{{ $loading }}"
                decoding="async"
                class="size-full object-cover"
            >
        </x-media.picture>
    @else
        <span aria-hidden="true">{{ $initials }}</span>
    @endif
</span>
