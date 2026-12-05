<?php

declare(strict_types=1);

namespace Studeo\Identity\Contracts;

use SplFileInfo;
use Studeo\Identity\Data\AvatarImageData;
use Studeo\Identity\Data\AvatarRequirementsData;

/**
 * Keeps the pictures that users upload as their avatar. A frontend or an application that wants
 * another store binds its own class; the default writes the sizes of a preset of `studeo/images`.
 *
 * What a profile holds for an uploaded picture is the one string `store` returns; the same
 * column holds an https address when the user gave one, and `present` tells the two apart.
 */
interface AvatarStorage
{
    /**
     * Re-encodes the picture, writes it and returns the string to keep. Throws the exception of
     * an avatar that was refused, whose message says why in plain words, and writes nothing then.
     */
    public function store(SplFileInfo $file): string;

    /**
     * Removes what `store` wrote. A value that `store` did not return is left alone.
     */
    public function delete(string $avatar): void;

    /**
     * Whether the value is one that `store` returned, and not an https address.
     */
    public function isStored(string $avatar): bool;

    /**
     * The address and the `srcset` for the value of a profile, whichever kind it is.
     */
    public function present(?string $avatar): AvatarImageData;

    /**
     * What a picture must have to be accepted, for a frontend that crops before it sends.
     */
    public function requirements(): AvatarRequirementsData;
}
