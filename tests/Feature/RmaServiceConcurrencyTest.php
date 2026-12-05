<?php

use App\Models\RepairOrder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;
use Tests\Support\RmaServiceFixture;

// Real root commits, fresh guarded database per test; no enclosing test transaction.
beforeEach(function (): void {
    RefreshDatabaseState::$migrated = false;
    Artisan::call('migrate:fresh', ['--seeder' => RolesAndPermissionsSeeder::class]);
});

it('serializes competing MySQL service commands and verifies their committed outcomes', function (string $scenario): void {
    if (DB::getDriverName() !== 'mysql') {
        Assert::markTestSkipped('Independent-process MySQL command race; SQLite is not locking evidence.');
    }
    $f = new RmaServiceFixture;
    $data = ['owner' => $f->data->owner->id, 'members' => [$f->member()]];
    $operation = 'case';
    $beforeCommands = 0;
    if ($scenario === 'multi_serial') {
        $data['members'][] = $f->member($f->secondSerial());
    }
    if ($scenario === 'rules') {
        $operation = 'rule';
        $data = ['item' => $f->data->serial->item_id, 'effective' => '2026-01-01'];
    }
    if ($scenario === 'evidence') {
        $operation = 'evidence';
        $predecessor = $f->handover();
        $data = ['serial' => $f->data->serial->id, 'owner' => $f->data->owner->id, 'document' => $f->document()->id, 'predecessor' => $predecessor['id']];
        $beforeCommands = 1;
    }
    if ($scenario === 'assessments') {
        $operation = 'assessment';
        $f->open();
        $data = ['order' => RepairOrder::firstOrFail()->id];
        $beforeCommands = 1;
    }
    $prefix = tempnam(sys_get_temp_dir(), 'rma-race-');
    $files = [$prefix];
    $processes = [];
    try {
        foreach (['a', 'b'] as $label) {
            $inputFile = $prefix.'.'.$label.'.json';
            $started = $prefix.'.'.$label.'.started';
            $ready = $prefix.'.'.$label.'.ready';
            $release = $prefix.'.release';
            array_push($files, $inputFile, $started, $ready, $release);
            $peerData = $data;
            if ($scenario === 'rules' && $label === 'b') {
                $peerData['effective'] = '2025-01-01';
            }
            $input = ['actor' => $f->data->actor->id, 'operation' => $operation,
                'key' => $scenario === 'duplicate' ? 'same' : $label, 'data' => $peerData,
                'started' => $started, 'ready' => $ready, 'release' => $release, 'hold' => $label === 'a',
                'disk_root' => Storage::disk('rma_service_test')->path('')];
            file_put_contents($inputFile, json_encode($input, JSON_THROW_ON_ERROR));
            $processes[$label] = new Process([PHP_BINARY, '-d', 'xdebug.mode=off', base_path('tests/Support/rma-service-worker.php'), $inputFile], base_path(), null, null, 120);
            $processes[$label]->start();
            $deadline = microtime(true) + 60;
            $signal = $label === 'a' ? $ready : $started;
            while (! file_exists($signal)) {
                if (! $processes[$label]->isRunning() || microtime(true) > $deadline) {
                    Assert::fail('Worker '.$label.' did not reach command barrier: '.$processes[$label]->getErrorOutput().$processes[$label]->getOutput());
                }
                usleep(10000);
            }
        }
        // Observe the actual blocked peer SQL while the winner's transaction remains uncommitted.
        $waiting = false;
        $deadline = microtime(true) + 10;
        while (! $waiting && microtime(true) < $deadline) {
            foreach (DB::select('SHOW PROCESSLIST') as $row) {
                $sql = strtolower((string) ($row->Info ?? ''));
                if ((int) $row->Time >= 1 && (str_contains($sql, 'for update') || str_starts_with($sql, 'insert into `repair_commands`'))) {
                    $waiting = true;
                }
            }
            if (! $waiting) {
                usleep(20000);
            }
        }
        expect($waiting)->toBeTrue()->and(DB::table('repair_commands')->count())->toBe($beforeCommands);
        file_put_contents($prefix.'.release', 'release');
        $outputs = [];
        foreach ($processes as $label => $process) {
            $process->wait();
            expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
            $outputs[$label] = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        }
        expect($outputs['a']['ok'])->toBeTrue();
        if (in_array($scenario, ['cases', 'multi_serial', 'evidence'], true)) {
            expect($outputs['b']['ok'])->toBeFalse()->and(DB::table('repair_commands')->count())->toBe($beforeCommands + 1);
        } else {
            expect($outputs['b']['ok'])->toBeTrue();
            if ($scenario === 'duplicate') {
                expect($outputs['b']['result'])->toBe($outputs['a']['result'])->and(DB::table('repair_commands')->count())->toBe(1);
            } else {
                $table = $scenario === 'rules' ? 'product_warranty_rules' : 'warranty_assessments';
                expect(DB::table($table)->orderBy('version')->pluck('version')->map(fn ($v): int => (int) $v)->all())->toBe([1, 2]);
            }
        }
        expect(DB::table('repair_commands')->where('status', 'processing')->count())->toBe(0)
            ->and(DB::table('activity_log')->where('log_name', 'rma')->count())->toBe(DB::table('repair_commands')->count());
        if ($operation === 'case') {
            $count = $scenario === 'multi_serial' ? 2 : 1;
            expect(DB::table('repair_requests')->count())->toBe(1)->and(DB::table('repair_request_items')->count())->toBe($count)
                ->and(DB::table('repair_orders')->count())->toBe($count)->and(DB::table('active_repair_claims')->count())->toBe($count);
        }
        if ($operation === 'evidence') {
            expect(DB::table('product_handover_evidences')->count())->toBe(2);
        }
    } finally {
        file_put_contents($prefix.'.release', 'release');
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
        foreach (array_unique($files) as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
})->with(['cases', 'duplicate', 'multi_serial', 'rules', 'evidence', 'assessments']);
