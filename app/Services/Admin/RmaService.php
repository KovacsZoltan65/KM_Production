<?php

namespace App\Services\Admin;

use App\Enums\ItemInstanceStatus;
use App\Enums\ItemType;
use App\Enums\ProductionOrderStatus;
use App\Enums\ProductionTaskStatus;
use App\Enums\QualityCheckResult;
use App\Enums\WarrantyClassification;
use App\Enums\WarrantyDurationUnit;
use App\Models\Document;
use App\Models\ItemInstance;
use App\Models\ProductHandoverEvidence;
use App\Models\ProductWarrantyRule;
use App\Models\RepairCommand;
use App\Models\RepairOrder;
use App\Models\RepairRequest;
use App\Models\RepairStatusHistory;
use App\Models\User;
use App\Models\WarrantyAssessment;
use App\Repositories\Contracts\RepairCaseRepositoryInterface;
use App\Repositories\Contracts\RepairStatusHistoryRepositoryInterface;
use App\Repositories\Contracts\WarrantyRepositoryInterface;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Protected first-slice workflows shared by internal and HTTP callers. */
class RmaService
{
    public function __construct(
        private readonly RmaCommandService $commands,
        private readonly RepairCaseRepositoryInterface $cases,
        private readonly WarrantyRepositoryInterface $warranty,
        private readonly RepairStatusHistoryRepositoryInterface $histories,
        private readonly RmaAuditLogService $audit,
        private readonly RmaWarrantyCalendar $calendar,
    ) {}

    public function getCase(int $id): RepairRequest
    {
        $actor = $this->commands->actor('repair-requests.view');
        $case = $this->cases->findRequest($id) ?? throw (new ModelNotFoundException)->setModel(RepairRequest::class, [$id]);
        Gate::forUser($actor)->authorize('view', $case);

        return $case;
    }

    /** @return Collection<int, RepairStatusHistory> */
    public function caseHistory(int $id): Collection
    {
        $actor = $this->commands->actor('repair-requests.view');
        $case = $this->cases->findRequest($id) ?? throw (new ModelNotFoundException)->setModel(RepairRequest::class, [$id]);
        Gate::forUser($actor)->authorize('viewHistory', $case);

        return $this->histories->forRequest($id);
    }

    public function getOrder(int $id): RepairOrder
    {
        $actor = $this->commands->actor('repair-orders.view');
        $order = $this->cases->findOrder($id) ?? throw (new ModelNotFoundException)->setModel(RepairOrder::class, [$id]);
        Gate::forUser($actor)->authorize('view', $order);

        return $order;
    }

    /** @return Collection<int, RepairStatusHistory> */
    public function orderHistory(int $id): Collection
    {
        $actor = $this->commands->actor('repair-orders.view');
        $order = $this->cases->findOrder($id) ?? throw (new ModelNotFoundException)->setModel(RepairOrder::class, [$id]);
        Gate::forUser($actor)->authorize('viewHistory', $order);

        return $this->histories->forOrder($id);
    }

