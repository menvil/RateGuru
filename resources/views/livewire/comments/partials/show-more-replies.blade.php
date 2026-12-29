{{-- The rest of one thread, asked for by the thread itself (CommentsSection::showAllReplies()), through the
     section's script (rgCommentsSection's showRestOfThread(), resources/js/comment-threads.js), which puts the
     replies the answer brings into the thread's list and hands the focus to the first of them. Keyed by its thread, so
     drawing the section again moves or removes this button rather than another thread's. --}}
<button
    type="button"
    wire:key="show-more-replies-{{ $thread->id }}"
    x-on:click="showRestOfThread({{ $thread->id }}, $el)"
    wire:loading.attr="disabled"
    wire:target="showAllReplies({{ $thread->id }})"
    data-testid="show-more-replies"
    class="flex cursor-pointer items-center gap-1 bg-transparent p-0 text-[12.5px] font-semibold text-rg-text2 transition hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent disabled:cursor-not-allowed disabled:opacity-60"
>
    <x-ui.icon name="chevron-down" class="size-3.5" />
    {{ trans_choice('ui.comments.show_more_replies', $count, ['count' => \App\Support\Locale\LocalNumber::format($count)]) }}
</button>
