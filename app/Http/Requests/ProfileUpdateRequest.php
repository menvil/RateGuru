<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Rules\ContainsNoLink;
use App\Rules\ContainsNoNullCharacter;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', new ContainsNoLink($this->user()->name)],
            'username' => [
                'required',
                'string',
                'regex:/\A[a-z0-9_]+\z/',
                'max:32',
                Rule::unique(User::class)->ignore($this->user()->id),
            ],
            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(User::class)->ignore($this->user()->id),
            ],
            // A new address takes the account's password: a session left open
            // somewhere must not be able to move the account to another
            // mailbox, and with it every reset link. An account with no
            // password yet — one made through Google or Facebook — has none
            // to give.
            'current_password' => $this->changesEmailOfAccountWithPassword()
                ? ['required', 'string', 'max:255', new ContainsNoNullCharacter, 'current_password']
                : ['nullable'],
            // The address the form was drawn with. A form drawn before
            // the address moved, in another tab or session, is refused as
            // such (ProfileController), not asked for a password to put the
            // old address back.
            'drawn_email' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** The address the form was drawn with: the one it carries, or, from a form that carries none, the account's own. */
    public function drawnFromEmail(): string
    {
        $drawn = $this->input('drawn_email');

        return is_string($drawn) && $drawn !== '' ? $drawn : (string) $this->user()->email;
    }

    private function changesEmailOfAccountWithPassword(): bool
    {
        $user = $this->user();

        return $user->password !== null
            && $this->drawnFromEmail() === $user->email
            && is_string($this->input('email'))
            && $this->input('email') !== $user->email;
    }
}
