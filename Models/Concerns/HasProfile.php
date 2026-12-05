<?php

declare(strict_types=1);

namespace Studeo\Identity\Models\Concerns;

use Illuminate\Database\Eloquent\Relations\HasOne;
use Studeo\Identity\Models\UserProfile;

trait HasProfile
{
    /**
     * @return HasOne<UserProfile, $this>
     */
    public function profile(): HasOne
    {
        return $this->hasOne(UserProfile::class, 'user_id');
    }
}
