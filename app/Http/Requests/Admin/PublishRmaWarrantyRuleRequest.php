<?php

namespace App\Http\Requests\Admin;

use App\Enums\WarrantyDurationUnit;
use App\Models\ProductWarrantyRule;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class PublishRmaWarrantyRuleRequest extends RmaRequest
{
    public function authorize(): bool
    {
        Gate::forUser($this->actor('repair-orders.warranty'))->authorize('create', ProductWarrantyRule::class);

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'idempotency_key' => $this->keyRules(),
            'item_id' => ['required', 'integer', 'exists:items,id'],
            'effective_from' => ['required', 'date_format:'.self::TIMESTAMP],
            'duration_value' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'duration_unit' => ['required', Rule::enum(WarrantyDurationUnit::class)],
            'rule_reference' => ['required', 'string'],
        ];
    }
}
