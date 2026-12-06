<?php

namespace App\Http\Requests\Admin;

use App\Enums\WarrantyClassification;
use App\Models\RepairOrder;
use App\Models\WarrantyAssessment;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class AssessRmaWarrantyRequest extends RmaRequest
{
    public function authorize(): bool
    {
        $actor = $this->actor('repair-orders.warranty');
        $order = $this->route('order');
        abort_unless($order instanceof RepairOrder, 404);
        Gate::forUser($actor)->authorize('create', [WarrantyAssessment::class, $order]);
        if ($this->filled('override_reason') || $this->filled('override_document_id')) {
            Gate::forUser($actor)->authorize('override', [WarrantyAssessment::class, $order]);
        }
        if ($this->filled('handover_evidence_id') || $this->filled('override_document_id')) {
            Gate::forUser($actor)->authorize('documents.view');
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'idempotency_key' => $this->keyRules(),
            'classification' => ['required', Rule::enum(WarrantyClassification::class)],
            'justification' => ['required', 'string'],
            'handover_evidence_id' => ['nullable', 'integer', 'exists:product_handover_evidences,id'],
            'product_warranty_rule_id' => ['nullable', 'integer', 'exists:product_warranty_rules,id'],
            'override_reason' => ['nullable', 'required_with:override_document_id', 'string'],
            'override_document_id' => ['nullable', 'required_with:override_reason', 'integer', 'exists:documents,id'],
        ];
    }
}
