<?php

namespace App\Repositories\Admin;

use App\Models\RepairStatusHistory;
use App\Repositories\Contracts\RepairStatusHistoryRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

final class RepairStatusHistoryRepository implements RepairStatusHistoryRepositoryInterface
{
    /** @param array<string, mixed> $attributes */
    public function append(array $attributes): RepairStatusHistory
    {
        return $this->insert(new RepairStatusHistory, $attributes, [
            'repair_request_id', 'repair_order_id', 'repair_request_item_id', 'item_instance_id',
            'state_dimension', 'from_state', 'to_state', 'actor_id', 'occurred_at', 'reason',
            'metadata', 'authorization_document_id', 'command_id', 'event_sequence', 'created_at',
        ]);
    }

    /** @return Collection<int, RepairStatusHistory> */
    public function forRequest(int $requestId): Collection
    {
        return RepairStatusHistory::query()->where('repair_request_id', $requestId)
            ->orderBy('occurred_at')->orderBy('event_sequence')->orderBy('id')->get();
    }

    /** @return Collection<int, RepairStatusHistory> */
    public function forOrder(int $orderId): Collection
    {
        return RepairStatusHistory::query()->where('repair_order_id', $orderId)
            ->orderBy('occurred_at')->orderBy('event_sequence')->orderBy('id')->get();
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
