<?php

namespace App\Policies;

use App\Models\Household;
use App\Models\User;
use Illuminate\Auth\Access\Response;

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

    public function view(User $user, Household $model): Response
    {
        return ($user->id === $model->user_id)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function update(User $user, Household $model): Response
    {
        return ($user->id === $model->user_id)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function delete(User $user, Household $model): Response
    {
        return ($user->id === $model->user_id)
            ? Response::allow()
            : Response::denyAsNotFound();
    }
}