    /**
     * Actor/employee, snapshots, origin and numbers are always server resolved.
     *
     * @param  array<string, string>  $reporterContact
     * @param  list<array{serial_id: int, serial_number: string, reported_fault: string}>  $members
     * @return array<string, mixed>
     */
    public function openCase(string $key, int $ownerId, string $reporterName, array $reporterContact, array $members, ?int $reporterEmployeeId = null): array
    {
        Validator::make(compact('reporterName', 'reporterContact', 'members'), [
            'reporterName' => 'required|string|max:255', 'reporterContact' => 'present|array',
            'reporterContact.*' => 'string|max:255', 'members' => 'required|array|min:1',
            'members.*' => 'required|array:serial_id,serial_number,reported_fault',
            'members.*.serial_id' => 'required|integer|min:1|distinct',
            'members.*.serial_number' => 'required|string', 'members.*.reported_fault' => 'required|string',
        ])->validate();
        usort($members, fn (array $a, array $b): int => $a['serial_id'] <=> $b['serial_id']);
        $payload = compact('ownerId', 'reporterName', 'reporterContact', 'members', 'reporterEmployeeId');

        return $this->commands->execute('case_open', $key, $payload, 'repair-requests.create',
            function (User $actor): void {
                Gate::forUser($actor)->authorize('create', RepairRequest::class);
            },
            function (RepairCommand $command, User $actor, CarbonImmutable $at) use ($ownerId, $reporterName, $reporterContact, $members, $reporterEmployeeId): array {
                $serials = [];
                foreach ($members as $member) {
                    $serial = $this->cases->serialForUpdate($member['serial_id']);
                    $this->require($serial !== null && $serial->serial_number === $member['serial_number'], 'Serial identity mismatch.');
                    assert($serial instanceof ItemInstance);
                    Gate::forUser($actor)->authorize('create', [RepairRequest::class, $serial]);
                    $serials[] = $serial;
                }
                $owner = $this->cases->ownerForUpdate($ownerId);
                $this->require($owner !== null, 'Existing customer owner required.');
                assert($owner !== null);
                $origins = [];
                foreach ($serials as $serial) {
                    $origins[] = $this->originProof($serial, $ownerId);
                    $this->require($this->cases->findActiveClaimForUpdate($serial->id) === null, 'Serial already has an active repair claim.');
                }
                $request = $this->cases->createRequest([
                    'case_number' => 'RMA-'.strtoupper((string) Str::ulid()), 'owner_customer_id' => $ownerId,
                    'created_by' => $actor->id, 'creator_employee_id' => $actor->employee?->id,
                    'reporter_employee_id' => $reporterEmployeeId, 'reporter_name' => $reporterName,
                    'reporter_contact_snapshot' => $reporterContact,
                    'owner_snapshot' => ['id' => $owner->id, 'code' => $owner->code, 'name' => $owner->name],
                    'opening_command_id' => $command->id, 'created_at' => $at, 'updated_at' => $at,
                ]);
                $this->history($command, $actor, $at, [
                    'repair_request_id' => $request->id, 'state_dimension' => 'case', 'to_state' => 'open',
                    'reason' => 'Repair case opened', 'event_sequence' => 1,
                ]);
                $orders = [];
                foreach ($serials as $index => $serial) {
                    $member = $this->cases->createMember([
                        'repair_request_id' => $request->id, 'owner_customer_id' => $ownerId,
                        'item_instance_id' => $serial->id, 'reported_fault' => $members[$index]['reported_fault'],
                        'origin_production_order_id' => $serial->production_order_id,
                        'origin_verified_by' => $actor->id, 'origin_verified_at' => $at,
                        'origin_evidence' => $origins[$index], 'membership_command_id' => $command->id,
                        'created_at' => $at, 'updated_at' => $at,
                    ]);
                    $order = $this->cases->createOrder([
                        'repair_request_item_id' => $member->id, 'work_order_number' => 'RWO-'.strtoupper((string) Str::ulid()),
                        'created_at' => $at, 'updated_at' => $at,
                    ]);
                    $claim = $this->cases->findActiveClaim($serial->id);
                    $this->require($claim?->repair_request_item_id === $member->id && $claim->claimed_by === $actor->id, 'Membership trigger did not acquire the expected claim.');
                    $this->history($command, $actor, $at, [
                        'repair_request_id' => $request->id, 'repair_request_item_id' => $member->id,
                        'item_instance_id' => $serial->id, 'state_dimension' => 'claim', 'to_state' => 'active',
                        'reason' => $members[$index]['reported_fault'], 'event_sequence' => $index + 2,
                    ]);
                    $orders[] = ['id' => $order->id, 'number' => $order->work_order_number, 'serial_id' => $serial->id];
                }
                $this->audit->log('rma.case_opened', $request, [
                    'command_id' => $command->id, 'occurred_at' => $at->format('Y-m-d H:i:s.u'),
                    'reason' => 'Repair case opened', 'serial_ids' => array_column($members, 'serial_id'),
                ], $actor);

                return ['id' => $request->id, 'number' => $request->case_number, 'orders' => $orders];
            });
    }

