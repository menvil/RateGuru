<?php

namespace App\Console\Commands;

use App\Enums\MediaStatus;
use App\Enums\StudioThreadMood;
use App\Models\StudioPlan;
use App\Models\User;
use App\Support\Studio\StudioDiscussionValidationRules;
use App\Support\StudioAi\StudioGenerationDryRun;
use App\Support\StudioAi\StudioGenerationMeasurement;
use App\Support\StudioAi\StudioGenerationSample;
use App\Support\StudioAi\StudioLanguage;
use App\Support\StudioAi\StudioPostWriter;
use App\Support\StudioAi\StudioThreadWriter;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Measures Content Studio's generation on existing plans, for whoever tunes
 * its instructions, weights or slots (docs/architecture/studio-plans.md,
 * "Measuring the generation"): for each plan whose media is ready, the
 * post's request and then the thread for its first title — the same
 * providers, planners and checks Generate post uses — written and printed,
 * never kept: nothing is written to the database. Each post is held against
 * what the site already says and, in front of it, what the run wrote before
 * — the title each post would keep and its thread's comments — as the site
 * would hold them once kept. Then the totals: how many
 * titles and comments share a run of three words with another post's, the
 * commonest openings, ratings and flagged comments a thread, refusals and
 * failures, and latency, tokens and a rough cost of each step.
 *
 * Every plan is one paid request for the post and one or two for its thread
 * — the second for the comments the checks turned down — sent now; a step
 * that fails sends fewer. Nothing is sent while Content
 * Studio AI is not configured.
 */
final class StudioGenerationMeasureCommand extends Command
{
    /** The most plans one run writes for. */
    public const MOST_PLANS = 100;

    protected $signature = 'studio:generation:measure
        {--plans= : The plans to write for, by id, comma separated}
        {--latest= : Or the latest N plans whose media is ready}
        {--comments= : Comments a thread (the Discussion step\'s default unless given)}
        {--mood= : Pin the threads\' mood: admiring, horny, playful or mixed (drawn for each thread unless given)}';

    protected $description = 'Write Content Studio posts and threads for existing plans without saving anything, and print how varied they are.';

    public function handle(StudioPostWriter $postWriter, StudioThreadWriter $threadWriter, StudioGenerationDryRun $dryRun): int
    {
        if (! $postWriter->isConfigured() || ! $threadWriter->isConfigured()) {
            $this->error('Content Studio AI is not configured: set CONTENT_STUDIO_OPENAI_ENABLED and CONTENT_STUDIO_OPENAI_API_KEY. Nothing was sent.');

            return self::FAILURE;
        }

        $options = $this->asked($threadWriter);

        if ($options === null) {
            return self::INVALID;
        }

        [$plans, $comments, $mood] = $options;

        if ($plans->isEmpty()) {
            $this->warn('No plan with ready media to write for. Nothing was sent.');

            return self::SUCCESS;
        }

        $this->info('Content Studio generation, measured without saving anything');
        $this->line('Post model: '.config('content_studio.post_generation.model').' · Thread model: '.config('content_studio.discussion_generation.model'));
        $this->line('Plans: '.$plans->map(fn (StudioPlan $plan): string => '#'.$plan->id)->implode(', ').' · '.$comments.' comments a thread · mood: '.($mood->value ?? 'drawn for each thread'));
        $this->line('Each plan is one paid request to OpenAI for the post, and one or two for its thread; a step that fails sends fewer.');

        $samples = [];

        // What the run wrote so far, newest first: held against the posts written after it, as the site would hold it once kept.
        $writtenTitles = [];
        $writtenComments = [];

        foreach ($plans as $plan) {
            $samples[] = $sample = $dryRun->run($plan, $comments, $mood, $writtenTitles, $writtenComments);
            $this->printSample($sample);

            // The title a post would keep — the first, its thread's — and every comment of its thread.
            $writtenTitles = [...array_slice($sample->titles, 0, 1), ...$writtenTitles];
            $writtenComments = [...array_reverse($sample->commentTexts()), ...$writtenComments];
        }

        $this->printTotals(new StudioGenerationMeasurement($samples), $samples);

        return self::SUCCESS;
    }

    /**
     * The plans, the comments a thread and the mood the options ask for;
     * none, said, when they ask for nothing that can be run.
     *
     * @return array{0: Collection<int, StudioPlan>, 1: int, 2: StudioThreadMood|null}|null
     */
    private function asked(StudioThreadWriter $threadWriter): ?array
    {
        $ids = $this->option('plans');
        $latest = $this->option('latest');

        if (($ids === null) === ($latest === null)) {
            $this->error('Name the plans with --plans=1,2,3, or take the latest ones with --latest=N.');

            return null;
        }

        $mostComments = min($threadWriter->maxNodes(), StudioDiscussionValidationRules::MOST_NODES);
        $comments = $this->option('comments') ?? config('content_studio.discussion_generation.default_comments');
        $mood = $this->option('mood');

        if (filter_var($comments, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $mostComments]]) === false) {
            $this->error("Ask for 1 to {$mostComments} comments a thread.");

            return null;
        }

        if ($mood !== null && StudioThreadMood::tryFrom((string) $mood) === null) {
            $this->error('Pin one of the moods: '.implode(', ', array_map(fn (StudioThreadMood $case): string => $case->value, StudioThreadMood::cases())).'.');

            return null;
        }

        $ready = fn (): Builder => StudioPlan::query()
            ->whereNotNull('image_asset_id')
            ->whereHas('imageAsset', fn (Builder $query) => $query->where('status', MediaStatus::Ready));

        if ($latest !== null) {
            if (filter_var($latest, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MOST_PLANS]]) === false) {
                $this->error('Take 1 to '.self::MOST_PLANS.' of the latest plans.');

                return null;
            }

            return [$ready()->orderByDesc('created_at')->orderByDesc('id')->limit((int) $latest)->get(), (int) $comments, StudioThreadMood::tryFrom((string) $mood)];
        }

