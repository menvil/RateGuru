<?php

namespace App\Models;

use App\Enums\GameSetRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A content set a published version froze, and as what (GameSetRole); for a
 * rival's set, the rival's place on the ladder, 0 the first. Written by
 * PublishGameVersionAction alone, with the version.
 *
 * @property int $id
 * @property int $version_id
 * @property int $content_set_id
 * @property GameSetRole $role
 * @property int|null $rung
 */
class GameVersionContentSet extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'version_id' => 'integer',
            'content_set_id' => 'integer',
            'role' => GameSetRole::class,
            'rung' => 'integer',
        ];
    }

    /** @return BelongsTo<GameVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(GameVersion::class, 'version_id');
    }

    /** @return BelongsTo<GameContentSet, $this> */
    public function contentSet(): BelongsTo
    {
        return $this->belongsTo(GameContentSet::class, 'content_set_id');
    }
}
