<?php

namespace App\Policies;

use App\Models\Counter;
use App\Models\User;

class CounterPolicy
{
    public function update(User $user, Counter $counter): bool
    {
        return $user->id === $counter->user_id;
    }

    public function delete(User $user, Counter $counter): bool
    {
        return $user->id === $counter->user_id;
    }
}
