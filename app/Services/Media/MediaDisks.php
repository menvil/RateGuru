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

    /** Between a disk's name and the store that holds a copy of it: `media-public@bunny`. */
    private const string AT = '@';

    /** How a copy is asked while the site waits: once, and not for long. What it does not answer is asked again later. */
    private const array OF_A_COPY = ['retries' => 0, 'http' => ['connect_timeout' => 3, 'timeout' => 60]];

    /** The settings the stores were last read for: another request or job has others, and may have other stores. */
    private ?ResolvedProjectSettings $readFor = null;

    /** @var array<string, MediaStore> */
    private array $connected = [];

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

    /** The same of a place everyPlace() names. */
    public function isACloudPlace(string $disk): bool
    {
        return str_contains($disk, self::AT) || $this->isInTheCloud($disk);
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
        if (str_contains($disk, self::AT)) {
            [$name, $provider] = explode(self::AT, $disk, 2);
            $store = $this->connected()[$provider] ?? throw new RuntimeException("The copy at {$provider} is not connected.");

            return $this->opened[$disk] ??= $this->stores->open($store, $name === self::PUBLIC ? MediaVisibility::Public : MediaVisibility::Private, self::OF_A_COPY);
        }

        if (! $this->isInTheCloud($disk)) {
            return $this->filesystem->disk($this->configured($disk));
        }

        return $this->opened($this->store(), $disk);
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
     * The stores that hold a copy of what the site keeps at its own: this
     * server and every other one that is connected. None until the site has
     * chosen a store.
     *
     * @return list<MediaStoreProvider>
     */
    public function copies(): array
    {
        return $this->chosen() === null ? [] : $this->others();
    }

    /**
     * Every store beside the site's own that may have a file of it: the ones
     * that hold copies, and before the site has chosen a store the connected
     * ones, which its files are being copied to.
     *
     * @return list<MediaStoreProvider>
     */
    public function others(): array
    {
        $chosen = $this->chosen() ?? MediaStoreProvider::Server;

        return array_values(array_filter(
            [MediaStoreProvider::Server, ...MediaStoreProvider::services()],
            fn (MediaStoreProvider $provider): bool => $provider !== $chosen && ($provider === MediaStoreProvider::Server || isset($this->connected()[$provider->value])),
        ));
    }

    /**
     * Every place the site may have its media at, as the names of its public and
     * its closed disk: first the one rows mean, then each other store's. What hides
     * or deletes a file goes through them all (MediaRemover). A cloud copy's
     * name is known here alone: no row ever holds one.
     *
     * @return non-empty-list<array{string, string}>
     */
    public function everyPlace(): array
    {
        return [[$this->public(), $this->private()], ...array_map(
            fn (MediaStoreProvider $provider): array => $provider === MediaStoreProvider::Server ? $this->serversOwn() : [self::PUBLIC.self::AT.$provider->value, self::PRIVATE.self::AT.$provider->value],
            $this->others(),
        )];
    }

    private function opened(MediaStore $store, string $disk): FilesystemAdapter
    {
        return $this->opened[$disk.self::AT.$store->provider->value] ??= $this->stores->open($store, $disk === self::PUBLIC ? MediaVisibility::Public : MediaVisibility::Private);
    }

    /** The cloud store the site keeps its media at. */
    private function store(): MediaStore
    {
        return $this->connected()[$this->chosen()->value ?? ''] ?? throw new RuntimeException('The store the site keeps its media at is not connected.');
    }

    /** @return array<string, MediaStore> every connected store by its provider, read once a request or job */
    private function connected(): array
    {
        $settings = $this->settings();

        if ($this->readFor !== $settings) {
            $stores = MediaStore::query()->get()->keyBy(fn (MediaStore $store): string => $store->provider->value)->all();
            $versions = fn (array $stores): array => array_map(fn (MediaStore $store): array => [$store->id, $store->lock_version], $stores);

            // Connected anew: opened anew.
            if ($versions($stores) !== $versions($this->connected)) {
                $this->opened = [];
            }

            [$this->readFor, $this->connected] = [$settings, $stores];
        }

        return $this->connected;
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
