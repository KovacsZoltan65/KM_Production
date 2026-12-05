<?php

use App\Enums\RepairCommandStatus;
use App\Enums\RepairExecutionStatus;
use App\Enums\RepairRequestStatus;
use App\Enums\WarrantyClassification;
use App\Models\RepairCommand;
use App\Models\RepairOrder;
use App\Models\RepairRequest;
use App\Models\RepairRequestItem;
use App\Repositories\Admin\RepairCaseRepository;
use App\Repositories\Admin\RepairCommandRepository;
use App\Repositories\Admin\RepairStatusHistoryRepository;
use App\Repositories\Admin\WarrantyRepository;
use App\Repositories\Contracts\RepairCaseRepositoryInterface;
use App\Repositories\Contracts\RepairCommandRepositoryInterface;
use App\Repositories\Contracts\RepairStatusHistoryRepositoryInterface;
use App\Repositories\Contracts\WarrantyRepositoryInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\RmaSchemaFixture;

uses(RefreshDatabase::class);

/** @return array{command: RepairCommand, request: RepairRequest, member: RepairRequestItem, order: RepairOrder} */
function rmaRepositoryGraph(RmaSchemaFixture $fixture): array
{
    $commands = app(RepairCommandRepositoryInterface::class);
    $cases = app(RepairCaseRepositoryInterface::class);
    $command = $commands->create([
        'command_type' => 'case_open', 'idempotency_key' => bin2hex(random_bytes(16)),
        'payload_hash' => hash('sha256', 'repository fixture', true), 'actor_id' => $fixture->actor->id,
        'created_at' => RmaSchemaFixture::TIME, 'updated_at' => RmaSchemaFixture::TIME,
    ]);
    $request = $cases->createRequest([
        'case_number' => 'RMA-'.$command->id, 'owner_customer_id' => $fixture->owner->id,
        'created_by' => $fixture->actor->id, 'creator_employee_id' => $fixture->employee->id,
        'reporter_employee_id' => $fixture->employee->id, 'reporter_name' => 'Repository reporter',
        'reporter_contact_snapshot' => ['phone' => 'fixture'], 'owner_snapshot' => ['name' => $fixture->owner->name],
        'opening_command_id' => $command->id,
    ]);
    $attributes = $fixture->memberData($request->id);
    $attributes['origin_evidence'] = ['production_order' => $fixture->origin->id];
    $member = $cases->createMember($attributes);
    $order = $cases->createOrder(['repair_request_item_id' => $member->id, 'work_order_number' => 'WO-'.$command->id]);

    return compact('command', 'request', 'member', 'order');
}

/** @return array<string, mixed> */
function rmaRepositoryRuleData(RmaSchemaFixture $fixture, int $version, string $effectiveFrom): array
{
    return [
        'item_id' => $fixture->serial->item_id, 'version' => $version, 'effective_from' => $effectiveFrom,
        'duration_value' => 12, 'duration_unit' => 'month', 'rule_reference' => 'Explicit fixture rule',
        'approved_by' => $fixture->actor->id, 'approved_at' => RmaSchemaFixture::TIME,
        'command_id' => $fixture->command(),
    ];
}

/** @return array<string, mixed> */
function rmaRepositoryEvidenceData(RmaSchemaFixture $fixture): array
{
    return [
        'item_instance_id' => $fixture->serial->id, 'recipient_customer_id' => $fixture->owner->id,
        'handed_over_at' => RmaSchemaFixture::TIME, 'handover_reference' => 'Explicit handover',
        'evidence_document_id' => $fixture->document()->id, 'verified_by' => $fixture->actor->id,
        'verified_at' => RmaSchemaFixture::TIME, 'command_id' => $fixture->command(),
    ];
}

it('resolves narrow repository contracts through the application container', function (string $contract, string $implementation): void {
    expect(app($contract))->toBeInstanceOf($implementation);
})->with([
    [RepairCommandRepositoryInterface::class, RepairCommandRepository::class],
    [RepairCaseRepositoryInterface::class, RepairCaseRepository::class],
    [WarrantyRepositoryInterface::class, WarrantyRepository::class],
    [RepairStatusHistoryRepositoryInterface::class, RepairStatusHistoryRepository::class],
]);

