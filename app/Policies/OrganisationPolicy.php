<?php

namespace App\Policies;

use App\Models\Organisation;
use App\Models\User;

class OrganisationPolicy
{
    public function view(User $user, Organisation $organisation): bool
    {
        return $this->active($user, $organisation) && $user->isMemberOf($organisation);
    }

    public function sync(User $user, Organisation $organisation): bool
    {
        return $this->active($user, $organisation) && $user->isMemberOf($organisation);
    }

    public function invite(User $user, Organisation $organisation): bool
    {
        return $this->active($user, $organisation) && $user->isOrganisationAdmin($organisation);
    }

    public function manageXeroConnection(User $user, Organisation $organisation): bool
    {
        return $this->active($user, $organisation) && $user->isOrganisationAdmin($organisation);
    }

    public function manageDocuments(User $user, Organisation $organisation): bool
    {
        return $this->active($user, $organisation) && $user->isMemberOf($organisation);
    }

    public function manageInboundEmail(User $user, Organisation $organisation): bool
    {
        return $this->active($user, $organisation) && $user->isOrganisationAdmin($organisation);
    }

    public function manageMcpAccess(User $user, Organisation $organisation): bool
    {
        return $this->active($user, $organisation) && $user->isOrganisationAdmin($organisation);
    }

    public function updateReviews(User $user, Organisation $organisation): bool
    {
        return $this->active($user, $organisation) && $user->isMemberOf($organisation);
    }

    /** Suspending either one in the admin area removes every ability. */
    private function active(User $user, Organisation $organisation): bool
    {
        return ! $user->isSuspended() && ! $organisation->isSuspended();
    }
}
