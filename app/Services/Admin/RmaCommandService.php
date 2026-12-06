<?php

namespace App\Services\Admin;

use App\Enums\RepairCommandStatus;
use App\Exceptions\RmaCommandIdentityConflict;
use App\Models\Employee;
use App\Models\RepairCommand;
use App\Models\User;
use App\Repositories\Contracts\RepairCommandRepositoryInterface;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Root transaction and binary command identity shared by the initial business operations. */
class RmaCommandService
{
    public function __construct(private readonly RepairCommandRepositoryInterface $commands) {}

    public function actor(string $permission): User
    {
        $actor = Auth::user();
        if (! $actor instanceof User) {
            throw new AuthorizationException('Authenticated RMA actor required.');
        }
        // Long-lived callers must not reuse grants cached before an administrator's revocation.
        $actor->unsetRelation('permissions')->unsetRelation('roles');
        $employee = $actor->employee()->first();
        if (! $employee instanceof Employee || ! $employee->is_active
            || ($employee->left_at !== null && $employee->left_at->lte(CarbonImmutable::now('UTC')))) {
            throw new AuthorizationException('Active employee required.');
        }
        $actor->setRelation('employee', $employee);
        Gate::forUser($actor)->authorize($permission);

        return $actor;
    }

    /**
     * Authorization is re-evaluated for both new operations and completed replay.
     *
     * @param  array<string, mixed>  $payload
     * @param  Closure(User): void  $authorize
     * @param  Closure(RepairCommand, User, CarbonImmutable): array<string, mixed>  $work
     * @return array<string, mixed>
     */
    public function execute(string $type, string $key, array $payload, string $permission, Closure $authorize, Closure $work): array
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            throw new \LogicException('RMA commands require an unowned root transaction.');
        }
        if ($key === '' || strlen($key) > 128 || $type === '' || strlen($type) > 64) {
            throw new \InvalidArgumentException('Invalid binary command identity length.');
        }
        $hash = hash('sha256', json_encode($this->normalize($payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), true);
        $actor = $this->actor($permission);
        $authorize($actor);
        $existing = $this->commands->findByIdentity($type, $key);
        if ($existing !== null) {
            return $this->replay($existing, $actor, $hash);
        }

        // Catch a duplicate only at command insertion. A domain UNIQUE failure is never replay.
        try {
            return $connection->transaction(function () use ($type, $key, $hash, $permission, $authorize, $work): array {
                $actor = $this->actor($permission);
                $authorize($actor);
                $at = CarbonImmutable::now('UTC');
                try {
                    $command = $this->commands->create([
                        'command_type' => $type, 'idempotency_key' => $key, 'payload_hash' => $hash,
                        'actor_id' => $actor->id, 'created_at' => $at, 'updated_at' => $at,
                    ]);
                } catch (UniqueConstraintViolationException $exception) {
                    throw new RmaCommandIdentityConflict('Command identity already exists.', previous: $exception);
                }
                $result = $work($command, $actor, $at);
                $this->commands->complete($command->id, $type, (int) $result['id'], $result, CarbonImmutable::now('UTC'));

                return $result;
            });
        } catch (RmaCommandIdentityConflict $exception) {
            // The failed root has rolled back: no stale repeatable-read snapshot or savepoint.
            $actor = $this->actor($permission);
            $authorize($actor);
            $existing = $this->commands->findByIdentity($type, $key);
            if ($existing === null) {
                throw $exception;
            }

            return $this->replay($existing, $actor, $hash);
        }
    }

    /** @return array<string, mixed> */
    private function replay(RepairCommand $command, User $actor, string $hash): array
    {
        if ($command->actor_id !== $actor->id || ! hash_equals($command->payload_hash, $hash)) {
            throw new \DomainException('RMA command identity conflicts with actor or payload.');
        }
        if ($command->status !== RepairCommandStatus::Completed || $command->result_snapshot === null) {
            throw new \DomainException('RMA command has no committed completed result.');
        }

        return $command->result_snapshot;
    }

    private function normalize(mixed $value): mixed
    {
        if (is_array($value)) {
            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }

            return array_map(fn (mixed $item): mixed => $this->normalize($item), $value);
        }
        if ($value !== null && ! is_scalar($value)) {
            throw new \InvalidArgumentException('Command payload must contain only JSON values.');
        }

        return $value;
    }
}