    /** @return array<string, mixed> */
    public function publishRule(string $key, int $itemId, CarbonInterface $effectiveFrom, int $duration, WarrantyDurationUnit $unit, string $reference): array
    {
        $this->require($duration > 0 && trim($reference) !== '', 'Explicit duration and rule reference required.');
        $effective = CarbonImmutable::instance($effectiveFrom)->utc();
        $payload = ['item_id' => $itemId, 'effective_from' => $effective->format('Y-m-d H:i:s.u'), 'duration' => $duration, 'unit' => $unit->value, 'reference' => $reference];

        return $this->commands->execute('warranty_rule_publish', $key, $payload, 'repair-orders.warranty',
            static function (User $actor): void {
                Gate::forUser($actor)->authorize('create', ProductWarrantyRule::class);
            },
            function (RepairCommand $command, User $actor, CarbonImmutable $at) use ($itemId, $effective, $duration, $unit, $reference): array {
                $item = $this->warranty->itemForUpdate($itemId);
                $this->require($item !== null && $item->item_type !== ItemType::PurchasedMaterial, 'Manufactured product required.');
                $version = ($this->warranty->latestRuleVersion($itemId)->version ?? 0) + 1;
                $rule = $this->warranty->createRule([
                    'item_id' => $itemId, 'version' => $version, 'effective_from' => $effective,
                    'duration_value' => $duration, 'duration_unit' => $unit, 'rule_reference' => $reference,
                    'approved_by' => $actor->id, 'approved_at' => $at, 'command_id' => $command->id, 'created_at' => $at,
                ]);
                $this->audit->log('rma.warranty_rule_published', $rule, ['command_id' => $command->id, 'reason' => $reference, 'occurred_at' => $at->format('Y-m-d H:i:s.u')], $actor);

                return ['id' => $rule->id, 'version' => $version];
            });
    }

    public function applicableRule(int $itemId, CarbonInterface $at): ?ProductWarrantyRule
    {
        $actor = $this->commands->actor('repair-orders.view');
        Gate::forUser($actor)->authorize('viewAny', ProductWarrantyRule::class);

        return $this->warranty->findApplicableRule($itemId, $at);
    }

    /** @return Collection<int, ProductHandoverEvidence> */
    public function handoverHistory(int $serialId): Collection
    {
        $actor = $this->commands->actor('repair-orders.view');
        Gate::forUser($actor)->authorize('viewAny', ProductHandoverEvidence::class);

        $evidences = $this->warranty->evidenceForSerial($serialId);
        foreach ($evidences as $evidence) {
            Gate::forUser($actor)->authorize('view', $evidence);
            $document = $evidence->evidenceDocument;
            $this->require($document !== null, 'Preserved evidence document required.');
            Gate::forUser($actor)->authorize('view', $document);
        }

        return $evidences;
    }

    /** @return Collection<int, WarrantyAssessment> */
    public function assessmentHistory(int $orderId): Collection
    {
        $actor = $this->commands->actor('repair-orders.view');
        $order = $this->cases->findOrder($orderId);
        $this->require($order !== null, 'Existing repair order required.');
        assert($order instanceof RepairOrder);
        Gate::forUser($actor)->authorize('viewAny', [WarrantyAssessment::class, $order]);

        return $this->warranty->assessmentsForOrder($orderId);
    }

