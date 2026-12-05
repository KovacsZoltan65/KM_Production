<?php

use App\Enums\WarrantyClassification;
use App\Models\RepairCommand;
use App\Models\RepairOrder;
use App\Services\Admin\RmaService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\RmaServiceFixture;

// Real root commits, fresh guarded database per test; no enclosing test transaction.
beforeEach(function (): void {
    RefreshDatabaseState::$migrated = false;
    Artisan::call('migrate:fresh', ['--seeder' => RolesAndPermissionsSeeder::class]);
});

it('rolls back real persisted work at each command boundary and permits identical retry', function (string $boundary): void {
    $f = new RmaServiceFixture;
    $second = $f->secondSerial();
    $fault = new class
    {
        public bool $armed = true;

        public int $members = 0;
    };
    DB::listen(function (QueryExecuted $query) use ($boundary, $fault): void {
        $sql = strtolower(str_replace('`', '"', $query->sql));
        $fault->members += str_starts_with($sql, 'insert into "repair_request_items"') ? 1 : 0;
        $hit = match ($boundary) {
            'second_member' => str_starts_with($sql, 'insert into "repair_request_items"') && $fault->members === 2,
            'history' => str_starts_with($sql, 'insert into "repair_status_histories"'),
            'audit' => str_starts_with($sql, 'insert into "activity_log"'),
            'completion' => str_starts_with($sql, 'update "repair_commands"'),
            default => false,
        };
        if ($fault->armed && $hit) {
            $fault->armed = false;
            throw new RuntimeException('Injected persistence failure');
        }
    });
    $operation = fn () => app(RmaService::class)->openCase('retry', $f->data->owner->id, 'Reporter', [], [$f->member(), $f->member($second)]);
    expect($operation)->toThrow(RuntimeException::class, 'Injected persistence failure');
    foreach (['repair_commands', 'repair_requests', 'repair_request_items', 'repair_orders', 'active_repair_claims', 'repair_status_histories', 'activity_log'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
    expect(DB::transactionLevel())->toBe(0)->and(DB::getPdo()->inTransaction())->toBeFalse();
    $result = $operation();
    expect($result['id'])->toBeGreaterThan(0)->and(RepairCommand::firstOrFail()->status->value)->toBe('completed')
        ->and(DB::table('active_repair_claims')->count())->toBe(2)
        ->and($operation())->toBe($result)->and(DB::table('activity_log')->count())->toBe(1);
})->with(['second_member', 'history', 'audit', 'completion']);

it('does not disturb a rejected Laravel or PDO caller transaction', function (string $kind): void {
    $f = new RmaServiceFixture;
    $pdo = DB::getPdo();
    if ($kind === 'laravel') {
        DB::beginTransaction();
    } else {
        $pdo->beginTransaction();
    }
    try {
        DB::table('customers')->where('id', $f->data->owner->id)->update(['name' => 'Unrelated caller work']);
        expect(fn () => $f->open())->toThrow(LogicException::class, 'unowned root')
            ->and($pdo->inTransaction())->toBeTrue()
            ->and(DB::transactionLevel())->toBe($kind === 'laravel' ? 1 : 0)
            ->and(DB::table('customers')->where('id', $f->data->owner->id)->value('name'))->toBe('Unrelated caller work')
            ->and(RepairCommand::count())->toBe(0);
    } finally {
        if ($kind === 'laravel') {
            DB::rollBack();
        } else {
            $pdo->rollBack();
        }
    }
    expect($f->data->owner->fresh()?->name)->toBe($f->data->owner->name)
        ->and(DB::transactionLevel())->toBe(0)->and($pdo->inTransaction())->toBeFalse();
})->with(['laravel', 'pdo']);

it('rolls back a multi-serial conflict without leaving a partial second case', function (): void {
    $f = new RmaServiceFixture;
    $second = $f->secondSerial();
    $f->open('winner');
    expect(fn () => app(RmaService::class)->openCase('loser', $f->data->owner->id, 'Reporter', [], [$f->member($second), $f->member()]))->toThrow(DomainException::class);
    expect(DB::table('repair_requests')->count())->toBe(1)->and(DB::table('repair_request_items')->count())->toBe(1)
        ->and(DB::table('active_repair_claims')->where('item_instance_id', $second->id)->exists())->toBeFalse()
        ->and(RepairCommand::count())->toBe(1)->and(DB::table('activity_log')->count())->toBe(1);
});

it('rolls back warranty facts and history on audit failure', function (string $operation): void {
    $f = new RmaServiceFixture;
    $f->open();
    $rule = $operation === 'assessment' ? $f->rule() : null;
    $evidence = $operation === 'assessment' ? $f->handover() : null;
    $counts = [];
    foreach (['repair_commands', 'product_warranty_rules', 'product_handover_evidences', 'warranty_assessments', 'repair_status_histories', 'activity_log'] as $table) {
        $counts[$table] = DB::table($table)->count();
    }
    $fault = new class
    {
        public bool $armed = true;
    };
    DB::listen(function (QueryExecuted $query) use ($fault): void {
        if ($fault->armed && str_starts_with(strtolower(str_replace('`', '"', $query->sql)), 'insert into "activity_log"')) {
            $fault->armed = false;
            throw new RuntimeException('Audit storage failure');
        }
    });
    $work = match ($operation) {
        'rule' => fn () => $f->rule(),
        'evidence' => fn () => $f->handover(),
        'assessment' => fn () => app(RmaService::class)->assessWarranty('assess', RepairOrder::firstOrFail()->id, WarrantyClassification::Warranty, 'Proof verified', $evidence['id'], $rule['id']),
        default => throw new InvalidArgumentException,
    };
    expect($work)->toThrow(RuntimeException::class, 'Audit storage failure');
    foreach ($counts as $table => $count) {
        expect(DB::table($table)->count())->toBe($count);
    }
    expect(DB::transactionLevel())->toBe(0)->and(DB::getPdo()->inTransaction())->toBeFalse();
})->with(['rule', 'evidence', 'assessment']);

it('fails closed when the existing audit infrastructure is disabled or buffered', function (string $setting): void {
    $f = new RmaServiceFixture;
    config([$setting => $setting === 'activitylog.buffer.enabled']);
    expect(fn () => $f->open())->toThrow(LogicException::class)
        ->and(RepairCommand::count())->toBe(0)->and(DB::table('repair_requests')->count())->toBe(0);
})->with(['activitylog.enabled', 'activitylog.buffer.enabled']);
