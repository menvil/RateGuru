{{-- A thread's replies, inside its list (`comment-replies-{id}`): drawn with the section, and alone by
     CommentsSection::showAllReplies(), whose answer the section's script (rgCommentsSection,
     resources/js/comment-threads.js) puts into that list. One partial for both, so the replies a thread shows whole
     are the same markup however they came, and the section drawn again later finds them as it would have drawn them.

     $section is the CommentsSection drawing them: the viewer's votes and what the viewer may do with each reply. --}}
@php
    $repliesNotShown = $section->repliesNotShown($thread);
    $showMoreBefore = $repliesNotShown > 0 ? $section->showMoreRepliesBefore($thread) : null;
@endphp
@foreach($thread->replies as $reply)
    @if($showMoreBefore === $reply->id)
        @include('livewire.comments.partials.show-more-replies', ['thread' => $thread, 'count' => $repliesNotShown])
    @endif

    <x-comments.comment-item
        :comment="$reply"
        :voting-state="$section->votingStateFor($reply)"
        :can-delete="$section->canDeleteComment($reply)"
        :can-hide="$section->userCanHideComments()"
        wire:key="comment-reply-{{ $reply->id }}"
    />
@endforeach

@if($repliesNotShown > 0 && $showMoreBefore === null)
    @include('livewire.comments.partials.show-more-replies', ['thread' => $thread, 'count' => $repliesNotShown])
@endif
