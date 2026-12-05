<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Studeo\Identity\Data\UpdateProfileInput;

final class UpdateProfileRequest extends FormRequest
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
            'bio' => ['sometimes', 'nullable', 'string'],
            'phone' => ['sometimes', 'nullable', 'string'],
            'timezone' => ['sometimes', 'nullable', 'string'],
        ];
    }

    public function toInput(): UpdateProfileInput
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return UpdateProfileInput::fromValidated($validated);
    }
}
