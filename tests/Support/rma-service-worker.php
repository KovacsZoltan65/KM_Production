<?php

// Test-only competing command process. Uses inherited guarded test configuration, never credentials in argv.
use App\Enums\WarrantyClassification;
use App\Enums\WarrantyDurationUnit;
use App\Models\User;
use App\Services\Admin\RmaService;
use App\Support\Testing\TestEnvironmentGuard;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
TestEnvironmentGuard::assertLaravelConfiguration($app->make('config'));
if (DB::getDriverName() !== 'mysql') {
    throw new LogicException('MySQL worker only.');
}
/** @var array{actor: int, operation: string, key: string, data: array<string, mixed>, started: string, ready: string, release: string, hold: bool, disk_root: string} $input */
$input = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
config(['filesystems.disks.rma_service_test' => ['driver' => 'local', 'root' => $input['disk_root'], 'throw' => true]]);
Auth::login(User::findOrFail($input['actor']));
DB::statement('SET SESSION innodb_lock_wait_timeout=90');
$held = false;
DB::listen(function (QueryExecuted $query) use ($input, &$held): void {
    if ($input['hold'] && ! $held && str_starts_with(strtolower($query->sql), 'insert into `activity_log`')) {
        $held = true;
        file_put_contents($input['ready'], 'ready');
        $deadline = microtime(true) + 90;
        while (! file_exists($input['release'])) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Parent release timeout.');
            }
            usleep(10000);
        }
    }
});
file_put_contents($input['started'], 'started');
$service = app(RmaService::class);
$d = $input['data'];
try {
    $result = match ($input['operation']) {
        'case' => $service->openCase($input['key'], $d['owner'], 'Reporter', [], $d['members']),
        'rule' => $service->publishRule($input['key'], $d['item'], CarbonImmutable::parse($d['effective'], 'UTC'), 12, WarrantyDurationUnit::Month, 'Rule'),
        'evidence' => $service->recordHandover($input['key'], $d['serial'], $d['owner'], CarbonImmutable::parse('2026-01-31', 'UTC'), 'Correction', $d['document'], $d['predecessor']),
        'assessment' => $service->assessWarranty($input['key'], $d['order'], WarrantyClassification::PendingAssessment, 'Concurrent review'),
        default => throw new InvalidArgumentException('Unsupported worker operation.'),
    };
    echo json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR);
} catch (DomainException $exception) {
    echo json_encode(['ok' => false, 'error' => $exception->getMessage()], JSON_THROW_ON_ERROR);
}
