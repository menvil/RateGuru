{{--
    Translation notices (TranslationNotices): a bell in the top bar for whoever
    translates, with how many notices are not read yet, and the list of them in
    a drawer — what became of their suggestions and questions, each leading to
    its line. Opening the list reads them.
--}}
<div class="rg-admin-translation-notices">
    @if ($shown)
        <button
            type="button"
            class="rg-admin-icon-button rg-admin-icon-button--ghost rg-admin-icon-button--md rg-admin-translation-notices__bell"
            wire:click="openNotices"
            aria-haspopup="dialog"
            aria-label="Translation notices{{ $unread > 0 ? ', '.$unread.' not read' : '' }}"
            title="Translation notices"
        >
            <x-admin.ui.icon name="bell-ring" :size="18" />
            @if ($unread > 0)
                <span class="rg-admin-translation-notices__count" aria-hidden="true">{{ $unread > 99 ? '99+' : $unread }}</span>
            @endif
        </button>

        @if ($open)
            <x-admin.ui.drawer title="Translation notices" subtitle="What became of your suggestions and questions" id="rg-admin-translation-notices" x-on:dismiss="$wire.closeNotices()">
                @if ($notices === [])
                    <x-admin.ui.empty-state icon="check" title="Nothing yet">When an administrator decides one of your suggestions or answers a question, it shows here.</x-admin.ui.empty-state>
                @else
                    <ul class="rg-admin-translation-notices__list">
                        @foreach ($notices as $notice)
                            <li @class(['rg-admin-translation-notices__item', 'rg-admin-translation-notices__item--unread' => $notice['unread']]) wire:key="notice-{{ $notice['id'] }}">
                                <span>{{ $notice['text'] }}</span>
                                @if ($notice['reason'] !== null)
                                    <span class="rg-admin-table__meta">{{ $notice['reason'] }}</span>
                                @endif
                                <span class="rg-admin-table__meta">{{ $notice['when'] }} · <a href="{{ $notice['url'] }}" class="rg-admin-link rg-admin-link--quiet">Open the line</a></span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-admin.ui.drawer>
        @endif
    @endif
</div>
