<?php

namespace App\Policies;

use App\Models\RepairOrder;
use App\Models\User;
use App\Models\WarrantyAssessment;
use App\Policies\Concerns\RequiresRmaActor;
use Illuminate\Support\Facades\Gate;

class WarrantyAssessmentPolicy
{
    use RequiresRmaActor;

    public function viewAny(User $user, RepairOrder $order): bool
    {
        $request = $order->repairRequestItem?->repairRequest;

        return $this->eligible($user) && $request !== null
            && Gate::forUser($user)->allows('view', $order)
            && Gate::forUser($user)->allows('view', $request);
    }

    public function view(User $user, WarrantyAssessment $assessment): bool
    {
        $order = $assessment->repairOrder;

        return $assessment->exists && $order !== null && $this->viewAny($user, $order);
    }

    public function create(User $user, RepairOrder $order): bool
    {
        return $this->viewAny($user, $order) && $user->can('repair-orders.warranty');
    }

    public function override(User $user, RepairOrder $order): bool
    {
        return $this->create($user, $order) && $user->can('repair-orders.warranty-override');
    }
}
