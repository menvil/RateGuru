<?php

namespace App\Support\View;

use App\Livewire\Feed\FeedPage;

final class AppLayoutData
{
    /**
     * The pages that list posts as cards (x-feed.post-card). Only these carry the post panel, the share dialog and the
     * picture viewer a card opens (docs/architecture/performance.md, "One dialog per page"): a page given cards is
     * named here, or its cards open nothing.
     *
     * @var list<string> the routes' names
     */
    public const array ROUTES_WITH_POST_CARDS = ['feed', FeedPage::SFW_ROUTE, 'profile.show', 'saved-posts.index'];

    /**
     * @return array{isFeedRoute: bool, profileHref: string|null}
     */
    public function toArray(): array
    {
        $user = auth()->user();

        return [
            'isFeedRoute' => request()->routeIs('feed', FeedPage::SFW_ROUTE),
            'profileHref' => $user
                ? (filled($user->username) ? route('profile.show', ['username' => $user->username]) : route('profile.edit'))
                : null,
        ];
    }
}
