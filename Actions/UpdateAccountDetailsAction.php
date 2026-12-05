<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Studeo\Identity\Data\UpdateAccountDetailsInput;
use Studeo\Identity\Events\EmailChangeRequested;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Notifications\EmailChangeConfirmNotification;
use Studeo\Identity\Notifications\EmailChangeRequestedNotification;
use Studeo\Identity\Rules\EmailRules;
use Studeo\Identity\Support\EmailChangeLinks;

final class UpdateAccountDetailsAction
{
    public function __construct(private readonly EmailChangeLinks $links) {}

    public function __invoke(Authenticatable $actor, Model $user, UpdateAccountDetailsInput $input): void
    {
        Gate::forUser($actor)->authorize('identity.update-account-details', $user);

        $normalized = $this->normalizeInput($input);
        $this->validateInput($normalized, $user);

        $emailChanged = $this->hasEmailChanged($user, $normalized);

        $change = DB::transaction(fn (): ?PendingEmailChange => $this->persist($user, $normalized, $emailChanged));

        if ($change !== null) {
            $this->announce($user, $change);
        }
    }

    /**
     * @return array<string, string>
     */
    private function normalizeInput(UpdateAccountDetailsInput $input): array
    {
        $data = [];

        if ($input->name !== null) {
            $data['name'] = trim($input->name);
        }

        if ($input->email !== null) {
            $data['email'] = EmailRules::normalize($input->email);
        }

        return $data;
    }

    /**
     * @param  array<string, string>  $data
     */
    private function validateInput(array $data, Model $user): void
    {
        Validator::make($data, [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', ...EmailRules::forUser($user)],
        ])->validate();
    }

    /**
     * @param  array<string, string>  $normalized
     */
    private function hasEmailChanged(Model $user, array $normalized): bool
    {
        if (! isset($normalized['email'])) {
            return false;
        }

        return $normalized['email'] !== (string) $user->getAttribute('email');
    }

    /**
     * @param  array<string, string>  $normalized
     */
    private function persist(Model $user, array $normalized, bool $emailChanged): ?PendingEmailChange
    {
        if (isset($normalized['name'])) {
            $user->forceFill(['name' => $normalized['name']])->save();
        }

        if (! $emailChanged) {
            return null;
        }

        $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->first();
        PendingEmailChange::query()->pending()->forUser($user)->delete();

        return PendingEmailChange::create([
            'user_id' => $user->getKey(),
            'new_email' => $normalized['email'],
            'old_email' => (string) $user->getAttribute('email'),
            'requested_at' => now(),
        ]);
    }

    private function announce(Model $user, PendingEmailChange $change): void
    {
        Notification::route('mail', $change->new_email)
            ->notify(new EmailChangeConfirmNotification($this->links->confirmUrl($change->id)));
        Notification::route('mail', $change->old_email)
            ->notify(new EmailChangeRequestedNotification($change->new_email, $this->links->cancelUrl($change->id)));

        event(new EmailChangeRequested($user->getKey(), $change->old_email, $change->new_email));
    }
}
