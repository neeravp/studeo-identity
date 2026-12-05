<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;

final class DefaultRole
{
    public function __construct(
        private Repository $config,
    ) {}

    public function slug(): ?string
    {
        $slug = $this->config->get('identity.default_role');

        if ($slug === null) {
            return null;
        }

        if (is_string($slug) && $slug !== '' && Slug::isNormalized($slug)) {
            return $slug;
        }

        throw new InvalidArgumentException(
            'The [identity.default_role] configuration key must be null or a non-empty string in lower case, without spaces around it.'
        );
    }
}
