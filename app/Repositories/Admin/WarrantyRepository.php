<?php

namespace App\Repositories\Admin;

use App\Models\Document;
use App\Models\Item;
use App\Models\ProductHandoverEvidence;
use App\Models\ProductWarrantyRule;
use App\Models\WarrantyAssessment;
use App\Repositories\Contracts\WarrantyRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class WarrantyRepository implements WarrantyRepositoryInterface
{
    public function itemForUpdate(int $id): ?Item
    {
        $this->requireTransaction();

        return Item::query()->lockForUpdate()->find($id);
    }

    public function documentForUpdate(int $id): ?Document
    {
        $this->requireTransaction();

        return Document::query()->lockForUpdate()->find($id);
    }

    public function latestRuleVersion(int $itemId): ?ProductWarrantyRule
    {
        $this->requireTransaction();

        return ProductWarrantyRule::query()->where('item_id', $itemId)->orderByDesc('version')->lockForUpdate()->first();
    }

    public function latestAssessment(int $orderId): ?WarrantyAssessment
    {
        $this->requireTransaction();

        return WarrantyAssessment::query()->where('repair_order_id', $orderId)->orderByDesc('version')->lockForUpdate()->first();
    }

    public function currentEvidence(int $serialId): ?ProductHandoverEvidence
    {
        // A locking/current read also sees predecessors superseded by a just-committed peer.
        $this->requireTransaction();

        return ProductHandoverEvidence::query()->where('item_instance_id', $serialId)
            ->whereDoesntHave('supersedingEvidence', fn ($query) => $query->lockForUpdate())
            ->orderByDesc('handed_over_at')->orderByDesc('id')->lockForUpdate()->first();
    }

    public function evidenceSuccessor(int $evidenceId): ?ProductHandoverEvidence
    {
        $this->requireTransaction();

        return ProductHandoverEvidence::query()->where('supersedes_evidence_id', $evidenceId)->lockForUpdate()->first();
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('RMA locking reads require a caller-owned transaction.');
        }
    }

    /** @param array<string, mixed> $attributes */
    public function createRule(array $attributes): ProductWarrantyRule
    {
        return $this->insert(new ProductWarrantyRule, $attributes, [
            'item_id', 'version', 'effective_from', 'duration_value', 'duration_unit',
            'rule_reference', 'approved_by', 'approved_at', 'command_id', 'created_at',
        ]);
    }

    public function findApplicableRule(int $itemId, CarbonInterface $at): ?ProductWarrantyRule
    {
        return ProductWarrantyRule::query()->where('item_id', $itemId)
            ->where('effective_from', '<=', $at->copy()->utc()->format('Y-m-d H:i:s.u'))
            ->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate())
            ->orderByDesc('effective_from')->first();
    }

    /** @param array<string, mixed> $attributes */
    public function createEvidence(array $attributes): ProductHandoverEvidence
    {
        return $this->insert(new ProductHandoverEvidence, $attributes, [
            'item_instance_id', 'recipient_customer_id', 'handed_over_at', 'handover_reference',
            'evidence_document_id', 'verified_by', 'verified_at', 'supersedes_evidence_id',
            'command_id', 'created_at',
        ]);
    }

    public function findEvidence(int $id): ?ProductHandoverEvidence
    {
        return ProductHandoverEvidence::query()->find($id);
    }

    /** @return Collection<int, ProductHandoverEvidence> */
    public function evidenceForSerial(int $itemInstanceId): Collection
    {
        return ProductHandoverEvidence::query()->where('item_instance_id', $itemInstanceId)->orderBy('id')->get();
    }

    /** @param array<string, mixed> $attributes */
    public function createAssessment(array $attributes): WarrantyAssessment
    {
        return $this->insert(new WarrantyAssessment, $attributes, [
            'repair_order_id', 'item_instance_id', 'subject_item_id', 'version', 'classification',
            'handover_evidence_id', 'product_warranty_rule_id', 'rule_snapshot', 'warranty_start',
            'warranty_end', 'assessed_by', 'assessed_at', 'justification', 'is_override',
            'override_reason', 'command_id', 'created_at',
        ]);
    }

    /** @return Collection<int, WarrantyAssessment> */
    public function assessmentsForOrder(int $orderId): Collection
    {
        return WarrantyAssessment::query()->where('repair_order_id', $orderId)->orderBy('version')->get();
    }

    /**
     * @template TModel of Model
     *
     * @param  TModel  $record
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $columns
     * @return TModel
     */
    private function insert(Model $record, array $attributes, array $columns): Model
    {
        if (array_diff(array_keys($attributes), $columns) !== []) {
            throw new \InvalidArgumentException('Unsupported RMA persistence attributes.');
        }

        foreach ($attributes as $column => $value) {
            $record->setAttribute($column, $value);
        }

        if (! $record->save()) {
            throw new \RuntimeException('RMA record was not persisted.');
        }

        return $record->refresh();
    }
}
