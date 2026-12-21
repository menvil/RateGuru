@php
    /*
     * Users (ListUsers). The tabs, then one card: the search over the
     * username, the name and the email address, the role and the suspicious,
     * read on the server; the table and its pages. Header and rows share one
     * grid; where the card is narrower than the grid, the card scrolls
     * sideways and every column stays (TBL-01). A person is edited in the
     * drawer over the list (UserEditor).
     */
    $total = $paginator->total();
@endphp

<div class="rg-admin rg-admin-screen" x-data>
    @include('filament.pages.editor.script')

    <section class="rg-admin-page-header" aria-labelledby="rg-admin-users-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-users-title" class="rg-admin-page-header__title">Users</h1>
            <p class="rg-admin-page-header__description">
                Status changes only through moderation actions. Trust decides whether a person’s posts skip review.
            </p>
        </div>
        <dl class="rg-admin-stats">
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Total</dt>
                <dd class="rg-admin-stat__value">{{ $stats['total'] }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Restricted</dt>
                <dd class="rg-admin-stat__value">{{ $stats['restricted'] }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Staff</dt>
                <dd class="rg-admin-stat__value">{{ $stats['staff'] }}</dd>
            </div>
        </dl>
    </section>

    <div class="rg-admin-screen__body">
        <x-admin.ui.tabs label="Users area" :active="$status" :items="$tabs" />

        <div class="rg-admin-table">
            <div class="rg-admin-toolbar">
                <x-admin.ui.search-field
                    class="rg-admin-toolbar__search"
                    placeholder="Search username, name, email or IP"
                    name="q"
                    id="rg-admin-users-search"
                    :value="$q"
                    wire:model.live.debounce.300ms="q"
                    clearable
                />
                <x-admin.ui.filter-dropdown label="Role" id="rg-admin-users-role" :options="$roles" :value="$role" wire:model.live="role" />
                @if ($suspicious)
                    <span class="rg-admin-filter-chip">
                        Suspicious: shadowbanned or reported content
                        <button type="button" class="rg-admin-filter-chip__remove" aria-label="Remove filter Suspicious" wire:click="$set('suspicious', false)">
                            <x-admin.ui.icon name="x" :size="12" />
                        </button>
                    </span>
                @endif
                @if ($roleName !== null)
                    <span class="rg-admin-filter-chip">
                        Role: {{ $roleName }}
                        <button type="button" class="rg-admin-filter-chip__remove" aria-label="Remove filter Role: {{ $roleName }}" wire:click="$set('role', '')">
                            <x-admin.ui.icon name="x" :size="12" />
                        </button>
                    </span>
                @endif
                {{-- Always present, so a screen reader hears the new count while focus stays in the field. --}}
                <span class="rg-admin-toolbar__count" role="status">{{ number_format($total) }} {{ \Illuminate\Support\Str::plural('person', $total) }}{{ $filtered ? ' match' : '' }}</span>
            </div>

            @if ($rows !== [])
                <div class="rg-admin-table__scroll rg-admin-users__table">
                    <div class="rg-admin-table__grid rg-admin-users__grid" role="table" aria-label="Users">
                        <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                            <div class="rg-admin-table__cell" role="columnheader">Username</div>
                            <div class="rg-admin-table__cell" role="columnheader">Email</div>
                            <div class="rg-admin-table__cell rg-admin-users__col--location" role="columnheader">Location</div>
                            <div class="rg-admin-table__cell rg-admin-users__col--role" role="columnheader">Role</div>
                            <div class="rg-admin-table__cell" role="columnheader">Status</div>
                            <div class="rg-admin-table__cell rg-admin-users__col--trust" role="columnheader">Trust</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-users__col--posts" role="columnheader">Posts</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-users__col--post-votes" role="columnheader">Post votes</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-users__col--answers" role="columnheader">Answers</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-users__col--comments" role="columnheader">Comments</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-users__col--comment-votes" role="columnheader">Comment votes</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-users__col--reports-filed" role="columnheader">Reports filed</div>
                            <div class="rg-admin-table__cell" role="columnheader">Reports received</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">Actions</div>
                        </div>

                        @foreach ($rows as $row)
                            @include('filament.pages.users.row', ['row' => $row])
                        @endforeach
                    </div>
                </div>

                <x-admin.ui.pagination :paginator="$paginator" noun="people" note="newest first" action="goToPage" label="Users pages" />
            @else
                <x-admin.ui.empty-state icon="search-x" title="No people match">
                    Try a different search, or remove the filters.
                    @if ($filtered)
                        <x-slot:action>
                            <x-admin.ui.button size="sm" wire:click="clearFilters">Clear filters</x-admin.ui.button>
                        </x-slot:action>
                    @endif
                </x-admin.ui.empty-state>
            @endif
        </div>
    </div>

    @if ($dialog !== null)
        @include('filament.pages.users.sanction')
    @endif

    {{-- The editor, over the list: drawn afresh for each person it opens on. --}}
    @if ($editing !== '')
        <livewire:admin.user-editor :user-id="(int) $editing" :key="'user-editor-'.$editing" />
    @endif
</div>
