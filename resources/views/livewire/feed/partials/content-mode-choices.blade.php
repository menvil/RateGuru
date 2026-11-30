{{-- The three modes as menu items: in the header's menu ($surface 'choice'), or its sheet on a phone ('sheet-choice'). --}}
@foreach ($modes as $option)
    <button
        type="button"
        role="menuitemradio"
        aria-checked="{{ $current === $option ? 'true' : 'false' }}"
        wire:key="content-mode-{{ $surface }}-{{ $option->value }}"
        wire:click="setContentMode('{{ $option->value }}')"
        x-on:click="open = false"
        data-testid="content-mode-{{ $surface }}-{{ $option->value }}"
        @class([
            'flex w-full cursor-pointer items-center justify-between rounded-rgSm text-start transition-colors',
            'px-3 py-3 text-sm' => $surface === 'sheet-choice',
            'px-2 py-1.5 text-xs' => $surface !== 'sheet-choice',
            'bg-rg-card2 font-semibold text-rg-text' => $current === $option,
            'text-rg-text2 hover:bg-rg-card2 hover:text-rg-text' => $current !== $option,
        ])
    >
        <span>{{ $label($option) }}</span>
        @if ($current === $option)
            <x-ui.icon name="check" class="size-3.5" />
        @endif
    </button>
@endforeach
