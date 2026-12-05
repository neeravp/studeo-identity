<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Fixtures\Models;

use Database\Factories\HostUuidUserFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Studeo\Identity\Models\Concerns\HasProfile;
use Studeo\Identity\Models\Concerns\HasRoles;

/**
 * @property string $id
 * @property string $name
 * @property string $email
 */
class HostUuidUser extends Authenticatable
{
    /** @use HasFactory<HostUuidUserFactory> */
    use HasFactory, HasProfile, HasRoles, HasUuids;

    protected $table = 'users_uuid';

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

    protected static function newFactory(): HostUuidUserFactory
    {
        return HostUuidUserFactory::new();
    }
}
