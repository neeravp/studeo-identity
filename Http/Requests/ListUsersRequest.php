<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Studeo\Identity\Data\UserListInput;

/**
 * The query of the administrator's user list. The form request checks the shape and refuses a
 * parameter the list does not have; `ListUsersAction` checks the values.
 */
final class ListUsersRequest extends FormRequest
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
            'page' => ['nullable', 'integer'],
            'per_page' => ['nullable', 'integer'],
            'sort' => ['nullable', 'string'],
            'status' => ['nullable', 'string'],
            'invitation' => ['nullable', 'string'],
            'role' => ['nullable', 'string'],
            'q' => ['nullable', 'string'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->refuseUnknownParameters($validator)];
    }

    public function toInput(): UserListInput
    {
        return UserListInput::fromValidated($this->validated());
    }

    private function refuseUnknownParameters(Validator $validator): void
    {
        foreach (array_diff(array_keys($this->query()), array_keys($this->rules())) as $name) {
            $validator->errors()->add((string) $name, 'The parameter is not known.');
        }
    }
}
