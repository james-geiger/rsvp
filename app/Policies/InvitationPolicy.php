<?php

namespace App\Policies;

use App\Models\Invitation;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class InvitationPolicy
{
    public function view(User $user, Invitation $invitation): Response
    {
        return ($user->id === $invitation->event->user_id)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function update(User $user, Invitation $invitation): Response
    {
        return ($user->id === $invitation->event->user_id)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function delete(User $user, Invitation $invitation): Response
    {
        return ($user->id === $invitation->event->user_id)
            ? Response::allow()
            : Response::denyAsNotFound();
    }
}
