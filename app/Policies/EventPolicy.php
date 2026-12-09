<?php

namespace App\Policies;

use App\Models\Event;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class EventPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function view(User $user, Event $event): Response
    {
        return ($user->id === $event->user_id)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function update(User $user, Event $event): Response
    {
        return ($user->id === $event->user_id)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function delete(User $user, Event $event): Response
    {
        return ($user->id === $event->user_id)
            ? Response::allow()
            : Response::denyAsNotFound();
    }
}
