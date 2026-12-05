<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class UpdatePasswordRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // La verification du mot de passe actuel est faite dans le controleur (Hash::check sur l'utilisateur authentifie).
            'current_password' => ['required', 'string', 'max:128'],
            'password' => ['required', 'string', 'different:current_password', Password::defaults(), 'max:128'],
        ];
    }
}
