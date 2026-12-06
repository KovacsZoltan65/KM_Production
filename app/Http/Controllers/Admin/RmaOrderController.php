<?php

namespace App\Http\Controllers\Admin;

use App\Http\Responses\RmaData;
use App\Models\RepairOrder;
use Illuminate\Http\JsonResponse;

class RmaOrderController extends RmaController
{
    public function show(RepairOrder $order): JsonResponse
    {
        $this->authorize('view', $order);

        return response()->json(['data' => RmaData::record($this->service->getOrder($order->id))]);
    }

    public function history(RepairOrder $order): JsonResponse
    {
        $this->authorize('viewHistory', $order);

        return response()->json(['data' => $this->service->orderHistory($order->id)->map(RmaData::record(...))->all()]);
    }
}