    /** @return array<string, mixed> */
    public function recordHandover(string $key, int $serialId, int $recipientId, CarbonInterface $handedOverAt, string $reference, int $documentId, ?int $supersedesId = null): array
    {
        $this->require(trim($reference) !== '' && strlen($reference) <= 128, 'Handover reference required.');
        $handover = CarbonImmutable::instance($handedOverAt)->utc();
        $payload = ['serial_id' => $serialId, 'recipient_id' => $recipientId, 'handed_over_at' => $handover->format('Y-m-d H:i:s.u'), 'reference' => $reference, 'document_id' => $documentId, 'supersedes_id' => $supersedesId];

        return $this->commands->execute('handover_verify', $key, $payload, 'repair-orders.warranty',
            function (User $actor) use ($supersedesId): void {
                Gate::forUser($actor)->authorize('create', ProductHandoverEvidence::class);
                if ($supersedesId !== null) {
                    $predecessor = $this->warranty->findEvidence($supersedesId);
                    $this->require($predecessor !== null, 'Existing correction predecessor required.');
                    Gate::forUser($actor)->authorize('correct', $predecessor);
                }
            },
            function (RepairCommand $command, User $actor, CarbonImmutable $at) use ($serialId, $recipientId, $handover, $reference, $documentId, $supersedesId): array {
                $serial = $this->cases->serialForUpdate($serialId);
                $this->require($serial !== null && $handover->lte($at), 'Existing serial and nonfuture handover required.');
                assert($serial instanceof ItemInstance);
                Gate::forUser($actor)->authorize('create', [ProductHandoverEvidence::class, $serial]);
                $this->require($this->cases->ownerForUpdate($recipientId) !== null, 'Existing recipient required.');
                if ($supersedesId !== null) {
                    $predecessor = $this->warranty->findEvidence($supersedesId);
                    $this->require($predecessor?->item_instance_id === $serialId && $this->warranty->evidenceSuccessor($supersedesId) === null, 'Correction requires unsuperseded evidence for this serial.');
                    Gate::forUser($actor)->authorize('correct', $predecessor);
                }
                $document = $this->proofDocument($actor, $documentId);
                $evidence = $this->warranty->createEvidence([
                    'item_instance_id' => $serialId, 'recipient_customer_id' => $recipientId,
                    'handed_over_at' => $handover, 'handover_reference' => $reference,
                    'evidence_document_id' => $document->id, 'verified_by' => $actor->id, 'verified_at' => $at,
                    'supersedes_evidence_id' => $supersedesId, 'command_id' => $command->id, 'created_at' => $at,
                ]);
                $this->audit->log('rma.handover_verified', $evidence, [
                    'command_id' => $command->id, 'reason' => $reference, 'evidence_document_id' => $documentId,
                    'supersedes_id' => $supersedesId, 'occurred_at' => $at->format('Y-m-d H:i:s.u'),
                ], $actor);

                return ['id' => $evidence->id];
            });
    }

