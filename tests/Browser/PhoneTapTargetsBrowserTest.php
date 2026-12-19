<?php

use App\Models\Comment;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use Database\Seeders\DefaultRatingConfigurationSeeder;
use Tests\Browser\Support\MobileViewports;

use function Pest\Laravel\actingAs;

/*
 * On the narrowest phone a control drawn smaller than a finger (rg-tap)
 * answers a tap anywhere in a 40 px square around its middle, and no such
 * square covers another control: every control on the page still answers a
 * tap on its own middle.
 */

/**
 * The controls drawn smaller than 40 px that miss a tap within 19 px of their
 * middle, and the controls whose own middle answers for another, as
 * "testid or label: what answered" lines. Only what lies whole on screen,
 * clear of its edges, is asked: a point outside the screen answers nothing.
 */
function phoneTapMisses(mixed $page): array
{
    return $page->script(<<<'JS'
        (() => {
            const name = (el) => el.dataset.testid || el.getAttribute('aria-label') || el.textContent.trim().slice(0, 30) || el.tagName;
            const onScreen = (box) => box.left >= 20 && box.top >= 20 && box.right <= innerWidth - 20 && box.bottom <= innerHeight - 20;
            const answers = (el, x, y) => {
                const hit = document.elementFromPoint(x, y);

                return hit !== null && (hit === el || el.contains(hit));
            };
            const misses = [];

            for (const el of document.querySelectorAll('a[href], button, [role="button"]')) {
                const box = el.getBoundingClientRect();

                if (! el.checkVisibility() || box.width === 0 || ! onScreen(box)) {
                    continue;
                }

                const x = box.left + box.width / 2;
                const y = box.top + box.height / 2;

                if (! answers(el, x, y)) {
                    misses.push(`${name(el)}: its middle answers for ${name(document.elementFromPoint(x, y))}`);
                }

                if (el.classList.contains('rg-tap')) {
                    for (const [dx, dy] of [[-19, -19], [19, -19], [-19, 19], [19, 19]]) {
                        if (! answers(el, x + dx, y + dy)) {
                            misses.push(`${name(el)}: misses a tap ${dx}, ${dy} from its middle`);
                        }
                    }
                }
            }

            return misses;
        })()
    JS);
}

beforeEach(function () {
    ProjectSettings::factory()->create(['feature_flags' => ['show_share_buttons' => true, 'show_comments' => true]]);
    $this->seed(DefaultRatingConfigurationSeeder::class);
});

it('answers a tap 40 px square around each small control on a phone\'s feed, and steals none', function () {
    Post::factory()->published()->create(['title' => 'A post to tap on']);
    actingAs(User::factory()->create());

    $page = visit(route('feed'))->resize(...MobileViewports::NARROWEST_MOBILE);
    waitForViewportSize($page, ...MobileViewports::NARROWEST_MOBILE);
    $page->assertSee('A post to tap on');

    expect($page->script('document.querySelectorAll(".rg-tap").length'))->toBeGreaterThan(4)
        ->and(phoneTapMisses($page))->toBe([]);
});

it('answers a tap 40 px square around each small control on a phone\'s post page, its comments\' votes too', function () {
    $post = Post::factory()->published()->create(['title' => 'A post opened on a phone']);
    Comment::factory()->for($post, 'post')->count(2)->create();
    actingAs(User::factory()->create());

    $page = visit(route('posts.show', $post))->resize(...MobileViewports::NARROWEST_MOBILE);
    waitForViewportSize($page, ...MobileViewports::NARROWEST_MOBILE);
    $page->script('document.querySelector(\'[data-testid="comment-voting"]\')?.scrollIntoView({ block: "center" })');

    expect($page->script('document.querySelectorAll(\'[data-testid="comment-voting"] .rg-tap\').length'))->toBeGreaterThan(0)
        ->and(phoneTapMisses($page))->toBe([]);
});
