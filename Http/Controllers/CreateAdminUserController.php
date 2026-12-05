<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\CreateUserAction;
use Studeo\Identity\Data\AdminUserData;
use Studeo\Identity\Exceptions\InvitationsUnavailableException;
use Studeo\Identity\Exceptions\OwnerRoleException;
use Studeo\Identity\Exceptions\RoleNotFoundException;
use Studeo\Identity\Http\Requests\CreateUserRequest;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;

final class CreateAdminUserController
{
    public function __invoke(CreateUserRequest $request, CreateUserAction $createUser): JsonResponse
    {
        $actor = $request->user();
        if ($actor === null) {
            throw new AuthenticationException;
        }

        try {
            $user = $createUser($actor, $request->toInput());
        } catch (OwnerRoleException|RoleNotFoundException) {
            throw ValidationException::withMessages([
                'roles' => ['The selected roles are invalid.'],
            ]);
        } catch (InvitationsUnavailableException $e) {
            abort(501, $e->getMessage());
        }

        return response()->json($this->toAdminUserData($user), 201);
    }

    private function toAdminUserData(Model $user): AdminUserData
    {
        $profile = UserProfile::query()->where('user_id', $user->getKey())->first();
        $username = $profile?->username ?? '';

        /** @var list<string> $roles */
        $roles = Role::query()
            ->whereHas('users', fn ($query) => $query->whereKey($user->getKey()))
            ->orderBy('slug')
            ->pluck('slug')
            ->all();

        return new AdminUserData(
            id: (string) $user->getKey(),
            name: (string) $user->getAttribute('name'),
            username: $username,
            email: (string) $user->getAttribute('email'),
            roles: $roles,
            invitationStatus: 'pending',
        );
    }
}
