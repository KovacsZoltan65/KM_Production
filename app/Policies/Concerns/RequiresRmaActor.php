<?php

namespace App\Policies\Concerns;

use App\Models\User;
use Carbon\CarbonImmutable;

trait RequiresRmaActor
{
    private function eligible(User $user): bool
    {
        $employee = $user->employee()->first();

        return $employee !== null && $employee->is_active
            && ($employee->left_at === null || $employee->left_at->gt(CarbonImmutable::now('UTC')));
    }
}
