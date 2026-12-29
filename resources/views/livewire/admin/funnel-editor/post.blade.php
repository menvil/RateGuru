{{-- A post picked in the funnel editor, with the × that takes it off; or, with none, the search that finds one by its title, author or ID, where Enter saves nothing. --}}
<div class="rg-admin-funnel-editor__post" wire:key="funnel-post-{{ $for }}">
    @if ($post['picked'] !== null)
        <span class="rg-admin-funnel-editor__picked">
            <span class="rg-admin-funnel-editor__picked-name" title="{{ $post['picked'] }}">{{ $post['picked'] }}</span>
            <button type="button" class="rg-admin-funnel-editor__unpick" aria-label="{{ $label }}: any post again" wire:click="pickPost('{{ $for }}')"><x-admin.ui.icon name="x" :size="12" /></button>
        </span>
    @else
        <x-admin.ui.text-field hide-label :label="$label" :id="'rg-admin-funnel-post-'.$for" icon="search" placeholder="Any post · title, author or #ID" autocomplete="off" maxlength="120" :value="$post['search']" wire:model.live.debounce.400ms="searches.{{ $for }}" x-on:keydown.enter.prevent="" />
        @if ($post['found'] !== null)
            <ul class="rg-admin-funnel-editor__found" aria-label="Posts found">
                @forelse ($post['found'] as $postId => $title)
                    <li><button type="button" wire:click="pickPost('{{ $for }}', {{ $postId }})">{{ $title }}</button></li>
                @empty
                    <li class="rg-admin-hint">No published post matches.</li>
                @endforelse
            </ul>
        @endif
    @endif
</div>
