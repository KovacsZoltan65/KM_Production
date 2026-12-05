<?php

namespace App\Repositories\Contracts;

use App\Models\Document;
use App\Models\Item;
use App\Models\ProductHandoverEvidence;
use App\Models\ProductWarrantyRule;
use App\Models\WarrantyAssessment;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/** Persistence only: services supply validated attributes and own authorization, audit and transactions. */
interface WarrantyRepositoryInterface
{
    public function itemForUpdate(int $id): ?Item;

    public function documentForUpdate(int $id): ?Document;

    public function latestRuleVersion(int $itemId): ?ProductWarrantyRule;

    public function latestAssessment(int $orderId): ?WarrantyAssessment;

    public function currentEvidence(int $serialId): ?ProductHandoverEvidence;

    public function evidenceSuccessor(int $evidenceId): ?ProductHandoverEvidence;

    /** @param array<string, mixed> $attributes */
    public function createRule(array $attributes): ProductWarrantyRule;

    /** Latest effective_from at or before the supplied business instant, in UTC. */
    public function findApplicableRule(int $itemId, CarbonInterface $at): ?ProductWarrantyRule;

    /** @param array<string, mixed> $attributes Corrections append a supersedes_evidence_id. */
    public function createEvidence(array $attributes): ProductHandoverEvidence;

    public function findEvidence(int $id): ?ProductHandoverEvidence;

    /** @return Collection<int, ProductHandoverEvidence> Entire history, including superseded evidence. */
    public function evidenceForSerial(int $itemInstanceId): Collection;

    /** @param array<string, mixed> $attributes */
    public function createAssessment(array $attributes): WarrantyAssessment;

    /** @return Collection<int, WarrantyAssessment> Ascending persisted version; no classification calculation. */
    public function assessmentsForOrder(int $orderId): Collection;
}
