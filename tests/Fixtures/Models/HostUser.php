<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Fixtures\Models;

use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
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
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $login_identifier
 * @property ?CarbonInterface $email_verified_at
 * @property ?string $two_factor_secret
 * @property ?string $two_factor_recovery_codes
 * @property ?CarbonInterface $two_factor_confirmed_at
 */
class HostUser extends Authenticatable implements MustVerifyEmail, PasskeyUser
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
