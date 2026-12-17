{{--
    Translation notices (TranslationNotices): a bell in the top bar for a
    translator — and for an administrator once a suggestion of theirs has been
    told of — with how many notices are not read yet, and the list of them in
    a drawer — what became of their suggestions and questions, each leading to
    its line. Opening the list reads them; the ones it read are marked new. The
    drawer is moved to the end of the page, above every layer of the screen,
    not inside the top bar. For anyone else it draws nothing.
--}}
<div class="rg-admin-translation-notices" @unless ($shown) hidden @endunless>
    @if ($shown)
        <button
            type="button"
            class="rg-admin-icon-button rg-admin-icon-button--ghost rg-admin-icon-button--md rg-admin-translation-notices__bell"
            wire:click="openNotices"
            aria-haspopup="dialog"
            aria-expanded="{{ $open ? 'true' : 'false' }}"
            aria-controls="rg-admin-translation-notices"
            aria-label="Translation notices{{ $unread > 0 ? ', '.$unread.' not read' : '' }}"
            title="Translation notices"
        >
            <x-admin.ui.icon name="bell-ring" :size="18" />
            @if ($unread > 0)
                <span class="rg-admin-translation-notices__count" aria-hidden="true">{{ $unread > 99 ? '99+' : $unread }}</span>
            @endif
        </button>

        @if ($open)
            @teleport('body')
                <x-admin.ui.drawer title="Translation notices" subtitle="What became of your suggestions and questions" id="rg-admin-translation-notices" x-on:dismiss="$wire.closeNotices()">
                    @if ($notices === [])
                        <x-admin.ui.empty-state icon="check" title="Nothing yet">When an administrator decides one of your suggestions or answers a question, it shows here.</x-admin.ui.empty-state>
                    @else
                        <ul class="rg-admin-translation-notices__list">
                            @foreach ($notices as $notice)
                                <li @class(['rg-admin-translation-notices__item', 'rg-admin-translation-notices__item--unread' => $notice['unread']]) wire:key="notice-{{ $notice['id'] }}">
                                    <span>
                                        @if ($notice['unread'])
                                            <x-admin.ui.badge tone="warning">New</x-admin.ui.badge>
                                        @endif
                                        {{ $notice['text'] }}
                                    </span>
                                    @if ($notice['reason'] !== null)
                                        <span class="rg-admin-table__meta rg-admin-site-text__answer">{{ $notice['reason'] }}</span>
                                    @endif
                                    <span class="rg-admin-table__meta"><time title="{{ $notice['at'] }}">{{ $notice['when'] }}</time> · <a href="{{ $notice['url'] }}" class="rg-admin-link rg-admin-link--quiet">Open the line<span class="rg-admin-sr-only">: {{ $notice['key'] }}</span></a></span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-admin.ui.drawer>
            @endteleport
        @endif
    @endif
</div>
