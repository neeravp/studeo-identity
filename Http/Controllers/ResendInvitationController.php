<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\ResendInvitationAction;
use Studeo\Identity\Exceptions\InvitationNotPendingException;
use Studeo\Identity\Exceptions\InvitationsUnavailableException;
use Studeo\Identity\Support\UserKey;

final class ResendInvitationController
{
    public function __invoke(Authenticatable $actor, ResendInvitationAction $resend, string $user): Response
    {
        $userModel = UserKey::findOrFail($user);

        try {
            $resend($actor, $userModel);
        } catch (InvitationNotPendingException) {
            throw ValidationException::withMessages([
                'invitation' => ['The invitation is not pending.'],
            ]);
        } catch (InvitationsUnavailableException $e) {
            abort(501, $e->getMessage());
        }

        return response()->noContent();
    }
}
