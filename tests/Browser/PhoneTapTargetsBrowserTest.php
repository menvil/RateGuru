<?php

use App\Models\Comment;
use App\Models\Post;
use App\Models\PostSave;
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
            // A point under something fixed or sticky the control is not part of — the header, a notice
            // along the bottom — is that layer's, not the control's: it is not asked.
            const covered = (el, hit) => {
                for (let node = hit; node !== null && node !== document.body; node = node.parentElement) {
                    if (['fixed', 'sticky'].includes(getComputedStyle(node).position)) {
                        return ! node.contains(el);
                    }
                }

                return false;
            };
            const answers = (el, x, y) => {
                const hit = document.elementFromPoint(x, y);

                return hit !== null && (hit === el || el.contains(hit) || covered(el, hit));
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
                    // A row's control grows up and down only, so it is asked only up and down.
                    const across = el.classList.contains('rg-tap-row') ? 0 : 19;

                    for (const [dx, dy] of [[-across, -19], [across, -19], [-across, 19], [across, 19]]) {
                        if (! answers(el, x + dx, y + dy)) {
                            misses.push(`${name(el)}: misses a tap ${dx}, ${dy} from its middle`);
                        }
                    }

                    // And its own box is its own to its edges, asked at the middle of each side (its corners are
                    // rounded off): no neighbour's square reaches over it.
                    for (const [px, py] of [[box.left + 1, y], [box.right - 1, y], [x, box.top + 1], [x, box.bottom - 1]]) {
                        if (! answers(el, px, py)) {
                            misses.push(`${name(el)}: its edge at ${Math.round(px - box.left)}, ${Math.round(py - box.top)} answers for ${name(document.elementFromPoint(px, py))}`);
                        }
                    }
                }
            }

            return misses;
        })()
    JS);
}

beforeEach(function () {
    ProjectSettings::factory()->create(['feature_flags' => ['show_share_buttons' => true, 'show_comments' => true, 'show_saved_posts' => true]]);
    $this->seed(DefaultRatingConfigurationSeeder::class);
});

it('answers a tap 40 px square around each small control on a phone\'s feed, and steals none', function () {
    // Eleven answers share a phone's width, closer together than 40 px; and a post already saved.
    votableRatingQuestion(11);
    $post = Post::factory()->published()->create(['title' => 'A post to tap on']);
    $member = User::factory()->create();
    PostSave::create(['user_id' => $member->id, 'post_id' => $post->id]);
    actingAs($member);

    $page = visit(route('feed'))->resize(...MobileViewports::NARROWEST_MOBILE);
    waitForViewportSize($page, ...MobileViewports::NARROWEST_MOBILE);
    $page->assertSee('A post to tap on');

    expect($page->script('document.querySelectorAll(".rg-tap").length'))->toBeGreaterThan(4)
        ->and($page->script('document.querySelectorAll(\'[data-testid^="rating-option-"].rg-tap-row\').length'))->toBeGreaterThanOrEqual(11)
        ->and($page->script('!! document.querySelector(\'[data-testid="save-post-button"][aria-pressed="true"].rg-tap\')'))->toBeTrue()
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
