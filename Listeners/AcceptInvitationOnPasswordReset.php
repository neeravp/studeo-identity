<?php

declare(strict_types=1);

namespace Studeo\Identity\Listeners;

use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Studeo\Identity\Models\UserProfile;

final class AcceptInvitationOnPasswordReset
{
    public function handle(PasswordReset $event): void
    {
        $user = $event->user;

        if (! $user instanceof Model) {
            return;
        }

        $profile = UserProfile::query()->where('user_id', $user->getKey())->first();

        if ($this->shouldIgnore($profile)) {
            return;
        }

        $this->acceptInvitationAndVerifyEmail($user, $profile);
    }

    private function shouldIgnore(?UserProfile $profile): bool
    {
        return $profile === null
            || $profile->invited_at === null
            || $profile->invitation_accepted_at !== null
            || $profile->isSuspended();
    }

    private function acceptInvitationAndVerifyEmail(Model $user, UserProfile $profile): void
    {
        DB::transaction(function () use ($user, $profile) {
            $timestamp = now();

            $profile->forceFill([
                'invitation_accepted_at' => $timestamp,
            ])->save();

            if ($user->getAttribute('email_verified_at') === null) {
                $user->forceFill([
                    'email_verified_at' => $timestamp,
                ])->save();
            }
        });
    }
}
