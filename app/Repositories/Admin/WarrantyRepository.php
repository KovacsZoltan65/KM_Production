<?php

namespace App\Repositories\Admin;

use App\Models\ProductHandoverEvidence;
use App\Models\ProductWarrantyRule;
use App\Models\WarrantyAssessment;
use App\Repositories\Contracts\WarrantyRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

final class WarrantyRepository implements WarrantyRepositoryInterface
{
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
