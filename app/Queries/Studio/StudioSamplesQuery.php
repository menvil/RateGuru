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
use App\Support\StudioAi\StudioSampleLibraryCache;
use App\Support\StudioAi\StudioSlotProfile;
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
 *   intents, or only those a photo not known to show verified adults may
 *   show — uniformly among the ids of the samples that match, or, past
 *   PICK_WHOLE_SET of them, one sample a time from random points along
 *   `random_key`; never ORDER BY RANDOM().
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

    /** The most matching samples pick() reads the ids of to choose among them. */
    public const PICK_WHOLE_SET = 20000;

    /** Random points pick() tries, a sample asked for, past PICK_WHOLE_SET. */
    private const PICK_TRIES = 4;

    /**
     * @param  int  $pickWholeSet  the most matching samples pick() chooses among by their ids
     */
    public function __construct(private readonly int $pickWholeSet = self::PICK_WHOLE_SET) {}

    /**
     * Up to $limit different samples at random from the library: of this
     * kind — a comment's request takes replies too — in this language when
     * one is given, carrying any of these intents when some are given. An
     * intent that is not on StudioSampleLabels::INTENTS matches nothing.
     * `$neutralOnly` leaves out, before anything is drawn, every sample only
     * a photo of verified adults may be written on — horny or a proposal, or
     * about her body (StudioSlotProfile::labelsNeedVerifiedAdults()) — so
     * the draw is among the others alone, as uniform as any.
     *
     * Up to PICK_WHOLE_SET matching samples, their ids are read and $limit of
     * them drawn uniformly, every sample as likely as any other. Past that,
     * each sample is the first at or after a fresh random point on
     * `random_key` (wrapping around), drawn again for one picked already, a
     * few times a sample at most: with that many samples their keys are close
     * to evenly spread, so none is much likelier than another, and fewer than
     * $limit may come back. Never ORDER BY RANDOM().
     *
     * @param  list<string>  $intents
     * @return list<StudioSample>
     */
    public function pick(StudioSampleKind $kind, ?string $language, array $intents = [], int $limit = 10, bool $neutralOnly = false): array
    {
        $wanted = StudioSampleLabels::only('intent', $intents);

        if ($limit < 1 || ($intents !== [] && $wanted === [])) {
            return [];
        }

        $narrowed = fn (): Builder => $this->narrowed($kind->picked(), $language, $wanted, neutralOnly: $neutralOnly);
        $matching = $narrowed()->count();

        if ($matching === 0) {
            return [];
        }

        if ($matching <= $this->pickWholeSet) {
            $ids = $narrowed()->pluck('id')->all();
            $chosen = [];

            // A partial Fisher–Yates shuffle: the first $limit places drawn uniformly.
            for ($place = 0, $last = count($ids) - 1; $place < min($limit, count($ids)); $place++) {
                $swap = random_int($place, $last);
                [$ids[$place], $ids[$swap]] = [$ids[$swap], $ids[$place]];
                $chosen[] = (int) $ids[$place];
            }

            $samples = StudioSample::query()->whereKey($chosen)->get()->keyBy('id');

            return array_values(array_filter(array_map(fn (int $id): ?StudioSample => $samples->get($id), $chosen)));
        }

        $picked = [];

        for ($try = 0; count($picked) < $limit && $try < $limit * self::PICK_TRIES; $try++) {
            $from = StudioSample::newRandomKey();
            $sample = $narrowed()->where('random_key', '>=', $from)->orderBy('random_key')->orderBy('id')->first()
                ?? $narrowed()->orderBy('random_key')->orderBy('id')->first();

            if ($sample !== null) {
                $picked[$sample->id] ??= $sample;
            }
        }

        return array_values($picked);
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
     * stats() for several kinds at once, in one read — of the library, or of
     * the samples the page's table shows: those whose text matches a search,
     * or, `$removed`, those removed from the library.
     *
     * @param  list<string>  $intents
     * @param  list<StudioSampleKind>|null  $kinds  every kind when none are given
     * @return array<string, StudioSampleStats> keyed by the kind's value, each kind asked for
     */
    public function statsByKind(?string $language, array $intents = [], ?array $kinds = null, string $search = '', bool $removed = false): array
    {
        $kinds ??= StudioSampleKind::cases();
        $wanted = StudioSampleLabels::only('intent', $intents);
        $tallies = [];

        foreach ($kinds as $kind) {
            $tallies[$kind->value] = ['words' => [], 'emoji' => 0, 'labels' => array_fill_keys(array_keys(StudioSampleLabels::AXES), [])];
        }

        if ($intents === [] || $wanted !== []) {
            $this->searched($this->narrowed($kinds, $language, $wanted, $removed), $search)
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
     * statsByKind() as the library's page reads it: kept for a minute for the
     * same filters, and read again once the library changes
     * (StudioSampleLibraryCache) — not on every one of the page's requests.
     *
     * @param  list<string>  $intents
     * @param  list<StudioSampleKind>|null  $kinds
     * @return array<string, StudioSampleStats>
     */
    public function cachedStatsByKind(?string $language, array $intents = [], ?array $kinds = null, string $search = '', bool $removed = false): array
    {
        $key = [$language, $intents, $kinds !== null ? array_map(fn (StudioSampleKind $kind): string => $kind->value, $kinds) : null, trim($search), $removed];

        return StudioSampleLibraryCache::remember('stats', $key, fn (): array => $this->statsByKind($language, $intents, $kinds, $search, $removed));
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
        $query = $this->searched($this->kept($removed), $search);

        if ($kind !== null) {
            $query->where('studio_samples.kind', $kind);
        }

        if ($language !== null && $language !== '') {
            $query->where('studio_samples.language', $language);
        }

        if ($intent !== null && $intent !== '') {
            $query->whereJsonContains('studio_samples.intents', $intent);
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
        return $this->kept(false);
    }

    /**
     * The kept samples: in the library, or those removed from it.
     *
     * @return Builder<StudioSample>
     */
    private function kept(bool $removed): Builder
    {
        $query = StudioSample::query()->where('studio_samples.status', StudioSampleStatus::Kept);

        return $removed ? $query->whereNotNull('studio_samples.excluded_at') : $query->whereNull('studio_samples.excluded_at');
    }

    /**
     * Those whose text holds the search, literally, whatever its case.
     *
     * @param  Builder<StudioSample>  $query
     * @return Builder<StudioSample>
     */
    private function searched(Builder $query, string $search): Builder
    {
        $search = trim($search);

        return $search === ''
            ? $query
            : $query->whereRaw("LOWER(studio_samples.text) LIKE LOWER(?) ESCAPE '!'", [LikePattern::containing($search)]);
    }

    /**
     * The library — or the samples removed from it — of these kinds, in a
     * language when one is given, carrying any of these intents when some
     * are given; with `$neutralOnly`, none carrying an intent or an about
     * that needs a photo of verified adults (StudioSlotProfile's
     * SEXUAL_INTENTS and BODY, the labels labelsNeedVerifiedAdults() reads).
     *
     * @param  list<StudioSampleKind>  $kinds
     * @param  list<string>  $intents
     * @return Builder<StudioSample>
     */
    private function narrowed(array $kinds, ?string $language, array $intents, bool $removed = false, bool $neutralOnly = false): Builder
    {
        $query = $this->kept($removed)->whereIn('kind', array_map(fn (StudioSampleKind $kind): string => $kind->value, $kinds));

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

        if ($neutralOnly) {
            foreach (StudioSlotProfile::SEXUAL_INTENTS as $intent) {
                $query->whereJsonDoesntContain('intents', $intent);
            }

            foreach (StudioSlotProfile::BODY as $about) {
                $query->whereJsonDoesntContain('abouts', $about);
            }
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
