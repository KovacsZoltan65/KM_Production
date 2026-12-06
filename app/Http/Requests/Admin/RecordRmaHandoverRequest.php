<?php

namespace App\Http\Requests\Admin;

use App\Models\ProductHandoverEvidence;
use Illuminate\Support\Facades\Gate;

class RecordRmaHandoverRequest extends RmaRequest
{
    public function authorize(): bool
    {
        Gate::forUser($this->actor('repair-orders.warranty'))->authorize('create', ProductHandoverEvidence::class);

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'idempotency_key' => $this->keyRules(),
            'recipient_customer_id' => ['required', 'integer', 'exists:customers,id'],
            'handed_over_at' => ['required', 'date_format:'.self::TIMESTAMP],
            'handover_reference' => ['required', 'string', 'max:128', function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && strlen($value) > 128) {
                    $fail(__('rma.validation.reference_bytes'));
                }
            }],
            'evidence_document_id' => ['required', 'integer', 'exists:documents,id'],
            'supersedes_evidence_id' => ['nullable', 'integer', 'exists:product_handover_evidences,id'],
        ];
    }
}
