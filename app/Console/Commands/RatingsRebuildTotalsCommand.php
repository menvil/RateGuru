<?php

namespace App\Console\Commands;

use App\Actions\Rating\ReconcilePostRatingTotalsAction;
use App\Models\Post;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Every post's rating answers counted again from its votes and compared with
 * the stored totals the cards read (post_rating_totals,
 * docs/rating/configurable-voting.md, "Stored totals"): the totals that
 * differ are written again, or with --check only reported. Run nightly, a
 * check that no answer was missed — those the release still serving took
 * while a deploy filled the totals among them; a difference found is logged.
 */
final class RatingsRebuildTotalsCommand extends Command
{
    /** How many posts are compared at once. */
    private const int CHUNK = 500;

    /** How many differing posts the output and the log name. */
    private const int NAMED = 50;

    protected $signature = 'ratings:rebuild-totals
        {--check : Only report the posts whose stored totals differ from their votes, writing nothing}
        {--post-id= : One post only}';

    protected $description = 'Count every post\'s rating answers again from its votes, writing again the stored totals that differ.';

    public function handle(ReconcilePostRatingTotalsAction $reconcile): int
    {
        $repair = ! (bool) $this->option('check');
        $postId = $this->option('post-id');
        $posts = Post::withTrashed()->select('id');

        // Given at all — blank included — the run is for one post: never every post because the value was empty.
        if ($postId !== null) {
            // A post's id, as written: "123abc" is no post, never post 123, and checking nothing is no pass.
            if (preg_match('/^[1-9][0-9]{0,17}$/', (string) $postId) !== 1) {
                $this->error('--post-id takes a post\'s id.');

                return self::FAILURE;
            }

            $posts->whereKey((int) $postId);
        }

        $checked = 0;
        $differing = [];

        $posts->chunkById(self::CHUNK, function ($chunk) use ($reconcile, $repair, &$checked, &$differing): void {
            $ids = array_map(intval(...), $chunk->modelKeys());
            $checked += count($ids);
            array_push($differing, ...$reconcile->handle($ids, $repair));
        });

        if ($postId !== null && $checked === 0) {
            $this->error("No post {$postId}: nothing was checked.");

            return self::FAILURE;
        }

        if ($differing === []) {
            $this->info("The rating totals of {$checked} ".($checked === 1 ? 'post match its' : 'posts match their').' votes.');

            return self::SUCCESS;
        }

        $count = count($differing);
        $named = array_slice($differing, 0, self::NAMED);
        $list = implode(', ', $named).($count > self::NAMED ? ', …' : '');

        Log::warning('Stored rating totals differed from their votes.', [
            'posts' => $count,
            'post_ids' => $named,
            'rewritten' => $repair,
        ]);

        if (! $repair) {
            $this->error("The rating totals of {$count} of {$checked} posts differ from their votes: {$list}.");

            return self::FAILURE;
        }

        $this->warn("Wrote again the rating totals of {$count} of {$checked} posts, which differed from their votes: {$list}.");

        return self::SUCCESS;
    }
}
