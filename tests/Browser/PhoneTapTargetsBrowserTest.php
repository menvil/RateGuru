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
 * The small controls named — by what they are, not by the class that should
 * make them big enough — that miss a tap within 19 px of their middle (a
 * row's control, up and down only), any of them not found on screen, and the
 * controls whose own middle or edge answers for another, as "testid or
 * label: what answered" lines. Only what lies whole on screen, clear of its
 * edges, is asked: a point outside the screen answers nothing.
 *
 * @param  list<string>  $square  selectors of controls that answer a 40 px square
 * @param  list<string>  $row  selectors of controls in a row, that answer 40 px up and down
 */
function phoneTapMisses(mixed $page, array $square, array $row = []): array
{
    $named = json_encode(['square' => $square, 'row' => $row], JSON_THROW_ON_ERROR);

    return $page->script(<<<JS
        ((named) => {
            const name = (el) => el.dataset.testid || el.getAttribute('aria-label') || el.textContent.trim().slice(0, 30) || el.tagName;
            // Whole on screen, and so is the 40 px square around its middle.
            const onScreen = (box) => {
                const x = box.left + box.width / 2;
                const y = box.top + box.height / 2;

                return box.left >= 0 && box.top >= 0 && box.right <= innerWidth && box.bottom <= innerHeight
                    && x - 20 >= 0 && y - 20 >= 0 && x + 20 <= innerWidth && y + 20 <= innerHeight;
            };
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
                    misses.push(`\${name(el)}: its middle answers for \${name(document.elementFromPoint(x, y))}`);
                }

                const inRow = named.row.some((selector) => el.matches(selector));

                if (inRow || named.square.some((selector) => el.matches(selector))) {
                    // A row's control grows up and down only, so it is asked only up and down.
                    const across = inRow ? 0 : 19;

                    for (const [dx, dy] of [[-across, -19], [across, -19], [-across, 19], [across, 19]]) {
                        if (! answers(el, x + dx, y + dy)) {
                            misses.push(`\${name(el)}: misses a tap \${dx}, \${dy} from its middle`);
                        }
                    }

                    // And its own box is its own to its edges, asked at the middle of each side (its corners are
                    // rounded off): no neighbour's square reaches over it.
                    for (const [px, py] of [[box.left + 1, y], [box.right - 1, y], [x, box.top + 1], [x, box.bottom - 1]]) {
                        if (! answers(el, px, py)) {
                            misses.push(`\${name(el)}: its edge at \${Math.round(px - box.left)}, \${Math.round(py - box.top)} answers for \${name(document.elementFromPoint(px, py))}`);
                        }
                    }
                }
            }

            // A control named and not on screen would make the check prove nothing.
            for (const selector of [...named.square, ...named.row]) {
                if (! [...document.querySelectorAll(selector)].some((el) => el.checkVisibility() && onScreen(el.getBoundingClientRect()))) {
                    misses.push(`no control on screen is \${selector}`);
                }
            }

            return misses;
        })({$named})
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

    expect(phoneTapMisses($page, [
        '[data-testid="mobile-nav-trigger"]',
        '[data-testid="mobile-search-trigger"]',
        '[data-testid="header-user-menu-trigger"]',
        '[data-testid^="post-upvote-button-"]',
        '[data-testid^="post-downvote-button-"]',
        '[data-testid="post-card-share"]',
        '[data-testid="save-post-button"][aria-pressed="true"]',
    ], row: ['button[data-testid^="rating-option-"]']))->toBe([])
        ->and($page->script('document.querySelectorAll(\'button[data-testid^="rating-option-"]\').length'))->toBeGreaterThanOrEqual(11);
});

it('answers a tap 40 px square around each small control on a phone\'s post page, its comments\' votes too', function () {
    $post = Post::factory()->published()->create(['title' => 'A post opened on a phone']);
    Comment::factory()->for($post, 'post')->count(2)->create();
    actingAs(User::factory()->create());

    $page = visit(route('posts.show', $post))->resize(...MobileViewports::NARROWEST_MOBILE);
    waitForViewportSize($page, ...MobileViewports::NARROWEST_MOBILE);
    $page->script('document.querySelector(\'[data-testid="comment-voting"]\')?.scrollIntoView({ block: "center" })');

    expect(phoneTapMisses($page, ['[data-testid="comment-voting"] button']))->toBe([]);
});
