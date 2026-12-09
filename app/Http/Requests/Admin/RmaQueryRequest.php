<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Query context is validated here and authorized independently by the query Service. */
final class RmaQueryRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        // Query-specific restoration: generic TrimStrings must not change a serial search identity.
        // Do not change middleware or the established mutation input-normalization contract.
        parse_str((string) $this->server('QUERY_STRING', ''), $query);
        if (array_key_exists('search', $query)) {
            $this->merge(['search' => $query['search']]);
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $kind = $this->route('query');
        $contexts = match ($kind) {
            'customers' => ['case_open', 'handover_record'],
            'items' => ['rule_publish', 'rule_read'],
            'serials' => ['case_open', 'handover_record', 'handover_history', 'handover_correct'],
            'documents' => ['handover_record', 'handover_correct', 'assessment', 'override'],
            default => [],
        };
        $customer = $kind === 'serials' && $this->input('context') === 'case_open';
        $serial = $kind === 'corrections' || ($kind === 'documents' && in_array($this->input('context'), ['handover_record', 'handover_correct'], true));
        $order = $kind === 'documents' && in_array($this->input('context'), ['assessment', 'override'], true);
        $evidence = $kind === 'documents' && $this->input('context') === 'handover_correct';

        return [
            'search' => ['nullable', 'string', 'max:128'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'per_page' => ['sometimes', 'integer', Rule::in([10, 25, 50, 100])],
            'context' => $contexts === [] ? ['prohibited'] : ['required', Rule::in($contexts)],
            'customer_id' => $customer ? ['required', 'integer', 'min:1', 'max:2147483647'] : ['prohibited'],
            'serial_id' => $serial ? ['required', 'integer', 'min:1', 'max:2147483647'] : ['prohibited'],
            'order_id' => $order ? ['required', 'integer', 'min:1', 'max:2147483647'] : ['prohibited'],
            'evidence_id' => $evidence ? ['required', 'integer', 'min:1', 'max:2147483647'] : ['prohibited'],
        ];
    }
}
