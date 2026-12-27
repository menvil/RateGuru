{{--
    A boost's Post step, its Post tab: the post it targets as the site shows
    it now, read only — its photo or video, title, author and when it was
    published, its up and down votes, and how many answered each option of
    each rating question, read as the post's page reads them
    (EditStudioPlan::targetRatings()). The figures are here alone: the post's
    card over the steps keeps to what it is and how many comments it shows.
    What the plan adds to them is prepared on the Votes tab, next to this one.
--}}
<x-admin.ui.card title="The post as it is now" description="What the site shows for it before anything of this plan is cast. Prepare more votes and answers on the Votes tab." data-testid="studio-boost-post">
    @if ($target['gone'])
        <x-admin.ui.empty-state icon="image" title="The post was deleted" :heading-level="3">
            There is nothing of it left to show.
        </x-admin.ui.empty-state>
    @else
        <div class="rg-admin-studio__stack">
            <figure class="rg-admin-studio__preview">
                @if ($target['video'] !== null)
                    <video src="{{ $target['video']['src'] }}" @if ($target['video']['poster'] !== null) poster="{{ $target['video']['poster'] }}" @endif controls playsinline muted preload="metadata" class="rg-admin-studio__preview-image rg-admin-studio__preview-video"></video>
                @elseif ($target['preview'] !== null)
                    <img src="{{ $target['preview'] }}" alt="The post’s photo" class="rg-admin-studio__preview-image" />
                @else
                    <x-admin.ui.icon name="image" :size="32" />
                @endif
            </figure>

            <dl class="rg-admin-detail-list">
                <div class="rg-admin-detail-row">
                    <x-admin.ui.icon name="newspaper" class="rg-admin-detail-row__icon" />
                    <dt class="rg-admin-detail-row__label">Title</dt>
                    <dd class="rg-admin-detail-row__value rg-admin-detail-row__value--wrap">{{ $target['title'] }}</dd>
                </div>
                <div class="rg-admin-detail-row">
                    <x-admin.ui.icon name="user" class="rg-admin-detail-row__icon" />
                    <dt class="rg-admin-detail-row__label">Author</dt>
                    <dd class="rg-admin-detail-row__value rg-admin-detail-row__value--wrap">{{ $target['author'] !== null ? $target['author']['name'].($target['author']['username'] !== null ? ' · @'.$target['author']['username'] : '') : 'A deleted user' }}</dd>
                </div>
                <div class="rg-admin-detail-row">
                    <x-admin.ui.icon name="calendar" class="rg-admin-detail-row__icon" />
                    <dt class="rg-admin-detail-row__label">Published</dt>
                    <dd class="rg-admin-detail-row__value rg-admin-detail-row__value--wrap">{{ $target['published'] !== null ? $target['published'].' '.$timezone : 'Not yet' }}</dd>
                </div>
                <div class="rg-admin-detail-row">
                    <x-admin.ui.icon name="thumbs-up" class="rg-admin-detail-row__icon" />
                    <dt class="rg-admin-detail-row__label">Votes</dt>
                    <dd class="rg-admin-detail-row__value"><span aria-label="{{ $target['up'] }} up, {{ $target['down'] }} down">▲ {{ $target['up'] }} ▼ {{ $target['down'] }}</span></dd>
                </div>
            </dl>

            @if ($target['ratings'] !== [])
                <ul class="rg-admin-studio__target-ratings" aria-label="Answers to its rating questions">
                    @foreach ($target['ratings'] as $rating)
                        <li>
                            <span class="rg-admin-studio__persona-name">{{ $rating['label'] }}</span>
                            <span class="rg-admin-studio__muted">· {{ $rating['total'] }} {{ $rating['total'] === 1 ? 'answer' : 'answers' }}:</span>
                            {{ implode(' · ', array_map(fn (array $option): string => $option['label'].' '.$option['count'], $rating['options'])) }}
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif
</x-admin.ui.card>
