<?php

declare(strict_types=1);

namespace Studeo\Identity\Models\Concerns;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Laravel\Fortify\Fortify;

/**
 * Fortify reads the attribute named by fortify.username from the user model;
 * this accessor answers it with the email address.
 */
trait ResolvesLoginIdentifier
{
    /**
     * @return Attribute<mixed, never>
     */
    protected function loginIdentifier(): Attribute
    {
        return Attribute::get(fn (): mixed => $this->getAttribute(Fortify::email()));
    }
}
