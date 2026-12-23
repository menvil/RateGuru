<?php

namespace App\Http\Requests\LiveUpdates;

use Illuminate\Foundation\Http\FormRequest;

/** The channel a page asks to listen to, and the connection it asks for, as the service named it: `1234.5678`. */
final class AuthorizeLiveChannelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'channel_name' => ['required', 'string', 'max:100', 'regex:/\Aprivate-[a-z0-9.-]+\z/'],
            'socket_id' => ['required', 'string', 'max:50', 'regex:/\A\d+\.\d+\z/'],
        ];
    }
}
