<?php

namespace Tests\Support;

use App\Enums\ItemInstanceStatus;
use App\Enums\ProductionOrderStatus;
use App\Enums\ProductionTaskStatus;
use App\Enums\WarrantyDurationUnit;
use App\Models\Document;
use App\Models\ItemInstance;
use App\Models\OperationSequenceStep;
use App\Models\ProductionTask;
use App\Models\QualityCheck;
use App\Services\Admin\RmaService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;

/** Eligible manufacturing facts and real evidence files, without an enclosing test transaction. */
class RmaServiceFixture
{
    public RmaSchemaFixture $data;

    public OperationSequenceStep $step;

    public function __construct()
    {
        $this->data = new RmaSchemaFixture;
        $d = $this->data;
        foreach (['repair-requests.create', 'repair-requests.view', 'repair-orders.warranty', 'repair-orders.warranty-override', 'documents.view'] as $name) {
            Permission::findOrCreate($name, 'web');
            $d->actor->givePermissionTo($name);
        }
        $d->employee->update(['is_active' => true, 'left_at' => null]);
        $d->origin->operationSequence?->update(['item_id' => $d->serial->item_id]);
        $d->origin->customerOrderItem?->customerOrder?->update(['customer_id' => $d->owner->id]);
        $d->origin->update(['status' => ProductionOrderStatus::Completed]);
        $this->step = OperationSequenceStep::factory()->create([
            'operation_sequence_id' => $d->origin->operation_sequence_id, 'step_order' => 1, 'requires_quality_check' => true,
        ]);
        $this->complete($d->serial);
        Auth::login($d->actor);
        Storage::fake('rma_service_test');
    }

    public function secondSerial(): ItemInstance
    {
        $serial = ItemInstance::factory()->create(['item_id' => $this->data->serial->item_id, 'production_order_id' => $this->data->origin->id]);
        $this->complete($serial);

        return $serial;
    }

    private function complete(ItemInstance $serial): void
    {
        $serial->update(['current_status' => ItemInstanceStatus::Shipped]);
        $task = ProductionTask::factory()->create([
            'production_order_id' => $this->data->origin->id, 'item_instance_id' => $serial->id,
            'operation_sequence_step_id' => $this->step->id, 'employee_id' => $this->data->employee->id,
            'status' => ProductionTaskStatus::Completed, 'finished_at' => '2026-01-01 10:00:00',
        ]);
        QualityCheck::factory()->create(['production_task_id' => $task->id, 'checked_by' => $this->data->employee->id]);
    }

    /** @return array{serial_id: int, serial_number: string, reported_fault: string} */
    public function member(?ItemInstance $serial = null): array
    {
        $serial ??= $this->data->serial;

        return ['serial_id' => $serial->id, 'serial_number' => $serial->serial_number, 'reported_fault' => 'Intermittent fault'];
    }

    public function document(): Document
    {
        $content = 'Verified handover fixture '.bin2hex(random_bytes(8));
        $path = 'proof/'.bin2hex(random_bytes(8)).'.txt';
        Storage::disk('rma_service_test')->put($path, $content);

        return Document::factory()->create([
            'documentable_type' => ItemInstance::class, 'documentable_id' => $this->data->serial->id,
            'disk' => 'rma_service_test', 'path' => $path, 'checksum' => hash('sha256', $content),
        ]);
    }

    /** @return array<string, mixed> */
    public function open(string $key = 'open'): array
    {
        return app(RmaService::class)->openCase($key, $this->data->owner->id, 'External reporter', ['phone' => 'fixture'], [$this->member()]);
    }

    /** @return array<string, mixed> */
    public function rule(string $key = 'rule'): array
    {
        return app(RmaService::class)->publishRule($key, $this->data->serial->item_id, CarbonImmutable::parse('2026-01-01', 'UTC'), 12, WarrantyDurationUnit::Month, 'Approved contract');
    }

    /** @return array<string, mixed> */
    public function handover(string $key = 'handover', ?int $supersedes = null): array
    {
        return app(RmaService::class)->recordHandover($key, $this->data->serial->id, $this->data->owner->id,
            CarbonImmutable::parse('2026-01-31 10:30:00.123456', 'UTC'), 'Verified delivery', $this->document()->id, $supersedes);
    }
}
