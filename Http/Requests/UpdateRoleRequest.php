<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Studeo\Identity\Data\UpdateRoleInput;

final class UpdateRoleRequest extends FormRequest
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
            'description' => ['nullable', 'string'],
            'tier' => ['nullable', 'string'],
            'domain' => ['nullable', 'string'],
        ];
    }

    public function toInput(): UpdateRoleInput
    {
        return UpdateRoleInput::fromValidated($this->validated());
    }
}
