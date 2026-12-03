<?php

namespace App\Repositories\Contracts;

use App\Models\RepairStatusHistory;
use Illuminate\Database\Eloquent\Collection;

/** Persistence only: services supply validated attributes and own authorization, audit and transactions. */
interface RepairStatusHistoryRepositoryInterface
{
    /** @param array<string, mixed> $attributes */
    public function append(array $attributes): RepairStatusHistory;

    /** @return Collection<int, RepairStatusHistory> */
    public function forRequest(int $requestId): Collection;

    /** @return Collection<int, RepairStatusHistory> */
    public function forOrder(int $orderId): Collection;
}
