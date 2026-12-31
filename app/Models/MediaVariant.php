<?php

namespace App\Models;

use App\Enums\MediaVariantName;
use Database\Factories\MediaVariantFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * A derived file produced from a MediaAsset — a responsive feed/detail size
 * (post images) or a square thumbnail (avatars). See docs/architecture/media.md.
 *
 * @property MediaVariantName|null $name null for a name this code does not know
 * @property int|null $duration_ms
 */
class MediaVariant extends Model
{
    /** @use HasFactory<MediaVariantFactory> */
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'byte_size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'duration_ms' => 'integer',
            'metadata' => 'array',
        ];
    }

    /**
     * The variant's name, or null for one this code does not know: a row a
     * later version wrote, met after the code was rolled back past it. An
     * enum cast threw on such a row, and with it every page that loads the
     * asset's variants; read as null, it is passed over like a variant not
     * made (byName()).
     *
     * @return Attribute<MediaVariantName|null, MediaVariantName|string>
     */
    protected function name(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value): ?MediaVariantName => is_string($value) ? MediaVariantName::tryFrom($value) : null,
            set: fn (MediaVariantName|string $value): string => $value instanceof MediaVariantName ? $value->value : $value,
        );
    }

    /** The name as it is stored, known to this code or not — for a page that lists every file. */
    public function storedName(): string
    {
        return (string) ($this->getAttributes()['name'] ?? '');
    }

    /**
     * The variants keyed by their name, without those whose name this code
     * does not know.
     *
     * @param  iterable<MediaVariant>  $variants
     * @return Collection<string, MediaVariant>
     */
    public static function byName(iterable $variants): Collection
    {
        $byName = [];

        foreach ($variants as $variant) {
            if ($variant->name !== null) {
                $byName[$variant->name->value] = $variant;
            }
        }

        return new Collection($byName);
    }

    /** @return BelongsTo<MediaAsset, $this> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'media_asset_id');
    }
}
