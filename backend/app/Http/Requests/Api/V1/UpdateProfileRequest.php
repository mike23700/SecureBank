<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProfileRequest extends FormRequest
{
    /**
     * Liste blanche : seuls ces champs passent par `validated()` ; tout autre champ est ignore.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'phone' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^\+?[0-9 ()\-.]{6,32}$/'],
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'birth_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before:today', 'after:1900-01-01'],
            'locale' => ['sometimes', 'string', 'in:fr,en'],
            'notification_prefs' => ['sometimes', 'nullable', 'array', 'max:20'],
            'notification_prefs.*' => ['boolean'],
        ];
    }
}
