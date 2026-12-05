<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Studeo\Identity\Rules\EmailRules;
use Studeo\Identity\Support\Availability;
use Studeo\Identity\Support\AvailabilityLimit;
use Studeo\Identity\Support\PublicAction;

#[PublicAction('Tells a guest at registration, or a signed-in user in a form, whether an email address is taken, for live feedback; it is limited and writes nothing.')]
final readonly class CheckEmailAvailabilityAction
{
    public function __construct(
        private AvailabilityLimit $limit,
    ) {}

    /**
     * Answers with the rules that save the address (so the answer cannot differ from the Action that saves it); for a signed-in user, whose own address is `unchanged`, pass the user.
     */
    public function __invoke(string $email, ?Model $user = null): Availability
    {
        $this->limit->consume();
        $address = EmailRules::normalize($email);
        $validator = Validator::make(['email' => $address], ['email' => $user === null ? EmailRules::forNewUser() : EmailRules::forUser($user)]);
        $validator->fails();

        return $this->answer(array_keys($validator->failed()['email'] ?? []), $address, $user);
    }

    /**
     * @param  list<string>  $failed
     */
    private function answer(array $failed, string $address, ?Model $user): Availability
    {
        return match (true) {
            $failed === [] => $this->ofValid($address, $user),
            $failed === ['Unique'] => Availability::Taken,
            default => Availability::InvalidFormat,
        };
    }

    private function ofValid(string $address, ?Model $user): Availability
    {
        $own = $user === null ? null : EmailRules::normalize((string) $user->getAttribute('email'));

        return $address === $own ? Availability::Unchanged : Availability::Available;
    }
}
