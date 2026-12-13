<?php

namespace App\Http\Requests\Push;

use App\Enums\PushAskMoment;
use App\Enums\PushAskStep;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** One step of one time the site asked, as the asking window tells it (resources/js/push.js). */
final class RecordPushAskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'moment' => ['required', Rule::enum(PushAskMoment::class)],
            'step' => ['required', Rule::enum(PushAskStep::class)],
        ];
    }
}
