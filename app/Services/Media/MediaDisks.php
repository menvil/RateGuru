<?php

namespace App\Services\Media;

use App\Enums\MediaStoreProvider;
use App\Enums\MediaVisibility;
use App\Models\MediaStore;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\Settings\ResolvedProjectSettings;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\FilesystemManager;
use RuntimeException;

/**
 * Which disk is which among the ones media rows name (docs/architecture/media.md,
 * "Stores").
 *
 * A site that has never chosen a store keeps its media on this server's own
 * disks, under their own names (config/media.php). One that has names them
 * `media-public` and `media-private` instead, which are no disk of their own
 * but whatever store the site keeps its media at now: moving between stores
 * changes that choice, and never a row.
 *
 * A public disk is one anybody may fetch from; the closed one beside it is
 * where its files wait while nobody may.
 */
final class MediaDisks
{
    public const string PUBLIC = 'media-public';

    public const string PRIVATE = 'media-private';

    /** The settings the store was last read for: another request or job has others, and may have another store. */
    private ?ResolvedProjectSettings $readFor = null;

    private ?MediaStore $store = null;

    /** @var array<string, FilesystemAdapter> */
    private array $opened = [];

    public function __construct(
        private readonly FilesystemManager $filesystem,
        private readonly MediaStoreDisks $stores,
    ) {}

    /** The disk a new public file goes to. */
    public function public(): string
    {
        return $this->chosen() === null ? $this->serversPublic() : self::PUBLIC;
    }

    /** The disk a new file nobody may fetch goes to. */
    public function private(): string
    {
        return $this->chosen() === null ? $this->serversPrivate() : self::PRIVATE;
    }

    /** @return list<string> every disk whose files anybody may fetch */
    public function publicNames(): array
    {
        return array_values(array_unique([$this->serversPublic(), self::PUBLIC]));
    }

    /** @return list<string> */
    public function privateNames(): array
    {
        return array_values(array_unique([$this->serversPrivate(), self::PRIVATE]));
    }

    public function isPublic(string $disk): bool
    {
        return in_array($disk, $this->publicNames(), true);
    }

    public function isPrivate(string $disk): bool
    {
        return in_array($disk, $this->privateNames(), true);
    }

    /** The public disk beside this one: a file moved between the two stays at the store it is at. */
    public function publicBeside(string $disk): string
    {
        return in_array($disk, [self::PUBLIC, self::PRIVATE], true) ? self::PUBLIC : $this->serversPublic();
    }

    /** The closed disk beside this one. */
    public function privateBeside(string $disk): string
    {
        return in_array($disk, [self::PUBLIC, self::PRIVATE], true) ? self::PRIVATE : $this->serversPrivate();
    }

    /** @return list<string> every name rows may give a disk of the same kind, the disk's own among them */
    public function namesOf(string $disk): array
    {
        return match (true) {
            $this->isPublic($disk) => $this->publicNames(),
            $this->isPrivate($disk) => $this->privateNames(),
            default => [$disk],
        };
    }

    /** @return array{string, string} this server's own disks, the public one first */
    public function serversOwn(): array
    {
        return [$this->serversPublic(), $this->serversPrivate()];
    }

    /**
     * A place of a store by its name, whether or not the site keeps its media
     * there now: to copy files to it, and to see what it has.
     */
    public function at(MediaStoreProvider $provider, MediaVisibility $visibility): Filesystem
    {
        if ($provider === MediaStoreProvider::Server) {
            return $this->filesystem->disk($visibility === MediaVisibility::Public ? $this->serversPublic() : $this->serversPrivate());
        }

        $store = MediaStore::query()->where('provider', $provider)->first()
            ?? throw new RuntimeException("{$provider->label()} is not connected.");

        return $this->stores->open($store, $visibility);
    }

    /** Whether its files are at a cloud service: each question asked of it is a request over the network. */
    public function isInTheCloud(string $disk): bool
    {
        return in_array($disk, [self::PUBLIC, self::PRIVATE], true)
            && ! in_array($this->chosen(), [null, MediaStoreProvider::Server], true);
    }

    /**
     * Whether the two are one file. While the site keeps its media on this
     * server, `media-public` is the public disk under another name: deleting
     * a file at its old name would delete the one at its new.
     */
    public function isOneFile(MediaLocation $one, MediaLocation $other): bool
    {
        return $one->path === $other->path && $this->configured($one->disk) === $this->configured($other->disk);
    }

    /** The disk itself. */
    public function filesystem(string $disk): Filesystem
    {
        if (! $this->isInTheCloud($disk)) {
            return $this->filesystem->disk($this->configured($disk));
        }

        $store = $this->store();

        return $this->opened[$disk] ??= $this->stores->open($store, $disk === self::PUBLIC ? MediaVisibility::Public : MediaVisibility::Private);
    }

    /**
     * Every place a media file can be, each once: `media-public` on this
     * server is the public disk under another name.
     *
     * @return list<string>
     */
    public function places(MediaVisibility $visibility): array
    {
        [$server, $chosen] = $visibility === MediaVisibility::Public
            ? [$this->serversPublic(), self::PUBLIC]
            : [$this->serversPrivate(), self::PRIVATE];

        return $this->isInTheCloud($chosen) ? [$server, $chosen] : [$server];
    }

    /**
     * The file wherever the site has it: where its row says, and while that is
     * a cloud store also on this server, whose files stay behind when the site
     * moves. What hides or deletes one goes through them all.
     *
     * @return non-empty-list<MediaLocation> where its row says first
     */
    public function everyCopyOf(MediaLocation $file): array
    {
        $copies = [$file];

        foreach ($this->isPublic($file->disk) || $this->isPrivate($file->disk) ? $this->places($this->isPublic($file->disk) ? MediaVisibility::Public : MediaVisibility::Private) : [] as $disk) {
            $copy = new MediaLocation($disk, $file->path);

            if (! $this->isOneFile($file, $copy)) {
                $copies[] = $copy;
            }
        }

        return $copies;
    }

    /** The cloud store the site keeps its media at, read once a request or job. */
    private function store(): MediaStore
    {
        $settings = $this->settings();

        if ($this->store === null || $this->readFor !== $settings) {
            $store = MediaStore::query()->where('provider', $settings->mediaStore())->first()
                ?? throw new RuntimeException('The store the site keeps its media at is not connected.');

            if ($this->store === null || $this->store->isNot($store) || $this->store->lock_version !== $store->lock_version) {
                $this->opened = [];
            }

            [$this->readFor, $this->store] = [$settings, $store];
        }

        return $this->store;
    }

    /** The disk config/filesystems.php knows it by; at a cloud store it has no other name. */
    private function configured(string $disk): string
    {
        return $this->isInTheCloud($disk) ? $disk : match ($disk) {
            self::PUBLIC => $this->serversPublic(),
            self::PRIVATE => $this->serversPrivate(),
            default => $disk,
        };
    }

    private function chosen(): ?MediaStoreProvider
    {
        return $this->settings()->mediaStore();
    }

    private function settings(): ResolvedProjectSettings
    {
        // Through the container each time: this outlives a request on a worker, the settings do not.
        return app(ProjectSettingsManager::class)->current();
    }

    private function serversPublic(): string
    {
        return (string) config('media.disks.public');
    }

    private function serversPrivate(): string
    {
        return (string) config('media.disks.private');
    }
}
