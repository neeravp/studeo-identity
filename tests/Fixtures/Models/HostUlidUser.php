<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Fixtures\Models;

use Database\Factories\HostUlidUserFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Studeo\Identity\Models\Concerns\HasProfile;
use Studeo\Identity\Models\Concerns\HasRoles;

/**
 * @property string $id
 * @property string $name
 * @property string $email
 */
class HostUlidUser extends Authenticatable
{
    /** @use HasFactory<HostUlidUserFactory> */
    use HasFactory, HasProfile, HasRoles, HasUlids;

    protected $table = 'users_ulid';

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

    protected static function newFactory(): HostUlidUserFactory
    {
        return HostUlidUserFactory::new();
    }
}
