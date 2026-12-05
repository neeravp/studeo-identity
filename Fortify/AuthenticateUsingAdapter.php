<?php

declare(strict_types=1);

namespace Studeo\Identity\Fortify;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Laravel\Fortify\Fortify;
use RuntimeException;
use Studeo\Identity\Actions\AuthenticateUserAction;
use Studeo\Identity\Support\UserKey;

final class AuthenticateUsingAdapter
{
    public function __construct(
        private AuthenticateUserAction $authenticateUserAction,
    ) {}

    public function __invoke(Request $request): ?Model
    {
        $this->ensureLoginIdentifierAccessor();

        $login = $this->resolveStringInput($request, Fortify::username());
        $password = $this->resolveStringInput($request, 'password');

        return ($this->authenticateUserAction)($login, $password);
    }

    private function ensureLoginIdentifierAccessor(): void
    {
        $model = UserKey::model();

        if (! $model->hasAttributeGetMutator(Fortify::username())) {
            throw new RuntimeException(sprintf('The user model [%s] must use the trait [ResolvesLoginIdentifier].', $model::class));
        }
    }

    private function resolveStringInput(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : '';
    }
}
