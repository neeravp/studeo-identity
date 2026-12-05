<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Studeo\Identity\Data\CreateUserInput;

final class CreateUserRequest extends FormRequest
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
            'email' => ['required', 'string'],
            'roles' => ['sometimes', 'array'],
            'roles.*' => ['string'],
        ];
    }

    public function toInput(): CreateUserInput
    {
        return CreateUserInput::fromValidated($this->validated());
    }
}
