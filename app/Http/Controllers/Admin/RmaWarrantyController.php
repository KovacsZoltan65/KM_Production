<?php

namespace App\Http\Controllers\Admin;

use App\Enums\WarrantyClassification;
use App\Enums\WarrantyDurationUnit;
use App\Http\Requests\Admin\ApplicableRmaWarrantyRuleRequest;
use App\Http\Requests\Admin\AssessRmaWarrantyRequest;
use App\Http\Requests\Admin\PublishRmaWarrantyRuleRequest;
use App\Http\Requests\Admin\RecordRmaHandoverRequest;
use App\Http\Responses\RmaData;
use App\Models\Item;
use App\Models\ItemInstance;
use App\Models\ProductHandoverEvidence;
use App\Models\RepairOrder;
use App\Models\WarrantyAssessment;
use Illuminate\Http\JsonResponse;

class RmaWarrantyController extends RmaController
{
    public function publishRule(PublishRmaWarrantyRuleRequest $request): JsonResponse
    {
        $data = $request->validated();

        return response()->json(['data' => $this->service->publishRule($data['idempotency_key'], (int) $data['item_id'],
            $request->timestamp('effective_from'), (int) $data['duration_value'], WarrantyDurationUnit::from($data['duration_unit']), $data['rule_reference'])]);
    }

    public function applicableRule(ApplicableRmaWarrantyRuleRequest $request, Item $item): JsonResponse
    {
        $rule = $this->service->applicableRule($item->id, $request->timestamp('at'));

        return response()->json(['data' => $rule === null ? null : RmaData::record($rule)]);
    }

    public function recordHandover(RecordRmaHandoverRequest $request, ItemInstance $serial): JsonResponse
    {
        $data = $request->validated();

        return response()->json(['data' => $this->service->recordHandover($data['idempotency_key'], $serial->id,
            (int) $data['recipient_customer_id'], $request->timestamp('handed_over_at'), $data['handover_reference'],
            (int) $data['evidence_document_id'], $request->optionalId('supersedes_evidence_id'))]);
    }

    public function handoverHistory(ItemInstance $serial): JsonResponse
    {
        $this->authorize('viewAny', ProductHandoverEvidence::class);

        return response()->json(['data' => $this->service->handoverHistory($serial->id)->map(RmaData::record(...))->all()]);
    }

    public function assessWarranty(AssessRmaWarrantyRequest $request, RepairOrder $order): JsonResponse
    {
        $data = $request->validated();

        return response()->json(['data' => $this->service->assessWarranty($data['idempotency_key'], $order->id,
            WarrantyClassification::from($data['classification']), $data['justification'],
            $request->optionalId('handover_evidence_id'), $request->optionalId('product_warranty_rule_id'),
            $data['override_reason'] ?? null, $request->optionalId('override_document_id'))]);
    }

    public function assessmentHistory(RepairOrder $order): JsonResponse
    {
        $this->authorize('viewAny', [WarrantyAssessment::class, $order]);

        return response()->json(['data' => $this->service->assessmentHistory($order->id)->map(RmaData::record(...))->all()]);
    }
}
