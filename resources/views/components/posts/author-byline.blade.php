@props([
    'post',
    // On a feed card, whose own click opens the post: the links keep their click, and the name is a size smaller.
    'inCard' => false,
])

{{-- A post's author as every post draws it: the picture, then the name with its level over the @name and the
     time. Two siblings, laid out by the row they are put in. --}}
@php
    $author = $post->user;
    $username = $author?->public_username;
    $name = $author?->resolved_display_name ?? __('ui.user.unknown');
    $nameSize = $inCard ? 'text-[13px]' : 'text-sm';
@endphp

@if($username)
    <a href="{{ route('profile.show', $username) }}" wire:navigate @if($inCard) x-on:click.stop @endif class="shrink-0 rounded-full focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent">
        <x-ui.avatar :src="$author->resolved_avatar_url" :srcset="$author->resolved_avatar_srcset" :avif-srcset="$author->resolved_avatar_avif_srcset" :name="$name" size="lg" />
    </a>
@else
    <x-ui.avatar :src="$author?->resolved_avatar_url" :srcset="$author?->resolved_avatar_srcset" :avif-srcset="$author?->resolved_avatar_avif_srcset" :name="$name" size="lg" />
@endif

<div @class(['min-w-0', 'flex-1' => $inCard])>
    @if($username)
        <span class="flex min-w-0 items-center gap-1.5">
            <a href="{{ route('profile.show', $username) }}" wire:navigate @if($inCard) x-on:click.stop @endif {{ \App\Support\Locale\WrittenText::dir($name) }} class="block w-fit max-w-full truncate {{ $nameSize }} font-semibold text-rg-text hover:underline focus-visible:outline-none">{{ $name }}</a>
            <x-user.level :user="$author" />
        </span>
    @else
        <div {{ \App\Support\Locale\WrittenText::dir($name) }} class="w-fit max-w-full truncate {{ $nameSize }} font-semibold text-rg-text">{{ $name }}</div>
    @endif

    <div class="truncate text-xs text-rg-muted">
        @if($username)
            <bdi>{{ '@' . $username }}</bdi>
        @endif
        @if($post->published_at)
            {{ $username ? ' · ' : '' }}{{ $post->published_at->diffForHumans() }}
        @endif
    </div>
</div>