it('returns null or empty history for missing records without fabricating defaults', function (): void {
    $commands = app(RepairCommandRepositoryInterface::class);
    $cases = app(RepairCaseRepositoryInterface::class);
    $warranty = app(WarrantyRepositoryInterface::class);
    $history = app(RepairStatusHistoryRepositoryInterface::class);
    expect($commands->find(999))->toBeNull()
        ->and($commands->findByIdentity('missing', 'key'))->toBeNull()
        ->and($cases->findRequest(999))->toBeNull()
        ->and($cases->findRequestForUpdate(999))->toBeNull()
        ->and($cases->findMember(999))->toBeNull()
        ->and($cases->membersForRequest(999))->toBeEmpty()
        ->and($cases->findOrder(999))->toBeNull()
        ->and($cases->findOrderForUpdate(999))->toBeNull()
        ->and($cases->orderForMember(999))->toBeNull()
        ->and($cases->findActiveClaim(999))->toBeNull()
        ->and($cases->findActiveClaimForUpdate(999))->toBeNull()
        ->and($warranty->findApplicableRule(999, Carbon::parse(RmaSchemaFixture::TIME, 'UTC')))->toBeNull()
        ->and($warranty->findEvidence(999))->toBeNull()
        ->and($warranty->evidenceForSerial(999))->toBeEmpty()
        ->and($warranty->assessmentsForOrder(999))->toBeEmpty()
        ->and($history->forRequest(999))->toBeEmpty()
        ->and($history->forOrder(999))->toBeEmpty();
    expect(fn () => $commands->complete(999, null, null, [], Carbon::now('UTC')))
        ->toThrow(ModelNotFoundException::class);
});

it('preserves binary command identity and hash and completes only the processing record', function (): void {
    $fixture = new RmaSchemaFixture;
    $repository = app(RepairCommandRepositoryInterface::class);
    $level = DB::transactionLevel();
    $attributes = [
        'command_type' => "case_open\0\xFF", 'idempotency_key' => "Key\0\xFE",
        'payload_hash' => hash('sha256', 'binary payload', true), 'actor_id' => $fixture->actor->id,
        'created_at' => RmaSchemaFixture::TIME, 'updated_at' => RmaSchemaFixture::TIME,
    ];
    $command = $repository->create($attributes);
    $lowerCase = $repository->create(array_replace($attributes, ['idempotency_key' => "key\0\xFE"]));
    expect($repository->findByIdentity($attributes['command_type'], $attributes['idempotency_key'])?->id)->toBe($command->id)
        ->and($repository->findByIdentity($attributes['command_type'], "key\0\xFE")?->id)->toBe($lowerCase->id)
        ->and($command->status)->toBe(RepairCommandStatus::Processing);

    $completedAt = Carbon::parse('2026-11-25 11:00:00.654321', 'UTC');
    $completed = $repository->complete($command->id, "request\0\xFD", 42, ['nested' => ['id' => 42]], $completedAt);
    expect($completed->status)->toBe(RepairCommandStatus::Completed)
        ->and($completed->result_type)->toBe("request\0\xFD")
        ->and($completed->result_id)->toBe(42)
        ->and($completed->result_snapshot)->toBe(['nested' => ['id' => 42]])
        ->and($completed->completed_at?->format('Y-m-d H:i:s.u'))->toBe('2026-11-25 11:00:00.654321')
        ->and($completed->updated_at->format('Y-m-d H:i:s.u'))->toBe('2026-11-25 11:00:00.654321')
        ->and($completed->created_at->format('Y-m-d H:i:s.u'))->toBe(RmaSchemaFixture::TIME)
        ->and($completed->actor_id)->toBe($fixture->actor->id)
        ->and($completed->command_type)->toBe($attributes['command_type'])
        ->and($completed->idempotency_key)->toBe($attributes['idempotency_key'])
        ->and($completed->payload_hash)->toBe($attributes['payload_hash'])
        ->and(DB::transactionLevel())->toBe($level);
    expect(fn () => $repository->complete($command->id, null, null, ['changed' => true], $completedAt))
        ->toThrow(LogicException::class);
    expect($repository->find($command->id)?->result_snapshot)->toBe(['nested' => ['id' => 42]]);
});

it('propagates duplicate command identity violations', function (): void {
    $fixture = new RmaSchemaFixture;
    $repository = app(RepairCommandRepositoryInterface::class);
    $attributes = ['command_type' => 'open', 'idempotency_key' => 'same', 'payload_hash' => hash('sha256', 'x', true), 'actor_id' => $fixture->actor->id];
    $repository->create($attributes);
    expect(fn () => $repository->create($attributes))->toThrow(QueryException::class);
});

