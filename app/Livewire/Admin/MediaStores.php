<?php

namespace App\Livewire\Admin;

use App\Actions\Media\ChooseMediaStoreAction;
use App\Actions\Media\DisconnectMediaStoreAction;
use App\Actions\Media\SaveMediaStoreAction;
use App\Actions\Media\StartMediaCopyAction;
use App\Enums\MediaStoreProvider;
use App\Exceptions\Media\CannotManageMediaStoreException;
use App\Models\MediaMirror;
use App\Models\MediaStore;
use App\Models\MediaStoreCopy;
use App\Models\User;
use App\Support\Media\MediaStoreDraft;
use App\Support\Settings\ProjectSettingsManager;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Settings → Media's services: where the site can keep its pictures and
 * video, which of them are connected, the drawer one is connected in, copying
 * the files to one, how far that is, and having the site keep them there. A
 * component of its own, since each is done at once, not with the page's
 * draft.
 *
 * A secret is never read back: the drawer says one is saved, and a field left
 * empty keeps it. Every request asks again that the viewer may manage the
 * project's settings.
 */
final class MediaStores extends Component
{
    private const string BUCKET = '/^[A-Za-z0-9][A-Za-z0-9.-]{1,61}[A-Za-z0-9]$/D';

    /** The service the drawer is open for. */
    #[Locked]
    public ?string $editing = null;

    /** The service asked about before it is disconnected. */
    #[Locked]
    public ?string $disconnecting = null;

    /** The store asked about before the site keeps its media there. */
    #[Locked]
    public ?string $choosing = null;

    /** The version the open drawer was drawn from; 0 for a service not connected yet. */
    #[Locked]
    public int $lockVersion = 0;

    /** Whether the service has keys the site can still read, for a secret left empty to keep. */
    #[Locked]
    public bool $hasKeys = false;

    /** @var array<string, string> */
    public array $form = [];

    public ?string $problem = null;

