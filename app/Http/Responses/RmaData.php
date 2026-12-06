<?php

namespace App\Http\Responses;

use App\Models\ProductHandoverEvidence;
use App\Models\ProductWarrantyRule;
use App\Models\RepairOrder;
use App\Models\RepairRequest;
use App\Models\RepairStatusHistory;
use App\Models\WarrantyAssessment;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/** Deliberate scalar projection; never traverse model relationships or private snapshots. */
final class RmaData
{
    /** @return array<string, mixed> */
    public static function record(Model $model): array
    {
        $fields = match (true) {
            $model instanceof RepairRequest => ['id', 'case_number', 'status', 'created_at'],
            $model instanceof RepairOrder => ['id', 'repair_request_item_id', 'work_order_number', 'execution_status', 'current_attempt_number', 'created_at'],
            $model instanceof RepairStatusHistory => ['id', 'repair_request_id', 'repair_order_id', 'repair_request_item_id', 'item_instance_id', 'state_dimension', 'from_state', 'to_state', 'occurred_at', 'reason', 'event_sequence'],
            $model instanceof ProductWarrantyRule => ['id', 'item_id', 'version', 'effective_from', 'duration_value', 'duration_unit', 'rule_reference', 'approved_at'],
            $model instanceof ProductHandoverEvidence => ['id', 'item_instance_id', 'recipient_customer_id', 'handed_over_at', 'handover_reference', 'evidence_document_id', 'verified_at', 'supersedes_evidence_id'],
            $model instanceof WarrantyAssessment => ['id', 'repair_order_id', 'item_instance_id', 'subject_item_id', 'version', 'classification', 'handover_evidence_id', 'product_warranty_rule_id', 'warranty_start', 'warranty_end', 'assessed_at', 'justification', 'is_override', 'override_reason'],
            default => throw new \LogicException('Unreviewed RMA response type.'),
        };
        $data = [];
        foreach ($fields as $field) {
            $value = $model->getAttribute($field);
            $data[$field] = match (true) {
                $value instanceof CarbonInterface => $value->toImmutable()->utc()->format('Y-m-d\\TH:i:s.uP'),
                $value instanceof \BackedEnum => $value->value,
                default => $value,
            };
        }

        return $data;
    }
}
