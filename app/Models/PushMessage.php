<?php

namespace App\Models;

use App\Enums\PushKind;
use App\Support\Translations\TranslatableField;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * The texts of one kind of push (docs/architecture/push.md, "Texts"): the
 * English an administrator edits in Growth → Notifications, each with its
 * translations, which Translation Center edits. Placeholders in braces are
 * filled when a push is sent.
 *
 * @property int $id
 * @property PushKind $kind
 * @property bool $enabled
 * @property string $title
 * @property string $body
 * @property array<string, string>|null $title_translations
 * @property array<string, string>|null $body_translations
 * @property list<string>|null $lent_locales "field:locale" of every translation the repository has lent the row, or the project has written since
 * @property int|null $updated_by_user_id
 * @property int $lock_version
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class PushMessage extends Model
{
    public const array FIELDS = ['title', 'body'];

    protected $table = 'push_messages';

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => PushKind::class,
            'enabled' => 'boolean',
            'title_translations' => 'array',
            'body_translations' => 'array',
            'lent_locales' => 'array',
            'updated_by_user_id' => 'integer',
            'lock_version' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** A field's text in a language, or its English when that language has none. */
    public function textIn(string $field, string $locale): string
    {
        $translations = $this->getAttribute("{$field}_translations");
        $translated = is_array($translations) ? ($translations[$locale] ?? null) : null;

        return $locale !== TranslatableField::REFERENCE_LOCALE && TranslatableField::isPresent($translated)
            ? (string) $translated
            : (string) $this->getAttribute($field);
    }
}
