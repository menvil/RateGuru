<?php

namespace App\Queries\Studio;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Contracts\Persistence\StablePaginationBoundary;
use App\Enums\StudioSampleImportStatus;
use App\Enums\StudioSampleKind;
use App\Enums\StudioSampleStatus;
use App\Models\StudioSample;
use App\Models\StudioSampleImport;
use App\Support\Database\LikePattern;
use App\Support\StudioAi\StudioSampleLabels;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Content Studio's sample library as the generation and the library's page
 * read it (docs/architecture/studio-sample-library.md). The library is the
 * kept samples not removed from it; a pending sample — its import still
 * waiting for review — is never picked, counted or listed in it.
 *
 * - pick(): samples at random, for the generation to imitate, by kind (a
 *   request for comments takes replies too), language and any of some
 *   intents — a walk from a random point along `random_key`, wrapping
 *   around, never ORDER BY RANDOM().
 * - languages() and stats(): what the library holds, per language and per
 *   kind: the share of each label, the words of a sample and its emoji.
 * - paginate(): the page's list, searched and narrowed, 25 a page, the
 *   newest first.
 * - imports() and review(): the files given to the library, and the samples
 *   one of them waits to have reviewed.
 *
 * @phpstan-type StudioSampleStats array{total: int, median_words: int|null, p90_words: int|null, emoji_share: float, shares: array{intent: array<string, float>, about: array<string, float>, form: array<string, float>, tone: array<string, float>}}
 */
final class StudioSamplesQuery implements RawSqlPersistenceBoundary, StablePaginationBoundary
{
    public const PER_PAGE = 25;

    /** Decided imports the page still lists, besides those still open. */
    public const RECENTLY_DECIDED = 5;

    /**
     * Up to $limit samples at random from the library: of this kind — a
     * comment's request takes replies too — in this language when one is
     * given, carrying any of these intents when some are given.
     *
     * Random by `random_key`: the samples from a random point on, in key
     * order, then — when that runs short — from the start, so every sample is
     * as likely to come first and none comes twice. An intent that is not on
     * StudioSampleLabels::INTENTS matches nothing.
     *
     * @param  list<string>  $intents
     * @param  float|null  $from  where the walk starts, in [0, 1); drawn at random when not given
     * @return list<StudioSample>
     */
    public function pick(StudioSampleKind $kind, ?string $language, array $intents = [], int $limit = 10, ?float $from = null): array
    {
        $wanted = StudioSampleLabels::only('intent', $intents);

        if ($limit < 1 || ($intents !== [] && $wanted === [])) {
            return [];
        }

        $from ??= StudioSample::newRandomKey();
        $narrowed = fn (): Builder => $this->narrowed($kind->picked(), $language, $wanted);

        $picked = $narrowed()
            ->where('random_key', '>=', $from)
            ->orderBy('random_key')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        if ($picked->count() < $limit) {
            $picked = $picked->concat($narrowed()
                ->where('random_key', '<', $from)
                ->orderBy('random_key')
                ->orderBy('id')
                ->limit($limit - $picked->count())
                ->get());
        }

        return array_values($picked->all());
    }

    /**
     * How many samples the library holds in each language, the most first.
     *
     * @return array<string, int>
     */
    public function languages(): array
    {
        return $this->library()
            ->select('language')
            ->selectRaw('COUNT(*) AS samples')
            ->groupBy('language')
            ->orderByDesc('samples')
            ->orderBy('language')
            ->get()
            ->mapWithKeys(fn (StudioSample $row): array => [(string) $row->language => (int) $row->getAttribute('samples')])
            ->all();
    }

    /**
     * What the library's samples of one kind look like — of that kind alone,
     * replies apart from comments — in a language when one is given, and
     * carrying any of some intents when some are given: how many there are,
     * the median and 90th-percentile words of one (nearest rank), the share
     * with an emoji, and the share of them carrying each label value, every
     * value of every axis listed, in the order StudioSampleLabels lists them.
     *
     * @param  list<string>  $intents
     * @return StudioSampleStats
     */
    public function stats(StudioSampleKind $kind, ?string $language, array $intents = []): array
    {
        return $this->statsByKind($language, $intents, [$kind])[$kind->value];
    }

