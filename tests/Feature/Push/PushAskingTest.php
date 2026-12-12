<?php

use App\Actions\Push\CreatePushKeysAction;
use App\Actions\Push\SetPushModeAction;
use App\Enums\PushAskMoment;
use App\Enums\PushAskStep;
use App\Enums\PushBrowser;
use App\Enums\PushMode;
use App\Enums\PushPlatform;
use App\Filament\Pages\PushNotificationsPage;
use App\Models\PushAsk;
use App\Models\PushSetting;
use App\Models\User;
use Livewire\Livewire;

/*
 * Asking people to turn notifications on (docs/architecture/push.md,
 * "Asking"): the window drawn on the site's pages only where notifications
 * are offered, with the moments and the quiet days an administrator chose,
 * and what became of each ask, counted by moment, step and device.
 */

function askingPush(PushMode $mode = PushMode::On): PushSetting
{
    $admin = User::factory()->admin()->create();
    $settings = app(CreatePushKeysAction::class)->handle($admin, PushSetting::current()->lock_version);

    return app(SetPushModeAction::class)->handle($admin, $mode, $settings->lock_version);
}

it('draws the asking window only where notifications are offered, with what the page needs to ask', function () {
    $this->get('/about')->assertOk()->assertDontSee('data-testid="push-ask"', false);

    askingPush(PushMode::Test);

    $this->get('/about')->assertDontSee('data-testid="push-ask"', false);
    $this->actingAs(User::factory()->admin()->create())->get('/about')->assertSee('data-testid="push-ask"', false);

    auth()->logout();
    askingPush();

    $this->get('/about')->assertOk()
        ->assertSee('data-testid="push-ask"', false)
        ->assertSee(e(__('push.ask.game.title')), false)
        ->assertSee((string) PushSetting::current()->vapid_public_key, false);
});

it('counts each step of an ask by moment and device, and nothing about who', function () {
    $this->withHeader('User-Agent', 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1')
        ->postJson('/push/asks', ['moment' => 'duel', 'step' => 'how_to'])->assertNoContent();

    $ask = PushAsk::query()->sole();

    expect($ask->moment)->toBe(PushAskMoment::Duel)
        ->and($ask->step)->toBe(PushAskStep::HowTo)
        ->and($ask->platform)->toBe(PushPlatform::Ios)
        ->and($ask->browser)->toBe(PushBrowser::Safari)
        ->and(array_keys($ask->getAttributes()))->toBe(['id', 'occurred_at', 'moment', 'step', 'platform', 'browser']);

    $this->postJson('/push/asks', ['moment' => 'page-load', 'step' => 'shown'])->assertUnprocessable();
});

it('asks at every moment until an administrator chooses, and saves the moments and quiet days chosen', function () {
    askingPush();

    expect(PushSetting::current()->askMoments())->toBe(PushAskMoment::cases())
        ->and(PushSetting::askingFor(null)['againDays'])->toBe(14);

    Livewire::actingAs(User::factory()->admin()->create())->withQueryParams(['tab' => 'asking'])->test(PushNotificationsPage::class)
        ->assertSee('Want to know when there’s a new duel?')
        ->set('askMoments.visit', false)
        ->set('askAgainDays', 30)
        ->call('saveAsking')
        ->assertHasNoErrors()
        ->assertDispatched('rg-admin-toast', message: 'Asking saved')
        ->set('askAgainDays', 0)
        ->call('saveAsking')
        ->assertHasErrors(['askAgainDays' => 'min']);

    expect(PushSetting::current()->askMoments())->toBe([PushAskMoment::Result, PushAskMoment::Duel, PushAskMoment::Votes])
        ->and(PushSetting::askingFor(null))->toMatchArray(['moments' => ['result', 'duel', 'votes'], 'againDays' => 30]);
});
