<?php

namespace App\Policies;

use App\Models\Household;
use App\Models\User;

class HouseholdPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function view(User $user, Household $model): bool
    {
        return $user->id === $model->user_id;
    }

    public function update(User $user, Household $model): bool
    {
        return $user->id === $model->user_id;
    }

    public function delete(User $user, Household $model): bool
    {
        return $user->id === $model->user_id;
    }
}
