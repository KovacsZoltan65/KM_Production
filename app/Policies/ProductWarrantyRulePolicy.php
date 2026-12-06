<?php

namespace App\Policies;

use App\Models\ProductWarrantyRule;
use App\Models\User;
use App\Policies\Concerns\RequiresRmaActor;

class ProductWarrantyRulePolicy
{
    use RequiresRmaActor;

    public function viewAny(User $user): bool
    {
        return $this->eligible($user) && $user->can('repair-orders.view');
    }

    public function view(User $user, ProductWarrantyRule $rule): bool
    {
        return $rule->exists && $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->eligible($user) && $user->can('repair-orders.warranty');
    }
}
