<?php

namespace App\Http\Requests\Admin;

use App\Models\RepairRequest;
use Illuminate\Support\Facades\Gate;

class OpenRmaCaseRequest extends RmaRequest
{
    public function authorize(): bool
    {
        Gate::forUser($this->actor('repair-requests.create'))->authorize('create', RepairRequest::class);

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'idempotency_key' => $this->keyRules(),
            'owner_customer_id' => ['required', 'integer', 'exists:customers,id'],
            'reporter_name' => ['required', 'string', 'max:255'],
            'reporter_contact' => ['present', 'array'],
            'reporter_contact.*' => ['string', 'max:255'],
            'reporter_employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'members' => ['required', 'array', 'list', 'min:1'],
            'members.*' => ['required', 'array:serial_id,serial_number,reported_fault'],
            'members.*.serial_id' => ['required', 'integer', 'distinct', 'exists:item_instances,id'],
            'members.*.serial_number' => ['required', 'string', 'distinct:strict'],
            'members.*.reported_fault' => ['required', 'string'],
        ];
    }
}
