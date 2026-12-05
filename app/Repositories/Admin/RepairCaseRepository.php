<?php

namespace App\Repositories\Admin;

use App\Models\ActiveRepairClaim;
use App\Models\Customer;
use App\Models\ItemInstance;
use App\Models\ProductionOrder;
use App\Models\RepairOrder;
use App\Models\RepairRequest;
use App\Models\RepairRequestItem;
use App\Repositories\Contracts\RepairCaseRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class RepairCaseRepository implements RepairCaseRepositoryInterface
{
    public function serialForUpdate(int $id): ?ItemInstance
    {
        $this->requireTransaction();

        return ItemInstance::query()->with('item')->lockForUpdate()->find($id);
    }

    public function ownerForUpdate(int $id): ?Customer
    {
        $this->requireTransaction();

        return Customer::query()->lockForUpdate()->find($id);
    }

    public function originForUpdate(int $id): ?ProductionOrder
    {
        $this->requireTransaction();

        return ProductionOrder::query()->with([
            'operationSequence' => fn ($q) => $q->withTrashed()->lockForUpdate(),
            'operationSequence.steps' => fn ($q) => $q->orderBy('id')->lockForUpdate(),
            'productionTasks' => fn ($q) => $q->orderBy('id')->lockForUpdate(),
            'productionTasks.qualityChecks' => fn ($q) => $q->orderBy('id')->lockForUpdate(),
            'customerOrderItem' => fn ($q) => $q->lockForUpdate(),
            'customerOrderItem.customerOrder' => fn ($q) => $q->lockForUpdate(),
        ])->lockForUpdate()->find($id);
    }

    /** @param array<string, mixed> $attributes */
    public function createRequest(array $attributes): RepairRequest
    {
        return $this->insert(new RepairRequest, $attributes, [
            'case_number', 'owner_customer_id', 'created_by', 'creator_employee_id',
            'reporter_employee_id', 'reporter_name', 'reporter_contact_snapshot', 'owner_snapshot',
            'opening_command_id', 'created_at', 'updated_at',
        ]);
    }

    public function findRequest(int $id): ?RepairRequest
    {
        return RepairRequest::query()->find($id);
    }

    public function findRequestForUpdate(int $id): ?RepairRequest
    {
        $this->requireTransaction();

        return RepairRequest::query()->lockForUpdate()->find($id);
    }

    /** @param array<string, mixed> $attributes */
    public function createMember(array $attributes): RepairRequestItem
    {
        // The membership INSERT and its database trigger are the only claim-acquisition path.
        return $this->insert(new RepairRequestItem, $attributes, [
            'repair_request_id', 'owner_customer_id', 'item_instance_id', 'reported_fault',
            'origin_production_order_id', 'origin_verified_by', 'origin_verified_at',
            'origin_evidence', 'membership_command_id', 'created_at', 'updated_at',
        ]);
    }

    public function findMember(int $id): ?RepairRequestItem
    {
        return RepairRequestItem::query()->find($id);
    }

    /** @return Collection<int, RepairRequestItem> */
    public function membersForRequest(int $requestId): Collection
    {
        return RepairRequestItem::query()->where('repair_request_id', $requestId)->orderBy('id')->get();
    }

    /** @param array<string, mixed> $attributes */
    public function createOrder(array $attributes): RepairOrder
    {
        return $this->insert(new RepairOrder, $attributes, [
            'repair_request_item_id', 'work_order_number', 'created_at', 'updated_at',
        ]);
    }

    public function findOrder(int $id): ?RepairOrder
    {
        return RepairOrder::query()->find($id);
    }

    public function orderForMember(int $memberId): ?RepairOrder
    {
        return RepairOrder::query()->where('repair_request_item_id', $memberId)->first();
    }

    public function findOrderForUpdate(int $id): ?RepairOrder
    {
        $this->requireTransaction();

        return RepairOrder::query()->lockForUpdate()->find($id);
    }

    public function findActiveClaim(int $itemInstanceId): ?ActiveRepairClaim
    {
        return ActiveRepairClaim::query()->find($itemInstanceId);
    }

    public function findActiveClaimForUpdate(int $itemInstanceId): ?ActiveRepairClaim
    {
        $this->requireTransaction();

        return ActiveRepairClaim::query()->lockForUpdate()->find($itemInstanceId);
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('RMA locking reads require a caller-owned transaction.');
        }
    }

    /**
     * @template TModel of Model
     *
     * @param  TModel  $record
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $columns
     * @return TModel
     */
    private function insert(Model $record, array $attributes, array $columns): Model
    {
        if (array_diff(array_keys($attributes), $columns) !== []) {
            throw new \InvalidArgumentException('Unsupported RMA persistence attributes.');
        }

        foreach ($attributes as $column => $value) {
            $record->setAttribute($column, $value);
        }

        if (! $record->save()) {
            throw new \RuntimeException('RMA record was not persisted.');
        }

        return $record->refresh();
    }
}