it('persists case membership and initial order and reads the single trigger-created claim', function (): void {
    $fixture = new RmaSchemaFixture;
    $level = DB::transactionLevel();
    $graph = rmaRepositoryGraph($fixture);
    $cases = app(RepairCaseRepositoryInterface::class);
    $request = $cases->findRequest($graph['request']->id);
    $member = $cases->findMember($graph['member']->id);
    $order = $cases->findOrder($graph['order']->id);
    expect($request?->status)->toBe(RepairRequestStatus::Open)
        ->and($request?->owner_customer_id)->toBe($fixture->owner->id)
        ->and($request?->owner_snapshot)->toBe(['name' => $fixture->owner->name])
        ->and($request?->reporter_contact_snapshot)->toBe(['phone' => 'fixture'])
        ->and($member?->origin_production_order_id)->toBe($fixture->origin->id)
        ->and($member?->origin_evidence)->toBe(['production_order' => $fixture->origin->id])
        ->and($member?->origin_verified_by)->toBe($fixture->actor->id)
        ->and($order?->execution_status)->toBe(RepairExecutionStatus::AwaitingReceipt)
        ->and($order?->current_attempt_number)->toBe(1)
        ->and($cases->orderForMember($graph['member']->id)?->id)->toBe($graph['order']->id)
        ->and($cases->membersForRequest($graph['request']->id)->modelKeys())->toBe([$graph['member']->id]);
    $claim = $cases->findActiveClaim($fixture->serial->id);
    expect($claim?->repair_request_item_id)->toBe($graph['member']->id)
        ->and($claim?->claimed_by)->toBe($fixture->actor->id)
        ->and($claim?->command_id)->toBe($graph['command']->id)
        ->and(DB::table('active_repair_claims')->count())->toBe(1)
        ->and(DB::transactionLevel())->toBe($level)
        ->and($cases->findRequestForUpdate($graph['request']->id)?->id)->toBe($graph['request']->id)
        ->and($cases->findOrderForUpdate($graph['order']->id)?->id)->toBe($graph['order']->id)
        ->and($cases->findActiveClaimForUpdate($fixture->serial->id)?->item_instance_id)->toBe($fixture->serial->id)
        ->and(DB::table('activity_log')->where('log_name', 'rma')->count())->toBe(0)
        ->and(Model::isUnguarded())->toBeFalse()
        ->and((new RepairRequest)->isFillable('created_by'))->toBeFalse();
    $other = rmaRepositoryGraph(new RmaSchemaFixture);
    expect($cases->membersForRequest($graph['request']->id)->modelKeys())->toBe([$graph['member']->id])
        ->and($cases->membersForRequest($other['request']->id)->modelKeys())->toBe([$other['member']->id]);
});

it('propagates composite owner FK violations without acquiring a claim', function (): void {
    $fixture = new RmaSchemaFixture;
    $request = $fixture->request();
    $data = $fixture->memberData($request, ['owner_customer_id' => (new RmaSchemaFixture)->owner->id]);
    $data['origin_evidence'] = [];
    expect(fn () => app(RepairCaseRepositoryInterface::class)->createMember($data))->toThrow(QueryException::class);
    expect(DB::table('active_repair_claims')->count())->toBe(0);
});

it('exposes trigger claim conflicts and preserves the original claim', function (): void {
    $fixture = new RmaSchemaFixture;
    $graph = rmaRepositoryGraph($fixture);
    $secondRequest = $fixture->request();
    $data = $fixture->memberData($secondRequest);
    $data['origin_evidence'] = [];
    expect(fn () => app(RepairCaseRepositoryInterface::class)->createMember($data))->toThrow(QueryException::class);
    expect(app(RepairCaseRepositoryInterface::class)->findActiveClaim($fixture->serial->id)?->repair_request_item_id)->toBe($graph['member']->id)
        ->and(DB::table('repair_request_items')->where('repair_request_id', $secondRequest)->count())->toBe(0);
});

