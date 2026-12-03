<?php

namespace App\Repositories\Contracts;

use App\Models\ActiveRepairClaim;
use App\Models\RepairOrder;
use App\Models\RepairRequest;
use App\Models\RepairRequestItem;
use Illuminate\Database\Eloquent\Collection;

/** Persistence only: services supply validated attributes and own authorization, audit and transactions. */
interface RepairCaseRepositoryInterface
{
    /** @param array<string, mixed> $attributes */
    public function createRequest(array $attributes): RepairRequest;

    public function findRequest(int $id): ?RepairRequest;

    /** Requires a caller-owned transaction. */
    public function findRequestForUpdate(int $id): ?RepairRequest;

    /** @param array<string, mixed> $attributes */
    public function createMember(array $attributes): RepairRequestItem;

    public function findMember(int $id): ?RepairRequestItem;

    /** @return Collection<int, RepairRequestItem> */
    public function membersForRequest(int $requestId): Collection;

    /** @param array<string, mixed> $attributes */
    public function createOrder(array $attributes): RepairOrder;

    public function findOrder(int $id): ?RepairOrder;

    public function orderForMember(int $memberId): ?RepairOrder;

    /** Requires a caller-owned transaction. */
    public function findOrderForUpdate(int $id): ?RepairOrder;

    public function findActiveClaim(int $itemInstanceId): ?ActiveRepairClaim;

    /** Requires a caller-owned transaction; never acquires or releases a claim. */
    public function findActiveClaimForUpdate(int $itemInstanceId): ?ActiveRepairClaim;
}
