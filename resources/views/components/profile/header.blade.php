@props(['user'])

<div data-testid="profile-header" class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
    <div class="flex min-w-0 items-center gap-4">
        <div data-testid="profile-avatar">
            <x-ui.avatar
                :src="$user->resolved_avatar_url"
                :srcset="$user->resolved_avatar_srcset"
                :avif-srcset="$user->resolved_avatar_avif_srcset"
                :name="$user->resolved_display_name"
                size="xl"
                loading="eager"
            />
        </div>

        <div data-testid="profile-identity" class="min-w-0">
            <h1 {{ \App\Support\Locale\WrittenText::dir($user->resolved_display_name) }} class="w-fit max-w-full truncate text-2xl font-semibold text-rg-text">{{ $user->resolved_display_name }}</h1>
            <p class="mt-0.5 text-sm text-rg-muted"><bdi>{{ '@' . $user->username }}</bdi></p>

            @if($user->bio)
                <p {{ \App\Support\Locale\WrittenText::dir($user->bio) }} class="mt-2 max-w-md text-sm leading-relaxed text-rg-text2" data-testid="profile-bio">{{ $user->bio }}</p>
            @endif

            @if($user->profile_website_url)
                <a
                    href="{{ $user->profile_website_url }}"
                    target="_blank"
                    rel="ugc nofollow noopener noreferrer"
                    dir="ltr"
                    class="mt-1 inline-flex items-center gap-1 text-xs text-rg-accent hover:underline"
                    data-testid="profile-website"
                >
                    {{ $user->profile_website_url }}
                </a>
            @endif
        </div>
    </div>

    @if(isset($actions))
        <div class="flex shrink-0 items-center gap-2">
            {{ $actions }}
        </div>
    @endif
</div>