it('selects the last effective rule by business instant with inclusive microsecond boundaries', function (): void {
    $fixture = new RmaSchemaFixture;
    $repository = app(WarrantyRepositoryInterface::class);
    $old = $repository->createRule(rmaRepositoryRuleData($fixture, 7, '2026-01-01 00:00:00.000000'));
    $current = $repository->createRule(rmaRepositoryRuleData($fixture, 2, RmaSchemaFixture::TIME));
    $repository->createRule(rmaRepositoryRuleData($fixture, 9, '2027-01-01 00:00:00.000000'));
    $other = new RmaSchemaFixture;
    $repository->createRule(rmaRepositoryRuleData($other, 1, '2026-11-25 10:00:00.123455'));
    $at = Carbon::parse(RmaSchemaFixture::TIME, 'UTC');
    expect($repository->findApplicableRule($fixture->serial->item_id, $at)?->id)->toBe($current->id)
        ->and($repository->findApplicableRule($fixture->serial->item_id, $at->copy()->subMicrosecond())?->id)->toBe($old->id)
        ->and($repository->findApplicableRule($fixture->serial->item_id, Carbon::parse('2025-01-01', 'UTC')))->toBeNull()
        ->and($repository->findApplicableRule($fixture->serial->item_id, $at->copy()->setTimezone('Europe/Budapest'))?->id)->toBe($current->id)
        ->and($current->duration_value)->toBe(12)
        ->and($current->command_id)->toBeGreaterThan(0);
});

it('appends superseding handover evidence and retains the original proof and history', function (): void {
    $fixture = new RmaSchemaFixture;
    $repository = app(WarrantyRepositoryInterface::class);
    $first = $repository->createEvidence(rmaRepositoryEvidenceData($fixture));
    $original = $first->getAttributes();
    $second = $repository->createEvidence(array_replace(rmaRepositoryEvidenceData($fixture), [
        'supersedes_evidence_id' => $first->id, 'handover_reference' => 'Corrected reference',
    ]));
    $other = new RmaSchemaFixture;
    $repository->createEvidence(rmaRepositoryEvidenceData($other));
    expect($repository->findEvidence($first->id)?->getAttributes())->toBe($original)
        ->and($repository->evidenceForSerial($fixture->serial->id)->modelKeys())->toBe([$first->id, $second->id])
        ->and($second->supersedesEvidence?->id)->toBe($first->id)
        ->and($first->fresh()?->supersedingEvidence?->id)->toBe($second->id)
        ->and($second->evidenceDocument?->id)->toBe($second->evidence_document_id);
    expect(fn () => $repository->createEvidence(array_replace(rmaRepositoryEvidenceData($other), ['supersedes_evidence_id' => $first->id])))
        ->toThrow(QueryException::class);
});

it('stores explicit warranty decisions and retrieves all versions without recalculating them', function (): void {
    $fixture = new RmaSchemaFixture;
    $graph = rmaRepositoryGraph($fixture);
    $repository = app(WarrantyRepositoryInterface::class);
    $rule = $repository->createRule(rmaRepositoryRuleData($fixture, 1, RmaSchemaFixture::TIME));
    $evidence = $repository->createEvidence(rmaRepositoryEvidenceData($fixture));
    $data = [
        'repair_order_id' => $graph['order']->id, 'item_instance_id' => $fixture->serial->id,
        'subject_item_id' => $fixture->serial->item_id, 'version' => 2,
        'classification' => WarrantyClassification::Warranty, 'handover_evidence_id' => $evidence->id,
        'product_warranty_rule_id' => $rule->id, 'rule_snapshot' => ['explicit' => 'service decision'],
        'warranty_start' => RmaSchemaFixture::TIME, 'warranty_end' => '2027-11-25 10:00:00.123456',
        'assessed_by' => $fixture->actor->id, 'assessed_at' => RmaSchemaFixture::TIME,
        'justification' => 'Explicit fixture assessment', 'command_id' => $fixture->command(),
    ];
    $second = $repository->createAssessment($data);
    $first = $repository->createAssessment(array_replace($data, ['version' => 1, 'command_id' => $fixture->command()]));
    expect($repository->assessmentsForOrder($graph['order']->id)->modelKeys())->toBe([$first->id, $second->id])
        ->and($second->classification)->toBe(WarrantyClassification::Warranty)
        ->and($second->rule_snapshot)->toBe(['explicit' => 'service decision'])
        ->and($second->assessed_by)->toBe($fixture->actor->id)
        ->and($second->handoverEvidence?->id)->toBe($evidence->id)
        ->and($second->productWarrantyRule?->id)->toBe($rule->id);
    expect(fn () => $repository->createAssessment(array_replace($data, ['command_id' => $fixture->command()])))
        ->toThrow(QueryException::class);
});

