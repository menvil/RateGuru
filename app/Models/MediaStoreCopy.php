<?php

namespace App\Models;

use App\Enums\MediaStoreProvider;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A copying of the site's media from one store to another (CopyMediaToStoreJob),
 * for the administrator who asked for it to see how far it is.
 *
 * @property int $id
 * @property MediaStoreProvider $source
 * @property MediaStoreProvider $target
 * @property int|null $files how many files the rows named when it began; null until it has counted them
 * @property int $copied
 * @property int $failed
 * @property string|null $problem
 * @property int|null $requested_by_user_id
 * @property CarbonImmutable $worked_at
 * @property CarbonImmutable|null $finished_at
 */
class MediaStoreCopy extends Model
{
    /** A stretch of work is two minutes and waits for its turn behind videos: silent for this long, it is not coming back. */
    public const int SILENT_MINUTES = 60;

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'source' => MediaStoreProvider::class,
            'target' => MediaStoreProvider::class,
            'files' => 'integer',
            'copied' => 'integer',
            'failed' => 'integer',
            'worked_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    public function isGoing(): bool
    {
        return $this->finished_at === null && $this->worked_at->gt(now()->subMinutes(self::SILENT_MINUTES));
    }

    /** The last one to this store, going or not. */
    public static function latestTo(MediaStoreProvider $target): ?self
    {
        return self::query()->where('target', $target)->latest('id')->first();
    }
}
