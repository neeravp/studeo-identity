<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use RuntimeException;

final class UpdateAvatarRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Only the shape: that a file was sent. Whether it is a picture, and how large, is judged by
     * the store of avatars.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'avatar' => ['required', 'file'],
        ];
    }

    public function picture(): UploadedFile
    {
        $file = $this->file('avatar');

        return $file instanceof UploadedFile ? $file : throw new RuntimeException('The avatar was validated as a file.');
    }
}
