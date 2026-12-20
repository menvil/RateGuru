<?php

use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * Regional scales on the site in a real browser: a member from a scale's
 * country sees its buttons on a post card, and Sizes and units — opened by
 * the question's Change — puts the page in another country's.
 */
it('shows a card’s question in the member’s scale, and Change puts the page in another country’s', function () {
    ProjectSettings::factory()->create();
    $group = ratingQuestionWithOwnOptions(10);
    evenRegionalScale($group, ['A', 'B', 'C', 'D', 'E', 'F'], ['DE']);
    $post = Post::factory()->published()->create(['title' => 'Measured post']);
    $member = User::factory()->create(['scale_country' => 'DE']);
    actingAs($member);

    $page = visit(route('feed'))->resize(1280, 900);
    $buttons = "document.querySelectorAll('[data-testid=\"rating-voting-{$group->key}-{$post->id}\"] button[data-state=\"idle\"]').length";

    waitForScript($page, $buttons, 6);
    expect($page->script("document.querySelector('[data-testid=\"rating-option-{$post->id}-sizes\"]').textContent.replace(/\\s+/g, ' ').trim()"))
        ->toBe('Sizes and units: Germany · Change');

    $page->script("document.querySelector('[data-testid=\"rating-option-{$post->id}-sizes\"] button').click()");
    waitForScript($page, "!! document.querySelector('[data-testid=\"sizes-and-units-dialog\"] select')?.checkVisibility()");
    $page->script(<<<'JS'
        (() => {
            const select = document.querySelector('[data-testid="sizes-and-units-dialog"] select')
            select.value = 'JP'
            select.dispatchEvent(new Event('change', { bubbles: true }))
            select.closest('form').requestSubmit()
        })()
    JS);

    waitForScript($page, $buttons, 10, 15.0);

    expect($member->fresh()->scale_country)->toBe('JP');
});
