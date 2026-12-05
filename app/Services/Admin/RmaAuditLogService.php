<?php

namespace App\Services\Admin;

use App\Models\User;
use App\Services\AuditLogService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Existing Spatie audit storage, with the first-slice immutable RMA log profile. */
class RmaAuditLogService extends AuditLogService
{
    public function log(string $event, ?Model $subject = null, array $properties = [], ?User $causer = null): void
    {
        if ($subject === null || $causer === null || DB::transactionLevel() !== 1
            || config('activitylog.buffer.enabled') || ! config('activitylog.enabled')) {
            throw new \LogicException('RMA audit requires synchronous actor-attributed root-transaction persistence.');
        }

        $record = activity('rma')->event($event)->performedOn($subject)->causedBy($causer)
            ->createdAt(CarbonImmutable::now('UTC'))
            ->withProperties($properties)->tap(function ($activity): void {
                $activity->setConnection(DB::getDefaultConnection());
            })->log($event);

        if (! $record instanceof Model || ! $record->exists) {
            throw new \RuntimeException('Required RMA audit was not persisted.');
        }
    }
}