    /** @return array<string, mixed> */
    public function assessWarranty(string $key, int $orderId, WarrantyClassification $classification, string $justification, ?int $evidenceId = null, ?int $ruleId = null, ?string $overrideReason = null, ?int $overrideDocumentId = null): array
    {
        $this->require(trim($justification) !== '', 'Explicit assessment justification required.');
        $override = $overrideReason !== null || $overrideDocumentId !== null;
        $this->require(! $override || (trim($overrideReason ?? '') !== '' && $overrideDocumentId !== null), 'Override requires reason and documentary authority.');
        $payload = ['order_id' => $orderId, 'classification' => $classification->value, 'justification' => $justification,
            'evidence_id' => $evidenceId, 'rule_id' => $ruleId, 'override_reason' => $overrideReason, 'override_document_id' => $overrideDocumentId];

        return $this->commands->execute('warranty_assess', $key, $payload, 'repair-orders.warranty',
            function (User $actor) use ($override, $evidenceId, $orderId): void {
                $order = $this->cases->findOrder($orderId);
                $this->require($order !== null, 'Existing repair order required.');
                assert($order instanceof RepairOrder);
                Gate::forUser($actor)->authorize('create', [WarrantyAssessment::class, $order]);
                $member = $this->cases->findMember($order->repair_request_item_id);
                $request = $member === null ? null : $this->cases->findRequest($member->repair_request_id);
                $this->require($request !== null, 'Existing repair case required.');
                Gate::forUser($actor)->authorize('view', $request);
                if ($override) {
                    Gate::forUser($actor)->authorize('override', [WarrantyAssessment::class, $order]);
                }
                if ($override || $evidenceId !== null) {
                    Gate::forUser($actor)->authorize('documents.view');
                }
            },
            function (RepairCommand $command, User $actor, CarbonImmutable $at) use ($orderId, $classification, $justification, $evidenceId, $ruleId, $override, $overrideReason, $overrideDocumentId): array {
                $order = $this->cases->findOrder($orderId);
                $member = $order === null ? null : $this->cases->findMember($order->repair_request_item_id);
                $this->require($member !== null, 'Existing repair order and membership required.');
                assert($member !== null);
                $request = $this->cases->findRequestForUpdate($member->repair_request_id);
                $this->require($request !== null, 'Open case required.');
                Gate::forUser($actor)->authorize('view', $request);
                $serial = $this->cases->serialForUpdate($member->item_instance_id);
                $this->require($serial !== null, 'Existing subject serial required.');
                assert($serial instanceof ItemInstance);
                $lockedOrder = $this->cases->findOrderForUpdate($orderId);
                $this->require($lockedOrder !== null, 'Existing repair order required.');
                Gate::forUser($actor)->authorize('create', [WarrantyAssessment::class, $lockedOrder]);
                if ($override) {
                    Gate::forUser($actor)->authorize('override', [WarrantyAssessment::class, $lockedOrder]);
                }
                $previous = $this->warranty->latestAssessment($orderId);
                $evidence = $evidenceId === null ? null : $this->warranty->findEvidence($evidenceId);
                $this->require($evidenceId === null || $evidence?->item_instance_id === $serial->id, 'Evidence subject mismatch.');
                $rule = $evidence === null ? null : $this->warranty->findApplicableRule($serial->item_id, $evidence->handed_over_at);
                $this->require($ruleId === null || $rule?->id === $ruleId, 'Selected rule is not applicable to this product and handover.');
                $sufficient = $evidence !== null && $rule !== null && $evidence->recipient_customer_id === $member->owner_customer_id
                    && $this->warranty->evidenceSuccessor($evidence->id) === null && $evidence->handed_over_at->lte($at);
                $documentIds = [];
                if ($evidence !== null) {
                    $documentIds[] = $evidence->evidence_document_id;
                }
                if ($overrideDocumentId !== null) {
                    $documentIds[] = $overrideDocumentId;
                }
                sort($documentIds, SORT_NUMERIC);
                foreach (array_unique($documentIds) as $documentId) {
                    $this->proofDocument($actor, $documentId);
                }
                // Overrides may justify a manual decision, never fabricate a missing rule/handover tuple.
                $this->require($classification === WarrantyClassification::PendingAssessment || $sufficient, 'Insufficient evidence requires pending assessment.');
                $start = $evidence?->handed_over_at;
                $end = $rule !== null && $start !== null ? $this->calendar->expiration($start, $rule->duration_value, $rule->duration_unit) : null;
                $withinPeriod = $start !== null && $end !== null && $this->calendar->contains($at, $start, $end);
                $this->require($classification !== WarrantyClassification::Warranty || $withinPeriod || $override, 'Warranty outside the calculated period requires an authorized documented override.');
                $snapshot = $rule === null ? [] : [
                    'id' => $rule->id, 'item_id' => $rule->item_id, 'version' => $rule->version,
                    'effective_from' => $rule->effective_from->format('Y-m-d H:i:s.u'),
                    'duration_value' => $rule->duration_value, 'duration_unit' => $rule->duration_unit->value,
                    'rule_reference' => $rule->rule_reference, 'handover_evidence_id' => $evidence->id,
                    'assessed_at' => $at->format('Y-m-d H:i:s.u'),
                    'within_calculated_period' => $withinPeriod,
                ];
                $assessment = $this->warranty->createAssessment([
                    'repair_order_id' => $orderId, 'item_instance_id' => $serial->id, 'subject_item_id' => $serial->item_id,
                    'version' => ($previous->version ?? 0) + 1, 'classification' => $classification,
                    'handover_evidence_id' => $evidence?->id, 'product_warranty_rule_id' => $rule?->id,
                    'rule_snapshot' => $snapshot, 'warranty_start' => $start, 'warranty_end' => $end,
                    'assessed_by' => $actor->id, 'assessed_at' => $at, 'justification' => $justification,
                    'is_override' => $override, 'override_reason' => $overrideReason, 'command_id' => $command->id, 'created_at' => $at,
                ]);
                $this->history($command, $actor, $at, [
                    'repair_order_id' => $orderId, 'repair_request_item_id' => $member->id, 'item_instance_id' => $serial->id,
                    'state_dimension' => 'warranty', 'from_state' => $previous?->classification->value,
                    'to_state' => $classification->value, 'reason' => $justification,
                    'authorization_document_id' => $overrideDocumentId, 'event_sequence' => 1,
                    'metadata' => ['assessment_id' => $assessment->id, 'handover_evidence_id' => $evidence?->id, 'rule_id' => $rule?->id, 'override_reason' => $overrideReason],
                ]);
                $this->audit->log('rma.warranty_assessed', $assessment, [
                    'command_id' => $command->id, 'reason' => $justification, 'override_reason' => $overrideReason,
                    'authorization_document_id' => $overrideDocumentId, 'handover_evidence_id' => $evidence?->id,
                    'occurred_at' => $at->format('Y-m-d H:i:s.u'),
                ], $actor);

                return ['id' => $assessment->id, 'version' => $assessment->version, 'classification' => $classification->value];
            });
    }

