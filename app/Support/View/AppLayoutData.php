<?php

namespace App\Support\View;

use App\Livewire\Feed\FeedPage;

final class AppLayoutData
{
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