    /** How many files the next store lacks and the one before does not give: what is agreed to by going on. */
    #[Locked]
    public ?int $without = null;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage-project-settings'), 403);
    }

    public function edit(string $provider): void
    {
        $service = $this->service($provider);
        $store = MediaStore::query()->where('provider', $service)->first();
        [$this->editing, $this->disconnecting, $this->choosing, $this->problem, $this->without] = [$service->value, null, null, null, null];
        $this->lockVersion = $store->lock_version ?? 0;
        $keys = $store?->readableCredentials();
        $this->hasKeys = $keys !== null;
        $this->form = [
            'endpoint' => $store->endpoint ?? '',
            'public_bucket' => $store->public_bucket ?? '',
            'private_bucket' => $store->private_bucket ?? '',
            // A Bunny zone's key is its name, so it is not asked for.
            'key' => $keys === null || $service->hasAKeyForEachPlace() ? '' : $keys['public']['key'],
            'public_secret' => '',
            'private_secret' => '',
            'cdn_zone' => $keys['cdn']['zone'] ?? '',
            'cdn_token' => '',
        ];
        $this->resetValidation();
    }

    public function save(SaveMediaStoreAction $action): void
    {
        $service = $this->service((string) $this->editing);
        $this->problem = null;
        $each = $service->hasAKeyForEachPlace();
        $secret = [$this->hasKeys ? 'nullable' : 'required', 'string', 'max:255'];

        $form = $this->validate([
            'form.endpoint' => ['required', 'string', 'max:255', function (string $attribute, mixed $value, Closure $fail) use ($service): void {
                if ($service->endpoint((string) $value) === null) {
                    $fail("Copy it from {$service->label()}: it looks like {$service->exampleEndpoint()}.");
                }
            }],
            'form.public_bucket' => ['required', 'string', 'regex:'.self::BUCKET],
            'form.private_bucket' => ['required', 'string', 'regex:'.self::BUCKET, 'different:form.public_bucket'],
            'form.key' => $each ? ['nullable'] : ['required', 'string', 'max:255'],
            'form.public_secret' => $secret,
            'form.private_secret' => $each ? $secret : ['nullable'],
            'form.cdn_zone' => ['nullable', 'string', 'regex:/^[0-9a-f]{32}$/D'],
            'form.cdn_token' => ['nullable', 'string', 'max:255'],
        ], [
            'form.endpoint.required' => 'Enter the endpoint.',
            'form.cdn_zone.regex' => 'Copy it from the domain’s Overview page at Cloudflare: 32 letters and digits.',
            'form.*.regex' => 'Letters, digits, dots and hyphens, from 3 to 63 of them.',
            'form.public_bucket.required' => "Enter the {$service->placeName()}’s name.",
            'form.private_bucket.required' => "Enter the {$service->placeName()}’s name.",
            'form.private_bucket.different' => 'It has to be another one: everything in the first is open to everybody.',
            'form.key.required' => 'Enter the key.',
            'form.*.required' => $each ? 'Enter the password.' : 'Enter the secret.',
        ])['form'];

        try {
            $action->handle($this->viewer(), $service, new MediaStoreDraft(
                endpoint: $form['endpoint'],
                publicBucket: $form['public_bucket'],
                privateBucket: $form['private_bucket'],
                publicKey: $each ? $form['public_bucket'] : $form['key'],
                privateKey: $each ? $form['private_bucket'] : $form['key'],
                publicSecret: (string) $form['public_secret'],
                privateSecret: (string) ($each ? $form['private_secret'] : $form['public_secret']),
                cdnZone: (string) ($form['cdn_zone'] ?? ''),
                cdnToken: (string) ($form['cdn_token'] ?? ''),
            ), $this->lockVersion);
        } catch (CannotManageMediaStoreException $exception) {
            $this->problem = $exception->getMessage();

            return;
        }

        $this->close();
        $this->dispatch('rg-admin-toast', message: "{$service->label()} is connected. Nothing has moved: the site keeps its media where it did.", tone: 'success');
    }

    public function close(): void
    {
        $this->reset('editing', 'disconnecting', 'choosing', 'lockVersion', 'hasKeys', 'form', 'problem', 'without');
        $this->resetValidation();
    }

    public function askToDisconnect(string $provider): void
    {
        $this->close();
        $this->disconnecting = $this->service($provider)->value;
    }

    public function disconnect(DisconnectMediaStoreAction $action): void
    {
        $service = $this->service((string) $this->disconnecting);

        try {
            $action->handle($this->viewer(), $service);
        } catch (CannotManageMediaStoreException $exception) {
            $this->problem = $exception->getMessage();

            return;
        }

        $this->close();
        $this->dispatch('rg-admin-toast', message: "{$service->label()} is disconnected and its keys are forgotten.", tone: 'success');
    }

    public function copyTo(string $provider, StartMediaCopyAction $action): void
    {
        $store = $this->store($provider);

        try {
            $action->handle($this->viewer(), $store);
        } catch (CannotManageMediaStoreException $exception) {
            $this->dispatch('rg-admin-toast', message: $exception->getMessage(), tone: 'error');

            return;
        }

        $this->dispatch('rg-admin-toast', message: "Copying to {$store->label()} has begun. It goes on in the background: you can leave this page.", tone: 'success');
    }

    public function askToChoose(string $provider): void
    {
        $this->close();
        $this->choosing = $this->store($provider)->value;
    }

    public function choose(ChooseMediaStoreAction $action): void
    {
        $store = $this->store((string) $this->choosing);
        $this->problem = null;

        try {
            $action->handle($this->viewer(), $store, $this->without);
        } catch (CannotManageMediaStoreException $exception) {
            [$this->problem, $this->without] = [$exception->getMessage(), $exception->without];

            return;
        }

        $this->close();
        $this->dispatch('rg-admin-toast', message: "The site keeps its pictures and video at {$store->label()} from now on.", tone: 'success');
    }

    public function render(ProjectSettingsManager $settings): View
    {
        $stores = MediaStore::query()->get()->keyBy(fn (MediaStore $store): string => $store->provider->value);
        $mirrors = MediaMirror::query()->get()->keyBy(fn (MediaMirror $mirror): string => $mirror->provider->value);
        $chosen = $settings->current()->mediaStore() ?? MediaStoreProvider::Server;

        $rows = array_map(fn (MediaStoreProvider $service): array => [
            'service' => $service,
            'store' => $stores->get($service->value),
            'chosen' => $service === $chosen,
            'copy' => MediaStoreCopy::latestTo($service),
            'mirror' => $mirrors->get($service->value),
        ], [MediaStoreProvider::Server, ...MediaStoreProvider::services()]);

        return view('livewire.admin.media-stores', [
            'rows' => $rows,
            // Read again while a copying is on its way, and only then.
            'copying' => array_filter($rows, fn (array $row): bool => $row['copy']?->isGoing() === true) !== [],
            'to' => $this->choosing !== null ? $this->store($this->choosing) : null,
            'service' => $this->editing !== null ? $this->service($this->editing) : null,
            'leaving' => $this->disconnecting !== null ? $this->service($this->disconnecting) : null,
        ]);
    }

    private function service(string $provider): MediaStoreProvider
    {
        $service = MediaStoreProvider::tryFrom($provider);
        abort_unless($service !== null && in_array($service, MediaStoreProvider::services(), true), 404);

        return $service;
    }

    /** A connected service, or this server. */
    private function store(string $provider): MediaStoreProvider
    {
        return $provider === MediaStoreProvider::Server->value ? MediaStoreProvider::Server : $this->service($provider);
    }

    private function viewer(): User
    {
        $viewer = auth()->user();
        assert($viewer instanceof User);

        return $viewer;
    }
}