    /** @return array<string, mixed> */
    private function originProof(ItemInstance $serial, int $ownerId): array
    {
        $this->require(trim($serial->serial_number) !== '' && ! in_array($serial->current_status, [ItemInstanceStatus::Scrapped, ItemInstanceStatus::Rejected], true), 'Ineligible serial state.');
        $origin = $serial->production_order_id === null ? null : $this->cases->originForUpdate($serial->production_order_id);
        $this->require($origin !== null && $origin->item_id === $serial->item_id && $origin->status === ProductionOrderStatus::Completed, 'Completed matching manufacturing origin required.');
        assert($origin !== null);
        $sequence = $origin->operationSequence;
        $this->require($sequence !== null && $sequence->version >= 1 && $sequence->item_id === $serial->item_id && $sequence->steps->isNotEmpty(), 'Preserved matching operation sequence required.');
        assert($sequence !== null);
        $this->require(in_array($serial->item?->item_type, [ItemType::FinishedProduct, ItemType::ManufacturedPart, ItemType::SemiFinishedProduct], true), 'Manufactured category required.');
        $tasks = $origin->productionTasks->where('item_instance_id', $serial->id);
        $proof = [];
        foreach ($sequence->steps as $step) {
            $task = $tasks->firstWhere('operation_sequence_step_id', $step->id);
            $this->require($task !== null && $task->status === ProductionTaskStatus::Completed && $task->finished_at !== null, 'Completed serial-specific operation required.');
            assert($task !== null);
            $check = $task->qualityChecks->sortBy([['checked_at', 'desc'], ['id', 'desc']])->first();
            $this->require(! $step->requires_quality_check || $check?->result === QualityCheckResult::Accepted, 'Accepted mandatory quality check required.');
            $proof[] = ['task_id' => $task->id, 'step_id' => $step->id, 'finished_at' => $task->finished_at?->toISOString(), 'quality_check_id' => $check?->id];
        }
        $handover = $this->warranty->currentEvidence($serial->id);
        $originOwner = $origin->customerOrderItem?->customerOrder?->customer_id;
        $this->require(($handover->recipient_customer_id ?? $originOwner) === $ownerId, 'Owner does not match verified handover or original customer order.');

        return ['production_order_id' => $origin->id, 'operation_sequence_id' => $sequence->id, 'operation_sequence_version' => $sequence->version, 'tasks' => $proof, 'ownership_handover_id' => $handover?->id];
    }

    private function proofDocument(User $actor, int $id): Document
    {
        $document = $this->warranty->documentForUpdate($id);
        $this->require($document !== null && $document->version >= 1 && $document->disk !== null && $document->path !== null
            && preg_match('/\A[0-9a-f]{64}\z/i', $document->checksum ?? '') === 1, 'Verifiable document version required.');
        assert($document instanceof Document);
        Gate::forUser($actor)->authorize('view', $document);
        $stream = Storage::disk($document->disk)->readStream($document->path);
        $this->require(is_resource($stream), 'Evidence file unavailable.');
        assert(is_resource($stream));
        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);
            $this->require(hash_equals(strtolower((string) $document->checksum), hash_final($hash)), 'Evidence checksum mismatch.');
        } finally {
            fclose($stream);
        }

        return $document;
    }

    /** @param array<string, mixed> $attributes */
    private function history(RepairCommand $command, User $actor, CarbonImmutable $at, array $attributes): void
    {
        $this->histories->append($attributes + ['actor_id' => $actor->id, 'occurred_at' => $at, 'command_id' => $command->id, 'metadata' => [], 'created_at' => $at]);
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new \DomainException($message);
        }
    }
}
