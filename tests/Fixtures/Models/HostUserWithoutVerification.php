<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Fixtures\Models;

use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Studeo\Identity\Models\Concerns\HasProfile;
use Studeo\Identity\Models\Concerns\HasRoles;
use Studeo\Identity\Models\Concerns\ResolvesLoginIdentifier;

/**
 * Host user test fixture of a host that does not verify email addresses: the model does not
 * implement `MustVerifyEmail`, so `email_verified_at` stays empty for everybody.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $login_identifier
 * @property ?CarbonInterface $email_verified_at
 */
class HostUserWithoutVerification extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasProfile, HasRoles, Notifiable, PasskeyAuthenticatable, ResolvesLoginIdentifier, TwoFactorAuthenticatable;

    public function getForeignKey(): string
    {
        return 'user_id';
    }

    protected $table = 'users';

    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }
}
