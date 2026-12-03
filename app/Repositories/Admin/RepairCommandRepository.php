<?php

namespace App\Repositories\Admin;

use App\Enums\RepairCommandStatus;
use App\Models\RepairCommand;
use App\Repositories\Contracts\RepairCommandRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

final class RepairCommandRepository implements RepairCommandRepositoryInterface
{
    public function find(int $id): ?RepairCommand
    {
        return RepairCommand::query()->find($id);
    }

    public function findByIdentity(string $commandType, string $idempotencyKey): ?RepairCommand
    {
        return RepairCommand::query()->where('command_type', $commandType)
            ->where('idempotency_key', $idempotencyKey)->first();
    }

    /** @param array<string, mixed> $attributes */
    public function create(array $attributes): RepairCommand
    {
        return $this->insert(new RepairCommand, $attributes, [
            'command_type', 'idempotency_key', 'payload_hash', 'actor_id', 'created_at', 'updated_at',
        ]);
    }

    /** @param array<array-key, mixed> $resultSnapshot */
    public function complete(int $id, ?string $resultType, ?int $resultId, array $resultSnapshot, CarbonInterface $completedAt): RepairCommand
    {
        // Serialize through the existing casts; the conditional UPDATE is one atomic statement.
        $completion = new RepairCommand;
        $completion->status = RepairCommandStatus::Completed;
        $completion->result_type = $resultType;
        $completion->result_id = $resultId;
        $completion->result_snapshot = $resultSnapshot;
        $completion->setAttribute('completed_at', $completedAt);
        $completion->setAttribute('updated_at', $completedAt);

        $updated = RepairCommand::query()->whereKey($id)
            ->where('status', RepairCommandStatus::Processing->value)
            ->update($completion->getAttributes());

        $command = RepairCommand::query()->findOrFail($id);
        if ($updated !== 1) {
            throw new \LogicException('Only a processing repair command can be completed.');
        }

        return $command;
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
