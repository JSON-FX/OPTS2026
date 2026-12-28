<?php

namespace Tests\Feature;

use App\Enums\SsoRole;
use App\Models\FundType;
use App\Models\Office;
use App\Models\Particular;
use App\Models\Procurement;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\Supplier;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowStep;
use App\Services\SSOOfficeService;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MySqlDocumentReferenceConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires independent MySQL connections and PHP pcntl.');
        }
        $this->assertTrue($this->app->environment('testing'));
        $this->assertMatchesRegularExpression('/_test(?:_\d+)?$/D', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        RefreshDatabaseState::$migrated = false;
        $this->travelTo(now()->setDate(2026, 12, 9));
    }

    public static function directReferences(): array
    {
        return ['automatic' => [false], 'office-issued' => [true]];
    }

    #[DataProvider('directReferences')]
    public function test_direct_and_planning_requests_compete_for_one_annual_sequence(bool $manual): void
    {
        $this->artisan('opts:provision-planning-local-actor')->assertSuccessful();
        $actor = User::where('email', 'procurement-planning-local@integration.invalid')->firstOrFail();
        $token = Str::random(48);
        config(['planning_local.enabled' => true, 'planning_local.token' => $token, 'planning_local.actor_id' => $actor->id]);
        $requester = Office::factory()->create(['sso_id' => 71, 'abbreviation' => 'MBO']);
        $workflow = Workflow::factory()->pr()->create();
        WorkflowStep::factory()->forWorkflow($workflow)->forOffice($requester)->create();
        $this->mock(SSOOfficeService::class)->shouldReceive('resolve')->with(71)->andReturn($requester);
        $fund = FundType::factory()->create(['abbreviation' => 'SEF']);
        $particular = Particular::factory()->create();
        $procurement = Procurement::factory()->create(['end_user_id' => $requester->id]);
        $encoder = User::factory()->create(['office_id' => $requester->id]);
        $encoder->setCurrentSsoRole(SsoRole::Standard);

        $payload = [
            'idempotency_key' => (string) Str::uuid(), 'office_sso_id' => 71, 'purpose' => 'School supplies',
            'project_title' => 'Test supplies', 'fund_type_id' => $fund->id, 'particular_id' => $particular->id,
            'amount_centavos' => 10000,
            'items' => [['description' => 'Paper', 'unit' => 'ream', 'quantity' => '1', 'unit_cost_centavos' => 10000, 'total_centavos' => 10000]],
            'source' => [
                'app_id' => 1, 'app_version' => 1, 'fiscal_year' => 2027, 'app_digest' => str_repeat('a', 64),
                'app_entry_id' => 1, 'project_id' => 1, 'ppmp_id' => 1, 'ppmp_version' => 1,
                'ppmp_digest' => str_repeat('b', 64), 'office_name' => 'Budget Office', 'office_abbreviation' => 'MBO',
                'funding' => 'SEF', 'mode' => 'Competitive Bidding',
            ],
        ];
        $register = fn () => $this->withToken($token)->postJson('/api/planning-local/purchase-requests', $payload);
        $direct = fn () => $this->actingAs($encoder)->post(route('procurements.purchase-requests.store', $procurement), [
            'fund_type_id' => $fund->id, 'ref_year' => '2026', 'ref_month' => '12',
            'manual_reference' => $manual, 'reference_number' => 'PR-SEF-MBO-2026-12-001',
        ]);

        [$planningResult, $directResult] = $this->race([$register, $direct]);
        $this->assertSame('201', $planningResult);
        $this->assertContains($directResult, $manual ? ['302', 'duplicate reference'] : ['302']);

        $expected = ['PR-SEF-MBO-2026-12-001'];
        if ($directResult === '302') {
            $expected[] = 'PR-SEF-MBO-2026-12-002';
        }
        $this->assertSame(
            $expected,
            DB::table('transactions')->where('category', 'PR')->orderBy('reference_number')->pluck('reference_number')->all()
        );
        $registeredId = DB::table('planning_local_receipts')->value('transaction_id');
        $reference = DB::table('transactions')->where('id', $registeredId)->value('reference_number');
        $register()->assertOk()->assertJsonPath('reference', $reference)->assertJsonPath('transaction_id', $registeredId);
        $this->assertDatabaseCount('purchase_requests', count($expected));
        $this->assertDatabaseCount('planning_local_receipts', 1);
        $this->assertDatabaseHas('reference_sequences', ['category' => 'PR', 'year' => 2026, 'last_sequence' => count($expected)]);
    }

    public static function officeDocuments(): array
    {
        return [['PO', 'purchase-orders'], ['VCH', 'vouchers']];
    }

    #[DataProvider('officeDocuments')]
    public function test_simultaneous_manual_references_cannot_reuse_a_yearly_number_across_offices(string $category, string $resource): void
    {
        $encoder = User::factory()->create(['office_id' => Office::factory()->create()->id]);
        $encoder->setCurrentSsoRole(SsoRole::Standard);
        $supplier = Supplier::factory()->create();
        $submissions = [];
        foreach (['MBO', 'MAO-MISS'] as $officeCode) {
            $office = Office::factory()->create(['abbreviation' => $officeCode]);
            $procurement = Procurement::factory()->create(['end_user_id' => $office->id]);
            $pr = Transaction::factory()->create(['procurement_id' => $procurement->id, 'category' => 'PR', 'status' => 'Completed']);
            PurchaseRequest::factory()->create(['transaction_id' => $pr->id]);
            if ($category === 'VCH') {
                $po = Transaction::factory()->create(['procurement_id' => $procurement->id, 'category' => 'PO', 'status' => 'Completed']);
                PurchaseOrder::factory()->create(['transaction_id' => $po->id]);
            }
            $fields = $category === 'PO' ? ['supplier_id' => $supplier->id, 'contract_price' => '100.00'] : ['payee' => 'Test payee'];
            $submissions[] = fn () => $this->actingAs($encoder)->post(route("procurements.{$resource}.store", $procurement), [
                ...$fields, 'manual_reference' => true, 'reference_number' => "{$category}-{$officeCode}-2026-12-010",
            ]);
        }

        $results = $this->race($submissions);
        sort($results);
        $this->assertSame(['302', 'duplicate reference'], $results);
        $this->assertSame(1, Transaction::where('category', $category)->count());
        $this->assertDatabaseHas('reference_sequences', ['category' => $category, 'year' => 2026, 'last_sequence' => 10]);
    }

    private function race(array $submissions): array
    {
        DB::purge(); // Children must establish separate connections after fork.
        $workers = [];
        try {
            foreach ($submissions as $submit) {
                [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                stream_set_timeout($parent, 20);
                stream_set_timeout($child, 20);
                $pid = pcntl_fork();
                if ($pid === -1) {
                    $this->fail('Could not start a separate MySQL worker.');
                }
                if ($pid === 0) {
                    fclose($parent);
                    try {
                        $waiting = true;
                        DB::connection()->beforeExecuting(function ($query) use ($child, &$waiting) {
                            if ($waiting && str_starts_with($query, 'insert into `reference_sequences`')) {
                                $waiting = false;
                                fwrite($child, "ready\n");
                                if (fgets($child) !== "go\n") {
                                    throw new \RuntimeException('Sequence barrier timed out.');
                                }
                            }
                        });
                        $response = $submit();
                        $errors = $response->getStatusCode() === 302 ? session('errors') : null;
                        fwrite($child, ($errors?->has('reference_number') ? 'duplicate reference' : $response->getStatusCode())."\n");
                    } catch (\Throwable $exception) {
                        fwrite($child, $exception->getMessage()."\n");
                    }
                    fclose($child);
                    exit(0);
                }
                fclose($child);
                $workers[] = [$pid, $parent];
            }
            foreach ($workers as [, $stream]) {
                $this->assertSame("ready\n", fgets($stream), 'Both requests must reach the allocator.');
            }
            foreach ($workers as [, $stream]) {
                fwrite($stream, "go\n");
            }

            return array_map(fn ($worker) => trim((string) fgets($worker[1])), $workers);
        } finally {
            foreach ($workers as [$pid, $stream]) {
                fclose($stream);
                pcntl_waitpid($pid, $status);
            }
        }
    }
}
