<?php

namespace App\Policies;

use App\Models\RepairOrder;
use App\Models\User;
use App\Policies\Concerns\RequiresRmaActor;

class RepairOrderPolicy
{
    use RequiresRmaActor;

    public function viewAny(User $user): bool
    {
        return $this->eligible($user) && $user->can('repair-orders.view');
    }

    public function view(User $user, RepairOrder $order): bool
    {
        return $order->exists && $this->viewAny($user);
    }

    public function viewHistory(User $user, RepairOrder $order): bool
    {
        return $this->view($user, $order);
    }
}
