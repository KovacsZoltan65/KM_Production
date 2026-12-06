<?php

namespace App\Policies;

use App\Models\ItemInstance;
use App\Models\RepairRequest;
use App\Models\User;
use App\Policies\Concerns\RequiresRmaActor;

/** Global explicit permissions; customer ownership is a domain guard, not a user ACL. */
class RepairRequestPolicy
{
    use RequiresRmaActor;

    public function viewAny(User $user): bool
    {
        return $this->eligible($user) && $user->can('repair-requests.view');
    }

    public function view(User $user, RepairRequest $request): bool
    {
        return $request->exists && $this->viewAny($user);
    }

    public function create(User $user, ?ItemInstance $serial = null): bool
    {
        return $this->eligible($user) && $user->can('repair-requests.create')
            && ($serial === null || $serial->exists);
    }

    public function viewHistory(User $user, RepairRequest $request): bool
    {
        return $this->view($user, $request);
    }
}
