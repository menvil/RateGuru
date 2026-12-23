<?php

namespace App\Models;

use App\Enums\MediaStoreProvider;
use App\Enums\MediaVisibility;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * A cloud service the site can keep its media at, connected by an
 * administrator (SaveMediaStoreAction). The keys are encrypted with the
 * application key and hidden from every array and JSON form of the row.
 *
 * @property int $id
 * @property MediaStoreProvider $provider
 * @property string $endpoint
 * @property string $public_bucket
 * @property string $private_bucket
 * @property array{public: array{key: string, secret: string}, private: array{key: string, secret: string}, cdn?: array{zone: string, token: string}} $credentials
 * @property CarbonImmutable $checked_at when a file was last written, read and deleted in both places
 * @property int|null $updated_by_user_id
 * @property int $lock_version
 */
class MediaStore extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /** @var list<string> */
    protected $hidden = ['credentials'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'provider' => MediaStoreProvider::class,
            'credentials' => 'encrypted:array',
            'checked_at' => 'immutable_datetime',
            'updated_by_user_id' => 'integer',
            'lock_version' => 'integer',
        ];
    }

    public function bucket(MediaVisibility $visibility): string
    {
        return $visibility === MediaVisibility::Public ? $this->public_bucket : $this->private_bucket;
    }

    /**
     * The keys, or null when they can't be read — the database was restored
     * without the application key they were encrypted with, and only typing
     * them again helps.
     *
     * @return array{public: array{key: string, secret: string}, private: array{key: string, secret: string}, cdn?: array{zone: string, token: string}}|null
     */
    public function readableCredentials(): ?array
    {
        try {
            // What the encrypted cast does first, said here so the failure is the one this asks about.
            Crypt::decryptString((string) $this->getAttributes()['credentials']);
        } catch (DecryptException) {
            return null;
        }

        return $this->credentials;
    }

    /** @return array{key: string, secret: string} */
    public function key(MediaVisibility $visibility): array
    {
        return $this->credentials[$visibility === MediaVisibility::Public ? 'public' : 'private'];
    }
}
