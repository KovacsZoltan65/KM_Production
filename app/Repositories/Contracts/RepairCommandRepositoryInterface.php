<?php

namespace App\Repositories\Contracts;

use App\Models\RepairCommand;
use Carbon\CarbonInterface;

/** Persistence only: services supply validated attributes and own authorization, audit and transactions. */
interface RepairCommandRepositoryInterface
{
    public function find(int $id): ?RepairCommand;

    public function findByIdentity(string $commandType, string $idempotencyKey): ?RepairCommand;

    /** @param array<string, mixed> $attributes Validated binary identity, hash, actor and timestamps. */
    public function create(array $attributes): RepairCommand;

    /** @param array<array-key, mixed> $resultSnapshot */
    public function complete(int $id, ?string $resultType, ?int $resultId, array $resultSnapshot, CarbonInterface $completedAt): RepairCommand;
}
