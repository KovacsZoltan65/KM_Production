<?php

use App\Repositories\Contracts\RepairCaseRepositoryInterface;
use App\Repositories\Contracts\RepairCommandRepositoryInterface;
use App\Repositories\Contracts\RepairStatusHistoryRepositoryInterface;
use App\Repositories\Contracts\WarrantyRepositoryInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;
use Tests\Support\RmaSchemaFixture;

// Real root transactions and independent connections; no enclosing RefreshDatabase transaction.
uses(DatabaseMigrations::class);

it('requires caller-owned transactions for locking reads without starting one', function (): void {
    $cases = app(RepairCaseRepositoryInterface::class);
    expect(DB::transactionLevel())->toBe(0);
    foreach (['findRequestForUpdate', 'findOrderForUpdate', 'findActiveClaimForUpdate'] as $method) {
        expect(fn () => $cases->{$method}(999))->toThrow(LogicException::class);
        expect(DB::transactionLevel())->toBe(0);
    }
});

it('rolls back all repository writes and the trigger claim when the caller root fails', function (): void {
    $fixture = new RmaSchemaFixture;
    $serialBefore = $fixture->serial->refresh()->getAttributes();
    $document = $fixture->document();
    $commands = app(RepairCommandRepositoryInterface::class);
    $cases = app(RepairCaseRepositoryInterface::class);
    $warranty = app(WarrantyRepositoryInterface::class);
    $histories = app(RepairStatusHistoryRepositoryInterface::class);
    expect(DB::transactionLevel())->toBe(0);

    expect(fn () => DB::transaction(function () use ($fixture, $document, $commands, $cases, $warranty, $histories): void {
        $command = $commands->create([
            'command_type' => 'caller_test', 'idempotency_key' => 'rollback',
            'payload_hash' => hash('sha256', 'rollback', true), 'actor_id' => $fixture->actor->id,
        ]);
        $request = $cases->createRequest([
            'case_number' => 'RMA-rollback', 'owner_customer_id' => $fixture->owner->id,
            'created_by' => $fixture->actor->id, 'creator_employee_id' => $fixture->employee->id,
            'reporter_name' => 'Fixture', 'reporter_contact_snapshot' => [], 'owner_snapshot' => [],
            'opening_command_id' => $command->id,
        ]);
        $memberData = $fixture->memberData($request->id);
        $memberData['origin_evidence'] = [];
        $member = $cases->createMember($memberData);
        $order = $cases->createOrder(['repair_request_item_id' => $member->id, 'work_order_number' => 'WO-rollback']);
        $rule = $warranty->createRule([
            'item_id' => $fixture->serial->item_id, 'version' => 1, 'effective_from' => RmaSchemaFixture::TIME,
            'duration_value' => 12, 'duration_unit' => 'month', 'rule_reference' => 'Fixture',
            'approved_by' => $fixture->actor->id, 'approved_at' => RmaSchemaFixture::TIME, 'command_id' => $command->id,
        ]);
        $evidence = $warranty->createEvidence([
            'item_instance_id' => $fixture->serial->id, 'recipient_customer_id' => $fixture->owner->id,
            'handed_over_at' => RmaSchemaFixture::TIME, 'handover_reference' => 'Fixture',
            'evidence_document_id' => $document->id, 'verified_by' => $fixture->actor->id,
            'verified_at' => RmaSchemaFixture::TIME, 'command_id' => $command->id,
        ]);
        $warranty->createAssessment([
            'repair_order_id' => $order->id, 'item_instance_id' => $fixture->serial->id,
            'subject_item_id' => $fixture->serial->item_id, 'version' => 1, 'classification' => 'pending_assessment',
            'handover_evidence_id' => $evidence->id, 'product_warranty_rule_id' => $rule->id,
            'rule_snapshot' => [], 'assessed_by' => $fixture->actor->id, 'assessed_at' => RmaSchemaFixture::TIME,
            'justification' => 'Caller-supplied fixture', 'command_id' => $command->id,
        ]);
        $histories->append([
            'repair_request_id' => $request->id, 'state_dimension' => 'case', 'to_state' => 'open',
            'actor_id' => $fixture->actor->id, 'occurred_at' => RmaSchemaFixture::TIME,
            'reason' => 'Fixture', 'metadata' => [], 'command_id' => $command->id, 'event_sequence' => 1,
        ]);
        $commands->complete($command->id, 'repair_request', $request->id, ['id' => $request->id], Carbon::now('UTC'));
        expect(DB::transactionLevel())->toBe(1)
            ->and($cases->findActiveClaim($fixture->serial->id)?->repair_request_item_id)->toBe($member->id);

        // A caller fault, not a claim of implemented service/audit orchestration.
        throw new RuntimeException('caller fault');
    }))->toThrow(RuntimeException::class, 'caller fault');

    foreach (['repair_commands', 'repair_requests', 'repair_request_items', 'repair_orders', 'active_repair_claims', 'product_warranty_rules', 'product_handover_evidences', 'warranty_assessments', 'repair_status_histories'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
    expect(DB::transactionLevel())->toBe(0)
        ->and($fixture->serial->fresh()?->getAttributes())->toBe($serialBefore)
        ->and(DB::table('stock_movements')->count())->toBe(0);
});

it('holds repository locking reads until the caller releases the MySQL root', function (string $method, string $table, string $key): void {
    if (DB::getDriverName() !== 'mysql') {
        Assert::markTestSkipped('MySQL two-connection locking verification; SQLite is not locking proof.');
    }

    $fixture = new RmaSchemaFixture;
    $request = $fixture->request();
    $member = $fixture->member($request);
    $order = $fixture->order($member);
    $id = match ($key) {
        'case' => $request,
        'order' => $order,
        'serial' => $fixture->serial->id,
        default => throw new InvalidArgumentException('Unknown locking fixture key.'),
    };
    $column = $key === 'serial' ? 'item_instance_id' : 'id';
    config(['database.connections.rma_repository_peer' => config('database.connections.mysql')]);
    $peer = DB::connection('rma_repository_peer');
    $peer->statement('SET SESSION innodb_lock_wait_timeout=1');

    try {
        DB::beginTransaction();
        $record = app(RepairCaseRepositoryInterface::class)->{$method}($id);
        expect($record)->not->toBeNull()
            ->and(DB::transactionLevel())->toBe(1);
        $peer->beginTransaction();
        try {
            $peer->table($table)->where($column, $id)->lockForUpdate()->first();
            Assert::fail('The peer must wait for the caller-owned lock.');
        } catch (QueryException $exception) {
            expect((int) $exception->errorInfo[1])->toBe(1205);
        } finally {
            $peer->rollBack();
        }
        DB::rollBack();
        $peer->beginTransaction();
        expect($peer->table($table)->where($column, $id)->lockForUpdate()->first())->not->toBeNull();
        $peer->commit();
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        if ($peer->transactionLevel() > 0) {
            $peer->rollBack();
        }
        DB::purge('rma_repository_peer');
    }
})->with([
    ['findRequestForUpdate', 'repair_requests', 'case'],
    ['findOrderForUpdate', 'repair_orders', 'order'],
    ['findActiveClaimForUpdate', 'active_repair_claims', 'serial'],
]);
