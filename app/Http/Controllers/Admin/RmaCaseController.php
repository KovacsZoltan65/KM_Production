<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\OpenRmaCaseRequest;
use App\Http\Responses\RmaData;
use App\Models\RepairRequest;
use Illuminate\Http\JsonResponse;

class RmaCaseController extends RmaController
{
    public function store(OpenRmaCaseRequest $request): JsonResponse
    {
        $data = $request->validated();
        $result = $this->service->openCase($data['idempotency_key'], (int) $data['owner_customer_id'],
            $data['reporter_name'], $data['reporter_contact'],
            array_map(fn (array $member): array => ['serial_id' => (int) $member['serial_id'],
                'serial_number' => $member['serial_number'], 'reported_fault' => $member['reported_fault']], $data['members']),
            $request->optionalId('reporter_employee_id'));

        return response()->json(['data' => $result]);
    }

    public function show(RepairRequest $case): JsonResponse
    {
        $this->authorize('view', $case);

        return response()->json(['data' => RmaData::record($this->service->getCase($case->id))]);
    }

    public function history(RepairRequest $case): JsonResponse
    {
        $this->authorize('viewHistory', $case);

        return response()->json(['data' => $this->service->caseHistory($case->id)->map(RmaData::record(...))->all()]);
    }
}
