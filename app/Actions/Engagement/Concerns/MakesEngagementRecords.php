<?php

namespace App\Actions\Engagement\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What the Engagement editors' save actions share: a record made under a key
 * of its name that no other has — tried again past a key taken meanwhile by
 * another administrator — and a day of the calendar read from a form.
 */
trait MakesEngagementRecords
{
    /**
     * A record made by `$make` with a free key of the name: the name's slug, a number after it where that is taken,
     * never only digits — a record's page opens by its id too.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @param  Closure(string): TModel  $make
     * @return TModel
     */
    private static function madeWithFreeKey(string $model, string $name, string $fallback, Closure $make): Model
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                // In a savepoint of the caller's transaction: a key taken meanwhile rolls back only this try, so the next
                // can run — PostgreSQL stops a whole transaction at a failed statement otherwise.
                return DB::transaction(fn (): Model => $make(self::freeKey($model, $name, $fallback)));
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= 3) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * Short enough, with a number after it, for a fact to name the record by (EngagementSubject: 40 characters a part):
     * 36 at most, whatever goes before it — a name all digits is the record's word and the digits — and up to "-999".
     *
     * @param  class-string<Model>  $model
     */
    private static function freeKey(string $model, string $name, string $fallback): string
    {
        $base = self::cut(Str::slug($name));
        $base = $base === '' ? $fallback : (ctype_digit($base) ? self::cut("{$fallback}-{$base}") : $base);
        $key = $base;

        for ($n = 2; $model::query()->where('key', $key)->exists(); $n++) {
            $key = "{$base}-{$n}";
        }

        return $key;
    }

    /** A slug cut to 36 characters, never ending on a hyphen. */
    private static function cut(string $slug): string
    {
        return rtrim(Str::limit($slug, 36, ''), '-');
    }

    /** A day of the calendar, Y-m-d: 2026-02-31 is not one. */
    private static function day(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        [$year, $month, $day] = array_map(intval(...), explode('-', $value));

        return checkdate($month, $day, $year) ? $value : null;
    }
}
