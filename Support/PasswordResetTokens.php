<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Laravel\Fortify\Fortify;
use LogicException;

final class PasswordResetTokens
{
    public function deleteFor(Model $user): void
    {
        if (! $user instanceof CanResetPassword) {
            return;
        }

        $broker = $this->brokerName();

        if (! $this->storeExists($broker)) {
            return;
        }

        $passwordBroker = Password::broker($broker);

        if (! $passwordBroker instanceof PasswordBroker) {
            throw new LogicException('The password broker cannot delete a reset token.');
        }

        $passwordBroker->deleteToken($user);
    }

    public function sendLinkTo(string $email): void
    {
        Password::broker($this->brokerName())->sendResetLink([Fortify::email() => $email]);
    }

    private function brokerName(): ?string
    {
        $name = config('fortify.passwords');

        return is_string($name) && $name !== '' ? $name : null;
    }

    private function storeExists(?string $broker): bool
    {
        $name = $broker ?? config('auth.defaults.passwords');
        $config = is_string($name) ? config('auth.passwords.'.$name) : null;

        if (! is_array($config) || ($config['driver'] ?? null) === 'cache') {
            return true;
        }

        $table = $config['table'] ?? null;
        $connection = $config['connection'] ?? null;

        if (! is_string($table)) {
            return true;
        }

        return Schema::connection(is_string($connection) ? $connection : null)->hasTable($table);
    }
}
