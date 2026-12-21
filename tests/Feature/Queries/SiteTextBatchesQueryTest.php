<?php

use App\Enums\SiteTextSuggestionStatus;
use App\Models\SiteTextBatch;
use App\Models\SiteTextSuggestion;
use App\Queries\Translations\SiteTextBatchesQuery;

/**
 * The Suggestions page's Batches tab: newest first, a page at a time, each
 * batch with its accepted changes, narrowed to a language's when one is named.
 */
it('keeps batches made at the same moment in their place across pages', function () {
    $batches = SiteTextBatch::factory()->count(SiteTextBatchesQuery::PER_PAGE + 5)->create(['created_at' => now()->subHour()->startOfSecond()]);
    $expected = $batches->pluck('id')->sortDesc()->values()->all();

    $first = app(SiteTextBatchesQuery::class)->paginate('', 1)->pluck('id')->all();
    $second = app(SiteTextBatchesQuery::class)->paginate('', 2)->pluck('id')->all();

    expect($first)->toHaveCount(SiteTextBatchesQuery::PER_PAGE)
        ->and(array_intersect($first, $second))->toBe([])
        ->and([...$first, ...$second])->toBe($expected);
});

it('narrows to the batches holding a language\'s changes, and brings each batch\'s accepted changes along', function () {
    $bg = SiteTextBatch::factory()->create();
    $uk = SiteTextBatch::factory()->create();
    SiteTextSuggestion::factory()->create(['status' => SiteTextSuggestionStatus::Accepted, 'accepted' => 'Актуални', 'batch_id' => $bg->id]);
    SiteTextSuggestion::factory()->create(['status' => SiteTextSuggestionStatus::Accepted, 'accepted' => 'x', 'locale' => 'uk', 'batch_id' => $uk->id]);

    $page = app(SiteTextBatchesQuery::class)->paginate('bg', 1);

    expect($page->pluck('id')->all())->toBe([$bg->id])
        ->and($page->first()->suggestions->pluck('locale')->all())->toBe(['bg'])
        ->and(app(SiteTextBatchesQuery::class)->count())->toBe(2)
        ->and(app(SiteTextBatchesQuery::class)->count('uk'))->toBe(1);
});