        $given = array_values(array_filter(array_map('trim', explode(',', (string) $ids)), fn (string $id): bool => $id !== ''));

        if ($given === [] || array_filter($given, fn (string $id): bool => ! ctype_digit($id) || strlen(ltrim($id, '0')) > 18) !== []) {
            $this->error('Name 1 to '.self::MOST_PLANS.' plans by id, comma separated: --plans=1,2,3.');

            return null;
        }

        // As numbers, each once: 7 and 07 are one plan, written for once.
        $wanted = array_values(array_unique(array_map('intval', $given)));

        if (count($wanted) > self::MOST_PLANS) {
            $this->error('Name 1 to '.self::MOST_PLANS.' plans by id, comma separated: --plans=1,2,3.');

            return null;
        }

        $found = $ready()->whereKey($wanted)->get()->keyBy('id');

        foreach ($wanted as $id) {
            if (! $found->has($id)) {
                $this->warn("Skipped #{$id}: no such plan, or its media is not ready.");
            }
        }

        $plans = collect($wanted)->map(fn (int $id): ?StudioPlan => $found->get($id))->filter()->values();

        return [$plans, (int) $comments, StudioThreadMood::tryFrom((string) $mood)];
    }

    private function printSample(StudioGenerationSample $sample): void
    {
        $this->newLine();
        $this->info("#{$sample->planId} · ".StudioLanguage::name($sample->language));

        if ($sample->postError !== null) {
            $this->warn("  The post wasn't written: {$sample->postError}");

            return;
        }

        $this->line('  Titles:');

        foreach ($sample->titles as $index => $title) {
            $this->line('    '.($index + 1).'. '.$title);
        }

        $this->line($sample->descriptions === [] ? '  Descriptions: none' : '  Descriptions:');

        foreach ($sample->descriptions as $description) {
            $this->line('    - '.$description);
        }

        if ($sample->threadError !== null) {
            $this->warn("  The thread wasn't written: {$sample->threadError}");

            return;
        }

        $names = User::query()->whereKey(array_column($sample->comments, 'persona_user_id'))->pluck('username', 'id');

        $this->line("  Thread for \"{$sample->titles[0]}\" — mood {$sample->mood}, ".count($sample->comments).' comments, '.$sample->ratings().' rating(s), '.$sample->flagged().' flagged:');

        foreach ($sample->comments as $comment) {
            $this->line(sprintf(
                '    %s%-4s @%s [%s]%s %s',
                $comment['reply_to'] !== null ? '  ↳ ' : '',
                $comment['key'],
                (string) ($names[$comment['persona_user_id']] ?? $comment['persona_user_id']),
                $comment['language'],
                $comment['flagged'] ? ' (flagged)' : '',
                $comment['text'],
            ));
        }
    }

    /** @param  list<StudioGenerationSample>  $samples */
    private function printTotals(StudioGenerationMeasurement $measurement, array $samples): void
    {
        $this->newLine();
        $this->info('Totals');

        $share = function (string $kind) use ($measurement): string {
            ['shared' => $shared, 'total' => $total] = $measurement->sharedWithOtherPosts($kind);

            return "{$shared} of {$total}".($total > 0 ? ' ('.round(100 * $shared / $total).'%)' : '');
        };

        $this->table(['Measure', 'Value'], [
            ['Titles sharing three words in a row with another post\'s', $share('titles')],
            ['Comments sharing three words in a row with another post\'s', $share('comments')],
            ['Ratings a thread', implode(', ', array_map(fn (StudioGenerationSample $sample): string => "#{$sample->planId}: {$sample->ratings()}", $samples))],
            ['Flagged comments a thread', implode(', ', array_map(fn (StudioGenerationSample $sample): string => "#{$sample->planId}: {$sample->flagged()}", $samples))],
            ['Flagged comments in all', (string) array_sum(array_map(fn (StudioGenerationSample $sample): int => $sample->flagged(), $samples))],
            ['Refusals', (string) $measurement->refusals()],
        ]);

        foreach (['titles' => 'Titles open with', 'comments' => 'Comments open with'] as $kind => $label) {
            $openings = $measurement->openings($kind);
            $this->line($label.': '.($openings === [] ? 'nothing yet' : implode(', ', array_map(fn (string $word, int $count): string => "{$word} ×{$count}", array_keys($openings), $openings))));
        }

        $failures = $measurement->failures();
        $this->line('Failures: '.($failures === [] ? 'none' : implode(', ', array_map(fn (string $failure, int $count): string => "{$failure} ×{$count}", array_keys($failures), $failures))));

        $this->table(['Step', 'Requests', 'Latency', 'Average a request', 'Input tokens', 'Output tokens', 'Rough cost'], array_map(function (string $step) use ($measurement): array {
            $figures = $measurement->step($step);

            return [
                $step === 'post' ? 'Post (with the media)' : 'Thread',
                $figures['calls'],
                round($figures['latency_ms'] / 1000, 1).' s',
                round($figures['average_ms'] / 1000, 1).' s',
                // A total of the calls that reported their tokens, said to be one when some did not.
                $figures['input_tokens'].($figures['unreported'] > 0 ? " ({$figures['unreported']} reported none)" : ''),
                $figures['output_tokens'].($figures['unreported'] > 0 ? " ({$figures['unreported']} reported none)" : ''),
                $figures['cost'] !== null ? '$'.$figures['cost'] : 'unknown (content_studio.pricing)',
            ];
        }, ['post', 'thread']));
    }
}