it('appends typed case and order histories with explicit command actor time and document', function (): void {
    $fixture = new RmaSchemaFixture;
    $graph = rmaRepositoryGraph($fixture);
    $repository = app(RepairStatusHistoryRepositoryInterface::class);
    $data = [
        'repair_request_id' => $graph['request']->id, 'repair_request_item_id' => $graph['member']->id,
        'item_instance_id' => $fixture->serial->id, 'state_dimension' => 'claim', 'to_state' => 'active',
        'actor_id' => $fixture->actor->id, 'occurred_at' => RmaSchemaFixture::TIME,
        'reason' => 'Explicit claim history', 'metadata' => ['source' => 'test'],
        'command_id' => $graph['command']->id, 'event_sequence' => 2,
    ];
    $claimHistory = $repository->append($data);
    $caseHistory = $repository->append(array_replace($data, [
        'repair_request_item_id' => null, 'item_instance_id' => null, 'state_dimension' => 'case',
        'to_state' => 'open', 'event_sequence' => 1,
    ]));
    $document = $fixture->document();
    $orderHistory = $repository->append(array_replace($data, [
        'repair_request_id' => null, 'repair_order_id' => $graph['order']->id,
        'state_dimension' => 'warranty', 'to_state' => 'pending_assessment',
        'event_sequence' => 3, 'authorization_document_id' => $document->id,
    ]));
    expect($repository->forRequest($graph['request']->id)->modelKeys())->toBe([$caseHistory->id, $claimHistory->id])
        ->and($repository->forOrder($graph['order']->id)->modelKeys())->toBe([$orderHistory->id])
        ->and($orderHistory->authorization_document_id)->toBe($document->id)
        ->and($claimHistory->actor_id)->toBe($fixture->actor->id)
        ->and($claimHistory->metadata)->toBe(['source' => 'test'])
        ->and($claimHistory->occurred_at->format('Y-m-d H:i:s.u'))->toBe(RmaSchemaFixture::TIME);
    expect(fn () => $repository->append($data))->toThrow(QueryException::class);
});

it('rejects unsupported persistence attributes instead of opening a generic mutation path', function (): void {
    expect(fn () => app(RepairCommandRepositoryInterface::class)->create(['status' => 'completed']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(RepairCaseRepositoryInterface::class)->createRequest(['closed_at' => RmaSchemaFixture::TIME]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(RepairCaseRepositoryInterface::class)->createOrder(['execution_status' => 'completed']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(WarrantyRepositoryInterface::class)->createEvidence(['id' => 1]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(RepairStatusHistoryRepositoryInterface::class)->append(['updated_at' => RmaSchemaFixture::TIME]))->toThrow(InvalidArgumentException::class);
});

it('exposes only the approved public persistence methods on contracts and implementations', function (string $contract, string $implementation, array $methods): void {
    foreach ([$contract, $implementation] as $type) {
        $public = array_map(fn (ReflectionMethod $method): string => $method->getName(), (new ReflectionClass($type))->getMethods(ReflectionMethod::IS_PUBLIC));
        sort($public);
        sort($methods);
        expect($public)->toBe($methods);
    }
})->with([
    [RepairCommandRepositoryInterface::class, RepairCommandRepository::class, ['find', 'findByIdentity', 'create', 'complete']],
    [RepairCaseRepositoryInterface::class, RepairCaseRepository::class, ['serialForUpdate', 'originForUpdate', 'ownerForUpdate', 'createRequest', 'findRequest', 'findRequestForUpdate', 'createMember', 'findMember', 'membersForRequest', 'createOrder', 'findOrder', 'orderForMember', 'findOrderForUpdate', 'findActiveClaim', 'findActiveClaimForUpdate']],
    [WarrantyRepositoryInterface::class, WarrantyRepository::class, ['itemForUpdate', 'documentForUpdate', 'latestRuleVersion', 'latestAssessment', 'currentEvidence', 'evidenceSuccessor', 'createRule', 'findApplicableRule', 'createEvidence', 'findEvidence', 'evidenceForSerial', 'createAssessment', 'assessmentsForOrder']],
    [RepairStatusHistoryRepositoryInterface::class, RepairStatusHistoryRepository::class, ['append', 'forRequest', 'forOrder']],
]);