    /**
     * stats() for several kinds at once, in one read of the library.
     *
     * @param  list<string>  $intents
     * @param  list<StudioSampleKind>|null  $kinds  every kind when none are given
     * @return array<string, StudioSampleStats> keyed by the kind's value, each kind asked for
     */
    public function statsByKind(?string $language, array $intents = [], ?array $kinds = null): array
    {
        $kinds ??= StudioSampleKind::cases();
        $wanted = StudioSampleLabels::only('intent', $intents);
        $tallies = [];

        foreach ($kinds as $kind) {
            $tallies[$kind->value] = ['words' => [], 'emoji' => 0, 'labels' => array_fill_keys(array_keys(StudioSampleLabels::AXES), [])];
        }

        if ($intents === [] || $wanted !== []) {
            $this->narrowed($kinds, $language, $wanted)
                ->select(['id', 'kind', 'word_count', 'has_emoji', 'intents', 'abouts', 'forms', 'tones'])
                ->lazyById(1000, 'id')
                ->each(function (StudioSample $sample) use (&$tallies): void {
                    $tally = &$tallies[$sample->kind->value];
                    $tally['words'][] = $sample->word_count;
                    $tally['emoji'] += $sample->has_emoji ? 1 : 0;

                    foreach (StudioSampleLabels::AXES as $axis => $column) {
                        foreach (StudioSampleLabels::only($axis, $sample->getAttribute($column)) as $value) {
                            $tally['labels'][$axis][$value] = ($tally['labels'][$axis][$value] ?? 0) + 1;
                        }
                    }
                });
        }

        return array_map(fn (array $tally): array => self::summary($tally), $tallies);
    }

    /**
     * The figures the page's header shows: the samples in the library, the
     * languages they are in, and the imports waiting for review.
     *
     * @return array{samples: int, languages: int, waiting: int}
     */
    public function headerStats(): array
    {
        return [
            'samples' => $this->library()->count(),
            'languages' => $this->library()->distinct()->count('language'),
            'waiting' => StudioSampleImport::query()->where('status', StudioSampleImportStatus::Review)->count(),
        ];
    }

    /**
     * A page of the library — or, `$removed`, of the samples removed from it
     * — searched over the text, narrowed by kind (that kind alone), language
     * and intent, the newest first, each with its import's name.
     *
     * @return LengthAwarePaginator<int, StudioSample>
     */
    public function paginate(string $search, ?StudioSampleKind $kind, ?string $language, ?string $intent, bool $removed, int $page): LengthAwarePaginator
    {
        $query = StudioSample::query()->where('studio_samples.status', StudioSampleStatus::Kept);
        $removed ? $query->whereNotNull('studio_samples.excluded_at') : $query->whereNull('studio_samples.excluded_at');
        $search = trim($search);

        if ($kind !== null) {
            $query->where('studio_samples.kind', $kind);
        }

        if ($language !== null && $language !== '') {
            $query->where('studio_samples.language', $language);
        }

        if ($intent !== null && $intent !== '') {
            $query->whereJsonContains('studio_samples.intents', $intent);
        }

        if ($search !== '') {
            $query->whereRaw("LOWER(studio_samples.text) LIKE LOWER(?) ESCAPE '!'", [LikePattern::containing($search)]);
        }

        return $query
            ->with('import:id,source_name')
            // The newest first; ids are unique, so a sample keeps its place across pages.
            ->orderByDesc('studio_samples.id')
            ->paginate(self::PER_PAGE, ['studio_samples.*'], 'page', max(1, $page));
    }

