<?php

namespace App\Policies;

use App\Models\FollowUpContact;
use App\Models\User;

/** Lo que pasó con cada contacto de seguimiento: lo anotan recepción y administración. No se edita ni se borra. */
class FollowUpContactPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->managesAllAgendas();
    }

    public function create(User $user): bool
    {
        return $user->managesAllAgendas();
    }

    public function update(User $user, FollowUpContact $contact): bool
    {
        return false;
    }

    public function delete(User $user, FollowUpContact $contact): bool
    {
        return false;
    }
}
