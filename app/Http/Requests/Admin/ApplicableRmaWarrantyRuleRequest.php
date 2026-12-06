<?php

namespace App\Http\Requests\Admin;

use App\Models\ProductWarrantyRule;
use Illuminate\Support\Facades\Gate;

class ApplicableRmaWarrantyRuleRequest extends RmaRequest
{
    public function authorize(): bool
    {
        Gate::forUser($this->actor('repair-orders.view'))->authorize('viewAny', ProductWarrantyRule::class);

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'at' => ['required', 'date_format:'.self::TIMESTAMP],
        ];
    }
}
