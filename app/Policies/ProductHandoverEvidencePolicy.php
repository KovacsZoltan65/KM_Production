<?php

namespace App\Policies;

use App\Models\ItemInstance;
use App\Models\ProductHandoverEvidence;
use App\Models\User;
use App\Policies\Concerns\RequiresRmaActor;

class ProductHandoverEvidencePolicy
{
    use RequiresRmaActor;

    public function viewAny(User $user): bool
    {
        return $this->eligible($user) && $user->can('repair-orders.view') && $user->can('documents.view');
    }

    public function view(User $user, ProductHandoverEvidence $evidence): bool
    {
        return $evidence->exists && $this->viewAny($user);
    }

    public function create(User $user, ?ItemInstance $serial = null): bool
    {
        return $this->eligible($user) && $user->can('repair-orders.warranty') && $user->can('documents.view')
            && ($serial === null || $serial->exists);
    }

    /** Authorizes an appended correction, never an update of the predecessor. */
    public function correct(User $user, ProductHandoverEvidence $evidence): bool
    {
        return $evidence->exists && $this->create($user);
    }
}
