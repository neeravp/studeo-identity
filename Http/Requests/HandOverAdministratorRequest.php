<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class HandOverAdministratorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'user' => ['required', 'string'],
        ];
    }
}
