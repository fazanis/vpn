<?php

namespace App\Policies;

use App\Models\Devise;
use App\Models\User;

class DevisePolicy
{
    public function delete(User $user, Devise $devise): bool
    {
        return (int) $devise->user_id === $user->id;
    }
}
