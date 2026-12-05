<?php

namespace App\Services\Admin;

use App\Enums\WarrantyDurationUnit;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Decision support only; never assigns a warranty classification. */
class RmaWarrantyCalendar
{
    public function expiration(CarbonInterface $handover, int $duration, WarrantyDurationUnit $unit): CarbonImmutable
    {
        if ($duration < 1) {
            throw new \InvalidArgumentException('Positive explicit warranty duration required.');
        }
        $start = CarbonImmutable::instance($handover)->utc();

        return match ($unit) {
            WarrantyDurationUnit::Day => $start->addDays($duration),
            WarrantyDurationUnit::Month => $start->addMonthsNoOverflow($duration),
            WarrantyDurationUnit::Year => $start->addYearsNoOverflow($duration),
        };
    }

    public function contains(CarbonInterface $at, CarbonInterface $start, CarbonInterface $end): bool
    {
        return $at->greaterThanOrEqualTo($start) && $at->lessThanOrEqualTo($end);
    }
}
