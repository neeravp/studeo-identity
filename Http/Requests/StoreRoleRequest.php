<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Studeo\Identity\Data\CreateRoleInput;

final class StoreRoleRequest extends FormRequest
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
            'name' => ['required', 'string'],
            'slug' => ['required', 'string'],
            'description' => ['nullable', 'string'],
            'tier' => ['nullable', 'string'],
            'domain' => ['nullable', 'string'],
        ];
    }

    public function toInput(): CreateRoleInput
    {
        return CreateRoleInput::fromValidated($this->validated());
    }
}
