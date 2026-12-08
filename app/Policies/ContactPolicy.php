<?php

namespace App\Policies;

use App\Models\Contact;
use App\Models\User;

class ContactPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function view(User $user, Contact $model): bool
    {
        return $user->id === $model->user_id;
    }

    public function update(User $user, Contact $model): bool
    {
        return $user->id === $model->user_id;
    }

    public function delete(User $user, Contact $model): bool
    {
        return $user->id === $model->user_id;
    }
}
