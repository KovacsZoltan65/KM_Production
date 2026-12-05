<?php

use App\Models\Customer;
use App\Repositories\Contracts\RepairCaseRepositoryInterface;
use App\Repositories\Contracts\WarrantyRepositoryInterface;
use App\Services\Admin\RmaService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;
use Tests\Support\RmaSchemaFixture;
use Tests\Support\RmaServiceFixture;

// Real root commits, fresh guarded database per test; no enclosing test transaction.
beforeEach(function (): void {
    RefreshDatabaseState::$migrated = false;
    Artisan::call('migrate:fresh', ['--seeder' => RolesAndPermissionsSeeder::class]);
});

it('requires caller transactions for the added locking and version reads', function (): void {
    $cases = app(RepairCaseRepositoryInterface::class);
    $warranty = app(WarrantyRepositoryInterface::class);
    foreach (['serialForUpdate', 'originForUpdate', 'ownerForUpdate'] as $method) {
        expect(fn () => $cases->{$method}(999))->toThrow(LogicException::class);
    }
    foreach (['itemForUpdate', 'documentForUpdate', 'latestRuleVersion', 'latestAssessment', 'currentEvidence', 'evidenceSuccessor'] as $method) {
        expect(fn () => $warranty->{$method}(999))->toThrow(LogicException::class);
    }
    DB::transaction(function () use ($cases, $warranty): void {
        foreach (['serialForUpdate', 'originForUpdate', 'ownerForUpdate'] as $method) {
            expect($cases->{$method}(999))->toBeNull();
        }
        foreach (['itemForUpdate', 'documentForUpdate', 'latestRuleVersion', 'latestAssessment', 'currentEvidence', 'evidenceSuccessor'] as $method) {
            expect($warranty->{$method}(999))->toBeNull();
        }
    });
});

it('retains the additional repository row locks until the caller releases the MySQL root', function (string $record): void {
    if (DB::getDriverName() !== 'mysql') {
        Assert::markTestSkipped('MySQL independent-connection row-lock proof.');
    }
    $f = new RmaServiceFixture;
    $document = $f->document();
    [$contract, $method, $table, $id] = match ($record) {
        'serial' => [RepairCaseRepositoryInterface::class, 'serialForUpdate', 'item_instances', $f->data->serial->id],
        'origin' => [RepairCaseRepositoryInterface::class, 'originForUpdate', 'production_orders', $f->data->origin->id],
        'owner' => [RepairCaseRepositoryInterface::class, 'ownerForUpdate', 'customers', $f->data->owner->id],
        'item' => [WarrantyRepositoryInterface::class, 'itemForUpdate', 'items', $f->data->serial->item_id],
        'document' => [WarrantyRepositoryInterface::class, 'documentForUpdate', 'documents', $document->id],
        default => throw new InvalidArgumentException,
    };
    config(['database.connections.rma_extension_peer' => config('database.connections.mysql')]);
    $peer = DB::connection('rma_extension_peer');
    $peer->statement('SET SESSION innodb_lock_wait_timeout=1');
    try {
        DB::beginTransaction();
        expect(app($contract)->{$method}($id))->not->toBeNull();
        expect(fn () => $peer->transaction(fn () => $peer->table($table)->where('id', $id)->lockForUpdate()->first()))->toThrow(QueryException::class);
        DB::commit();
        expect($peer->transaction(fn () => $peer->table($table)->where('id', $id)->lockForUpdate()->first()))->not->toBeNull();
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        DB::purge('rma_extension_peer');
    }
})->with(['serial', 'origin', 'owner', 'item', 'document']);

it('resolves corrected ownership from current rows despite an older MySQL read view', function (): void {
    $f = new RmaServiceFixture;
    $document = $f->document();
    $first = $f->data->handover($document->id);
    $command = $f->data->command();
    $owner = Customer::factory()->create();
    $warranty = app(WarrantyRepositoryInterface::class);
    $peer = DB::connection();
    if (DB::getDriverName() === 'mysql') {
        expect(DB::selectOne('SELECT @@transaction_isolation AS isolation_level')->isolation_level)->toBe('REPEATABLE-READ');
        config(['database.connections.rma_ownership_peer' => config('database.connections.mysql')]);
        $peer = DB::connection('rma_ownership_peer');
    }
    try {
        DB::beginTransaction();
        expect($warranty->findEvidence($first)?->recipient_customer_id)->toBe($f->data->owner->id);
        // MySQL peer commits after the root's consistent-read snapshot was opened.
        // An earlier corrected event date prevents ORDER BY from hiding a stale predecessor.
        $corrected = $peer->table('product_handover_evidences')->insertGetId([
            'item_instance_id' => $f->data->serial->id, 'recipient_customer_id' => $owner->id,
            'handed_over_at' => '2026-01-01 10:00:00.123456', 'handover_reference' => 'Corrected recipient and date',
            'evidence_document_id' => $document->id, 'verified_by' => $f->data->actor->id,
            'verified_at' => RmaSchemaFixture::TIME, 'supersedes_evidence_id' => $first,
            'command_id' => $command, 'created_at' => RmaSchemaFixture::TIME,
        ]);
        app(RepairCaseRepositoryInterface::class)->serialForUpdate($f->data->serial->id);
        expect($warranty->currentEvidence($f->data->serial->id)?->id)->toBe($corrected)
            ->and($warranty->currentEvidence($f->data->serial->id)?->recipient_customer_id)->toBe($owner->id);
        DB::commit();
        expect(fn () => $f->open('previous-owner'))->toThrow(DomainException::class);
        $opened = app(RmaService::class)->openCase('corrected-owner', $owner->id, 'Reporter', [], [$f->member()]);
        expect(app(RepairCaseRepositoryInterface::class)->findRequest($opened['id'])?->owner_customer_id)->toBe($owner->id);
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        if (DB::getDriverName() === 'mysql') {
            DB::purge('rma_ownership_peer');
        }
    }
});