    /**
     * The imports the page lists: every one still open — waiting, reading,
     * ready to review or failed — newest first, then the few decided last.
     *
     * @return Collection<int, StudioSampleImport>
     */
    public function imports(): Collection
    {
        $open = StudioSampleImport::query()
            ->whereIn('status', [StudioSampleImportStatus::Queued, StudioSampleImportStatus::Reading, StudioSampleImportStatus::Review, StudioSampleImportStatus::Failed])
            ->with('createdBy')
            ->orderByDesc('id')
            ->get();

        $decided = StudioSampleImport::query()
            ->whereIn('status', [StudioSampleImportStatus::Saved, StudioSampleImportStatus::Discarded])
            ->with('createdBy')
            ->orderByDesc('decided_at')
            ->orderByDesc('id')
            ->limit(self::RECENTLY_DECIDED)
            ->get();

        return $open->concat($decided);
    }

    /**
     * The samples an import waits to have reviewed, in the order they were
     * read, and the ids of those whose text the library already keeps — a
     * sample removed from it included.
     *
     * @return array{samples: Collection<int, StudioSample>, inLibrary: array<int, true>}
     */
    public function review(int $importId): array
    {
        $samples = StudioSample::query()
            ->where('studio_sample_import_id', $importId)
            ->where('status', StudioSampleStatus::Pending)
            ->orderBy('id')
            ->get();

        $kept = [];

        foreach ($samples->pluck('text_hash')->unique()->chunk(500) as $hashes) {
            foreach (StudioSample::query()->where('status', StudioSampleStatus::Kept)->whereIn('text_hash', $hashes->all())->pluck('text_hash') as $hash) {
                $kept[$hash] = true;
            }
        }

        $inLibrary = [];

        foreach ($samples as $sample) {
            if (isset($kept[$sample->text_hash])) {
                $inLibrary[$sample->id] = true;
            }
        }

        return ['samples' => $samples, 'inLibrary' => $inLibrary];
    }

    /** @return Builder<StudioSample> */
    private function library(): Builder
    {
        return StudioSample::query()
            ->where('status', StudioSampleStatus::Kept)
            ->whereNull('excluded_at');
    }

    /**
     * The library of these kinds, in a language when one is given, carrying
     * any of these intents when some are given.
     *
     * @param  list<StudioSampleKind>  $kinds
     * @param  list<string>  $intents
     * @return Builder<StudioSample>
     */
    private function narrowed(array $kinds, ?string $language, array $intents): Builder
    {
        $query = $this->library()->whereIn('kind', array_map(fn (StudioSampleKind $kind): string => $kind->value, $kinds));

        if ($language !== null && $language !== '') {
            $query->where('language', $language);
        }

        if ($intents !== []) {
            $query->where(function (Builder $any) use ($intents): void {
                foreach ($intents as $intent) {
                    $any->orWhereJsonContains('intents', $intent);
                }
            });
        }

        return $query;
    }

    /**
     * @param  array{words: list<int>, emoji: int, labels: array<string, array<string, int>>}  $tally
     * @return StudioSampleStats
     */
    private static function summary(array $tally): array
    {
        $words = $tally['words'];
        $total = count($words);
        sort($words);

        $shares = [];

        foreach (array_keys(StudioSampleLabels::AXES) as $axis) {
            foreach (StudioSampleLabels::of($axis) as $value) {
                $shares[$axis][$value] = $total > 0 ? round(($tally['labels'][$axis][$value] ?? 0) / $total, 4) : 0.0;
            }
        }

        /** @var array{intent: array<string, float>, about: array<string, float>, form: array<string, float>, tone: array<string, float>} $shares */
        return [
            'total' => $total,
            'median_words' => self::percentile($words, 0.5),
            'p90_words' => self::percentile($words, 0.9),
            'emoji_share' => $total > 0 ? round($tally['emoji'] / $total, 4) : 0.0,
            'shares' => $shares,
        ];
    }

    /**
     * The nearest-rank percentile of sorted values: the smallest value at
     * least that share of them do not exceed.
     *
     * @param  list<int>  $sorted
     */
    private static function percentile(array $sorted, float $share): ?int
    {
        if ($sorted === []) {
            return null;
        }

        return $sorted[max(0, (int) ceil($share * count($sorted)) - 1)];
    }
}
