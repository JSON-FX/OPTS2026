<?php

namespace Tests\Feature;

use App\Models\FundType;
use App\Models\Office;
use App\Models\Particular;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowStep;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PlanningLocalConcurrencyTest extends TestCase
{
    public function test_simultaneous_epa_import_reconciliation_and_release_keep_one_record_per_operation(): void
    {
        $database = tempnam(sys_get_temp_dir(), 'opts-planning-test-');
        $payloadFile = tempnam(sys_get_temp_dir(), 'opts-planning-payload-');
        $barrier = $database.'.start';
        $original = config('database.connections.sqlite.database');
        $processes = [];

        try {
            config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $database]);
            DB::purge('sqlite');
            $this->artisan('migrate', ['--force' => true])->assertSuccessful();
            $this->artisan('opts:provision-planning-local-actor')->assertSuccessful();
            $actor = User::where('email', 'procurement-planning-local@integration.invalid')->firstOrFail();
            $office = Office::factory()->create(['sso_id' => 71, 'abbreviation' => 'MBO']);
            $workflow = Workflow::factory()->pr()->create();
            WorkflowStep::factory()->forWorkflow($workflow)->forOffice($office)->create();
            $payload = [
                'idempotency_key' => (string) Str::uuid(), 'office_sso_id' => 71,
                'purpose' => 'Concurrent test request', 'project_title' => 'Test supplies',
                'fund_type_id' => FundType::factory()->create(['is_active' => true])->id,
                'particular_id' => Particular::factory()->create(['is_active' => true])->id,
                'amount_centavos' => 10000,
                'items' => [['description' => 'Paper', 'unit' => 'ream', 'quantity' => '1', 'unit_cost_centavos' => 10000, 'total_centavos' => 10000]],
                'source' => [
                    'app_id' => 1, 'app_version' => 1, 'fiscal_year' => 2027, 'app_digest' => str_repeat('a', 64),
                    'app_entry_id' => 1, 'project_id' => 1, 'ppmp_id' => 1, 'ppmp_version' => 1,
                    'ppmp_digest' => str_repeat('b', 64), 'office_name' => 'Budget Office', 'office_abbreviation' => 'MBO',
                    'funding' => 'General Fund', 'mode' => 'Competitive Bidding',
                ],
            ];
            $payload['source']['registration_basis'] = $payload['registration_basis'] = 'indicative_epa';
            $payload['pr_digest'] = str_repeat('c', 64);
            $payload['items'][0]['source_app_entry_id'] = 1;
            $payload['items'][0]['source_item_key'] = (string) Str::uuid();
            $code = <<<'PHP'
                require $argv[1].'/vendor/autoload.php';
                $app = require $argv[1].'/bootstrap/app.php';
                $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $argv[2], 'planning_local.actor_id' => (int) $argv[5]]);
                Illuminate\Support\Facades\DB::purge('sqlite');
                Illuminate\Support\Facades\DB::statement('PRAGMA busy_timeout=10000');
                $office = App\Models\Office::where('sso_id', 71)->firstOrFail();
                $mock = Mockery::mock(App\Services\SSOOfficeService::class);
                $mock->shouldReceive('resolve')->andReturn($office);
                $app->instance(App\Services\SSOOfficeService::class, $mock);
                $deadline = microtime(true) + 10;
                while (! file_exists($argv[4])) {
                    if (microtime(true) > $deadline) { throw new RuntimeException('Test barrier timeout'); }
                    usleep(1000);
                }
                $job = json_decode(file_get_contents($argv[3]), true, flags: JSON_THROW_ON_ERROR);
                $service = $app->make(App\Services\PlanningLocalImport::class);
                $result = $job['operation'] === 'create' ? $service->create($job['payload'])
                    : $service->recordEpaEvent($job['key'], $job['operation'], $job['payload']);
                echo json_encode($result, JSON_THROW_ON_ERROR);
                PHP;
            $run = function (string $operation, array $data) use ($payloadFile, $payload, $barrier, $database, $actor, $code, &$processes) {
                if (file_exists($barrier)) {
                    unlink($barrier);
                }
                file_put_contents($payloadFile, json_encode(['key' => $payload['idempotency_key'], 'operation' => $operation, 'payload' => $data], JSON_THROW_ON_ERROR));
                $processes = [];
                foreach ([1, 2] as $index) {
                    $processes[] = $process = new Process([
                        PHP_BINARY, '-d', 'error_reporting=22527', '-r', $code,
                        base_path(), $database, $payloadFile, $barrier, (string) $actor->id,
                    ], base_path(), [
                        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database,
                        'CACHE_STORE' => 'array', 'LOG_CHANNEL' => 'stderr',
                    ]);
                    $process->start();
                }
                touch($barrier);
                $results = [];
                foreach ($processes as $process) {
                    $process->wait();
                    $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
                    $results[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                }
                return $results;
            };
            $results = $run('create', $payload);
            $this->assertSame($results[0]['receipt'], $results[1]['receipt']);
            $this->assertSame(1, count(array_filter(array_column($results, 'created'))));
            $final = ['revision' => 1, 'pr_digest' => $payload['pr_digest'], 'final_app_id' => 2, 'final_app_version' => 2, 'final_app_digest' => str_repeat('d', 64)];
            $reconciled = $run('reconcile', $final + [
                'previous_pr_digest' => $payload['pr_digest'], 'purchasing_review_digest' => $payload['pr_digest'],
                'twg_review_digest' => $payload['pr_digest'], 'items' => $payload['items'], 'amount_centavos' => $payload['amount_centavos'],
            ]);
            $this->assertSame($reconciled[0], $reconciled[1]);
            $released = $run('release', $final + [
                'authorized_by' => 'BAC Secretariat', 'funding_reference' => 'Budget authority',
                'funding_effective_on' => today()->toDateString(), 'reconciliation_digest' => $reconciled[0]['reconciliation_digest'],
            ]);
            $this->assertSame($released[0], $released[1]);
            $this->assertSame('released', $released[0]['epa_status']);
            $this->assertDatabaseCount('planning_epa_events', 2);
            foreach (['procurements', 'transactions', 'purchase_requests', 'planning_local_receipts'] as $table) {
                $this->assertDatabaseCount($table, 1);
            }
            $this->assertDatabaseHas('reference_sequences', ['category' => 'PR', 'last_sequence' => 1]);
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
            DB::purge('sqlite');
            config(['database.connections.sqlite.database' => $original]);
            foreach ([$database, $database.'-wal', $database.'-shm', $payloadFile, $barrier] as $file) {
                if (file_exists($file)) {
                    unlink($file);
                }
            }
        }
    }
}
