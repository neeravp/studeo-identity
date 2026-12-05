<?php

declare(strict_types=1);

namespace Studeo\Identity\Services;

use Illuminate\Contracts\Config\Repository;
use SplFileInfo;
use Studeo\Identity\Contracts\AvatarStorage;
use Studeo\Identity\Data\AvatarImageData;
use Studeo\Identity\Data\AvatarRequirementsData;
use Studeo\Identity\Exceptions\AvatarRejectedException;
use Studeo\Images\Exceptions\ImageRejected;
use Studeo\Images\Exceptions\InvalidImageDirectory;
use Studeo\Images\Images;
use Studeo\Images\Presets;
use Studeo\Images\Rejection;

/**
 * The default store of avatars: the preset that `identity.avatar.preset` names, written by
 * `studeo/images`. The sizes, the limits and the disk are those of the preset.
 */
final readonly class ImagesAvatarStorage implements AvatarStorage
{
    public function __construct(
        private Images $images,
        private Presets $presets,
        private Repository $config,
    ) {}

    public function store(SplFileInfo $file): string
    {
        try {
            return $this->images->store($file, $this->preset())->directory;
        } catch (ImageRejected $rejected) {
            throw new AvatarRejectedException($this->explain($rejected->reason), previous: $rejected);
        }
    }

    public function delete(string $avatar): void
    {
        if ($this->isStored($avatar)) {
            $this->images->delete($avatar, $this->preset());
        }
    }

    public function isStored(string $avatar): bool
    {
        try {
            $this->images->urls($avatar, $this->preset());
        } catch (InvalidImageDirectory) {
            return false;
        }

        return true;
    }

    public function present(?string $avatar): AvatarImageData
    {
        if ($avatar === null) {
            return new AvatarImageData(null, null);
        }

        if (! $this->isStored($avatar)) {
            return new AvatarImageData($avatar, null);
        }

        $urls = $this->images->urls($avatar, $this->preset());

        return new AvatarImageData(
            url: $urls[array_key_last($urls)],
            srcset: $this->images->srcset($avatar, $this->preset()),
        );
    }

    public function requirements(): AvatarRequirementsData
    {
        $preset = $this->presets->named($this->preset());
        $width = max($preset->widths);

        return new AvatarRequirementsData(
            width: $width,
            height: $preset->ratio === null ? $width : (int) round($width / $preset->ratio),
            maxBytes: $preset->maxBytes,
        );
    }

    private function preset(): string
    {
        return $this->config->string('identity.avatar.preset');
    }

    private function explain(Rejection $reason): string
    {
        return match ($reason) {
            Rejection::NotAnImage, Rejection::DecodeFailed => 'The file is not a picture that can be read.',
            Rejection::TypeNotAllowed => 'This kind of picture is not accepted.',
            Rejection::TooManyBytes => 'The picture is larger than the limit.',
            Rejection::TooManyPixels => 'The picture has too many pixels.',
        };
    }
}
