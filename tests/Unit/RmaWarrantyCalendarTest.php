<?php

use App\Enums\WarrantyDurationUnit;
use App\Services\Admin\RmaWarrantyCalendar;
use Carbon\CarbonImmutable;

it('uses a single immutable UTC calendar operation without overflow', function (string $start, int $duration, WarrantyDurationUnit $unit, string $expected): void {
    $calendar = new RmaWarrantyCalendar;
    $handover = CarbonImmutable::parse($start.' 10:30:00.123456', 'UTC');
    $expiration = $calendar->expiration($handover, $duration, $unit);
    expect($expiration->format('Y-m-d H:i:s.u'))->toBe($expected.' 10:30:00.123456')
        ->and($handover->format('Y-m-d'))->toBe($start)
        ->and($calendar->contains($expiration->subMicrosecond(), $handover, $expiration))->toBeTrue()
        ->and($calendar->contains($expiration, $handover, $expiration))->toBeTrue()
        ->and($calendar->contains($expiration->addMicrosecond(), $handover, $expiration))->toBeFalse()
        ->and($calendar->contains($handover->subMicrosecond(), $handover, $expiration))->toBeFalse();
})->with([
    ['2026-01-31', 1, WarrantyDurationUnit::Month, '2026-02-28'],
    ['2028-01-31', 1, WarrantyDurationUnit::Month, '2028-02-29'],
    ['2024-02-29', 1, WarrantyDurationUnit::Year, '2025-02-28'],
    ['2026-08-31', 6, WarrantyDurationUnit::Month, '2027-02-28'],
    ['2026-12-03', 2, WarrantyDurationUnit::Year, '2028-12-03'],
    ['2028-02-28', 1, WarrantyDurationUnit::Day, '2028-02-29'],
]);
