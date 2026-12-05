<?php

declare(strict_types=1);

namespace Studeo\Identity\Exceptions;

use RuntimeException;

/**
 * The picture that was sent cannot be used as an avatar; the message says why in plain words.
 */
final class AvatarRejectedException extends RuntimeException {}
