<?php

namespace App\Http\Controllers\Push;

use App\Actions\Push\RecordPushAskAction;
use App\Enums\PushAskMoment;
use App\Enums\PushAskStep;
use App\Enums\PushOffer;
use App\Http\Controllers\Controller;
use App\Http\Requests\Push\RecordPushAskRequest;
use App\Models\User;
use Illuminate\Http\Response;

/** Where the asking window tells the site what became of an ask (docs/architecture/push.md, "Asking"). */
final class RecordPushAskController extends Controller
{
    public function __invoke(RecordPushAskRequest $request, RecordPushAskAction $record): Response
    {
        $user = $request->user();

        $record->handle($user instanceof User ? $user : null, PushOffer::tryFrom((string) ($request->validated('offer') ?? '')) ?? PushOffer::Push, PushAskMoment::from((string) $request->validated('moment')), PushAskStep::from((string) $request->validated('step')), (string) $request->userAgent());

        return response()->noContent();
    }
}
