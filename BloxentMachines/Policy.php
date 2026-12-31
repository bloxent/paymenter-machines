<?php

namespace Paymenter\Extensions\Servers\BloxentMachines;

use App\Models\User;

/** Who may see services in the admin area may see machines, who may change them may change these. */
class Policy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('admin.services.viewAny');
    }

    public function view(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user): bool
    {
        return $user->hasPermission('admin.services.update');
    }

    public function create(User $user): bool
    {
        return $this->update($user);
    }

    public function delete(User $user): bool
    {
        return $this->update($user);
    }
}
