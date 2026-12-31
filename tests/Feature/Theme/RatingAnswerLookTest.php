<?php

use App\Models\Post;
use App\Models\RatingGroup;
use App\Support\View\ButtonLook;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Blade;

/**
 * The classes a rule of rating-answers.css applies, sorted.
 *
 * @return list<string>
 */
function appliedByRatingAnswerRule(string $rule): array
{
    preg_match('/\.'.preg_quote($rule, '/').'\s*\{\s*@apply\s+([^;]+);/', (string) file_get_contents(resource_path('css/site/rating-answers.css')), $found);
    $classes = preg_split('/\s+/', trim($found[1] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
    sort($classes);

    return $classes;
}

it('draws an unanswered question\'s answers in the site\'s secondary button look, at the answer sizes', function (string $rule, string $size, array $ownRules) {
    // Written once in the site's styles for the hundred and more answers a page of the feed draws: class for class
    // ButtonLook's, but for the tap rules, which are rules of their own that the button carries beside it.
    $look = array_values(array_diff(explode(' ', ButtonLook::classes('secondary', $size)), $ownRules));
    sort($look);

    expect(appliedByRatingAnswerRule($rule))->toBe($look);
})->with([
    'a few answers' => ['rg-answer', 'answer', []],
    'many answers in one row' => ['rg-answer-compact', 'answer-compact', ['rg-tap', 'rg-tap-row']],
]);

it('gives each answer the one class of its look, and its tap rules where many share a row', function () {
    $post = Post::factory()->published()->create();
    $few = RatingGroup::factory()->create(['key' => 'few', 'sort_order' => 10]);
    $few->options()->createMany([['key' => 'a', 'label' => 'A', 'sort_order' => 10], ['key' => 'b', 'label' => 'B', 'sort_order' => 20]]);
    $many = RatingGroup::factory()->create(['key' => 'many', 'sort_order' => 20]);
    $many->options()->createMany(collect(range(1, 5))->map(fn (int $n): array => ['key' => 'm'.$n, 'label' => (string) $n, 'sort_order' => $n])->all());
    $ratingGroups = new Collection([$few->load('options'), $many->load('options')]);

    $page = livewireDom(Blade::render('<x-feed.post-card :post="$post" :rating-groups="$ratingGroups" />', compact('post', 'ratingGroups')));
    $classes = fn (string $key): array => collect($page->query("//*[@data-card-question='{$key}']//button[@value]"))
        ->map(fn (DOMElement $button): string => $button->getAttribute('class'))->unique()->values()->all();

    expect($classes('few'))->toBe(['rg-answer'])
        ->and($classes('many'))->toBe(['rg-answer-compact rg-tap rg-tap-row'])
        ->and(file_get_contents(resource_path('css/app.css')))->toContain("@import './site/rating-answers.css';");
});
