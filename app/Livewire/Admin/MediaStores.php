<?php

namespace App\Livewire\Admin;

use App\Actions\Media\DisconnectMediaStoreAction;
use App\Actions\Media\SaveMediaStoreAction;
use App\Enums\MediaStoreProvider;
use App\Exceptions\Media\CannotManageMediaStoreException;
use App\Models\MediaStore;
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
 * video, which of them are connected, and the drawer one is connected in. A
 * component of its own, since a connection is tried and kept at once, not
 * with the page's draft.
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

    /** The version the open drawer was drawn from; 0 for a service not connected yet. */
    #[Locked]
    public int $lockVersion = 0;

    /** Whether the service has keys the site can still read, for a secret left empty to keep. */
    #[Locked]
    public bool $hasKeys = false;

    /** @var array<string, string> */
    public array $form = [];

    public ?string $problem = null;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage-project-settings'), 403);
    }

    public function edit(string $provider): void
    {
        $service = $this->service($provider);
        $store = MediaStore::query()->where('provider', $service)->first();
        [$this->editing, $this->disconnecting, $this->problem] = [$service->value, null, null];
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
        ], [
            'form.endpoint.required' => 'Enter the endpoint.',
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
        $this->reset('editing', 'disconnecting', 'lockVersion', 'hasKeys', 'form', 'problem');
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

    public function render(ProjectSettingsManager $settings): View
    {
        $stores = MediaStore::query()->get()->keyBy(fn (MediaStore $store): string => $store->provider->value);
        $chosen = $settings->current()->mediaStore() ?? MediaStoreProvider::Server;

        return view('livewire.admin.media-stores', [
            'chosen' => $chosen,
            'services' => array_map(fn (MediaStoreProvider $service): array => [
                'service' => $service,
                'store' => $stores->get($service->value),
                'chosen' => $service === $chosen,
            ], MediaStoreProvider::services()),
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

    private function viewer(): User
    {
        $viewer = auth()->user();
        assert($viewer instanceof User);

        return $viewer;
    }
}
