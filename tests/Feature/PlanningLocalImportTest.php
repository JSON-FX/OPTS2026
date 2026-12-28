<?php

namespace Tests\Feature;

use App\Enums\SsoRole;
use App\Exceptions\SSOUnavailableException;
use App\Models\FundType;
use App\Models\Office;
use App\Models\Particular;
use App\Models\Procurement;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowStep;
use App\Services\SSOOfficeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PlanningLocalImportTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/planning-local/purchase-requests';

    private const TOKEN = 'local-integration-test-credential-123456789';

    private Office $office;

    private User $actor;

    private array $payload;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 10, 20));
        config(['planning_local.enabled' => true, 'planning_local.token' => self::TOKEN]);
        $this->artisan('opts:provision-planning-local-actor')->assertSuccessful();
        $this->actor = User::where('email', 'procurement-planning-local@integration.invalid')->firstOrFail();
        config(['planning_local.actor_id' => $this->actor->id]);
        $this->office = Office::factory()->create(['abbreviation' => 'MBO', 'sso_id' => 71]);
        $workflow = Workflow::factory()->pr()->create();
        WorkflowStep::factory()->forWorkflow($workflow)->forOffice($this->office)->create();
        $this->mock(SSOOfficeService::class)->shouldReceive('resolve')->with(71)->andReturn($this->office);
        $this->payload = [
            'idempotency_key' => (string) Str::uuid(),
            'office_sso_id' => 71,
            'purpose' => 'Provide paper for municipal budget preparation.',
            'project_title' => 'Office supplies',
            'fund_type_id' => FundType::factory()->create(['abbreviation' => 'SEF', 'is_active' => true])->id,
            'particular_id' => Particular::factory()->create(['is_active' => true])->id,
            'amount_centavos' => 50000,
            'items' => [[
                'description' => 'Bond paper A4', 'unit' => 'ream', 'quantity' => '2',
                'unit_cost_centavos' => 25000, 'total_centavos' => 50000,
            ]],
            'source' => [
                'app_id' => 2, 'app_version' => 2, 'fiscal_year' => 2027,
                'app_digest' => str_repeat('a', 64), 'app_entry_id' => 4, 'project_id' => 3,
                'ppmp_id' => 1, 'ppmp_version' => 1, 'ppmp_digest' => str_repeat('b', 64),
                'office_name' => 'Untrusted supplied office name', 'office_abbreviation' => 'FAKE',
                'funding' => 'Annual Budget 2027', 'mode' => 'Competitive Bidding',
            ],
        ];
    }

    private function submit(?array $payload = null)
    {
        return $this->withToken(self::TOKEN)->postJson(self::ENDPOINT, $payload ?? $this->payload);
    }

    public function test_creates_real_procurement_pr_workflow_and_immutable_source_with_verified_office(): void
    {
        $response = $this->submit()->assertCreated()
            ->assertJsonPath('reference', 'PR-SEF-MBO-2026-10-001')->assertJsonPath('workflow_assigned', true);
        $procurement = Procurement::findOrFail($response->json('procurement_id'));
        $this->assertSame($this->office->id, $procurement->end_user_id);
        $this->assertSame($this->payload['purpose'], $procurement->purpose);
        $this->assertSame('500.00', $procurement->abc_amount);
        $this->assertSame($this->actor->id, $procurement->created_by_user_id);
        $transaction = Transaction::findOrFail($response->json('transaction_id'));
        $this->assertSame($this->office->id, $transaction->current_office_id);
        $this->assertNull($transaction->current_user_id);
        $snapshot = json_decode(DB::table('planning_local_receipts')->value('source_snapshot'), true);
        $this->assertSame('MBO', $snapshot['verified_office']['abbreviation']);
        $this->assertSame('Competitive Bidding', $snapshot['request']['source']['mode']);
        $this->assertJsonStringEqualsJsonString(json_encode($this->payload['items']), json_encode($snapshot['request']['items']));
        $this->assertDatabaseCount('procurement_status_history', 1);
        $this->assertDatabaseCount('transaction_status_history', 1);
        $this->assertFalse($this->actor->fresh()->is_active);
        $this->assertNull($this->actor->fresh()->office_id);
    }

    public function test_itemized_planning_metadata_is_preserved_and_retry_is_idempotent(): void
    {
        $this->payload['source']['itemized'] = true;
        $this->payload['items'][0]['source_item_key'] = (string) Str::uuid();
        $first = $this->submit()->assertCreated()->json();
        $snapshot = json_decode(DB::table('planning_local_receipts')->value('source_snapshot'), true);
        $this->assertJsonStringEqualsJsonString(json_encode($this->payload['items']), json_encode($snapshot['request']['items']));
        $this->assertTrue($snapshot['request']['source']['itemized']);
        $this->submit()->assertOk()->assertExactJson($first);
        $this->assertDatabaseCount('procurements', 1);
        $this->payload['items'][0]['source_item_key'] = (string) Str::uuid();
        $this->submit()->assertConflict();
    }

    public function test_itemized_metadata_rejects_invalid_types_and_unknown_fields(): void
    {
        $this->payload['source']['itemized'] = 'invalid';
        $this->payload['items'][0]['source_item_key'] = ['invalid'];
        $this->submit()->assertUnprocessable()
            ->assertJsonValidationErrors(['source.itemized', 'items.0.source_item_key']);
        unset($this->payload['source']['itemized'], $this->payload['items'][0]['source_item_key']);
        $this->payload['items'][0]['unexpected'] = true;
        $this->submit()->assertUnprocessable()->assertJsonValidationErrors('items.0');
        $this->assertDatabaseCount('planning_local_receipts', 0);
    }

    public function test_purchasing_provenance_is_immutable_on_retry(): void
    {
        $this->payload['source']['purchasing_amendment_ids'] = [12];
        $this->payload['source']['purchasing_review_digest'] = str_repeat('c', 64);
        $first = $this->submit()->assertCreated()->json();
        $snapshot = json_decode(DB::table('planning_local_receipts')->value('source_snapshot'), true);
        $this->assertSame([12], $snapshot['request']['source']['purchasing_amendment_ids']);
        $this->assertSame(str_repeat('c', 64), $snapshot['request']['source']['purchasing_review_digest']);
        $this->submit()->assertOk()->assertExactJson($first);

        $this->payload['source']['purchasing_review_digest'] = str_repeat('d', 64);
        $this->submit()->assertConflict();
        $this->payload['source']['purchasing_review_digest'] = str_repeat('c', 64);
        $this->payload['source']['purchasing_amendment_ids'] = [13];
        $this->submit()->assertConflict();
        $this->assertSame($snapshot, json_decode(DB::table('planning_local_receipts')->value('source_snapshot'), true));
        $this->assertDatabaseCount('purchase_requests', 1);
    }

    public function test_purchasing_provenance_rejects_incomplete_or_invalid_metadata(): void
    {
        $this->payload['source']['purchasing_amendment_ids'] = [12];
        $this->submit()->assertUnprocessable()->assertJsonValidationErrors('source.purchasing_review_digest');
        $this->payload['source']['purchasing_review_digest'] = str_repeat('c', 64);
        unset($this->payload['source']['purchasing_amendment_ids']);
        $this->submit()->assertUnprocessable()->assertJsonValidationErrors('source.purchasing_amendment_ids');
        $this->payload['source']['purchasing_amendment_ids'] = [0, 12, 12];
        $this->submit()->assertUnprocessable()->assertJsonValidationErrors([
            'source.purchasing_amendment_ids.0', 'source.purchasing_amendment_ids.1',
        ]);
        $this->payload['source']['purchasing_amendment_ids'] = [12];
        $this->payload['source']['purchasing_review_digest'] = 'not-a-sha256-digest';
        $this->submit()->assertUnprocessable()->assertJsonValidationErrors('source.purchasing_review_digest');
        $this->assertDatabaseCount('planning_local_receipts', 0);
    }

    public function test_identical_retry_and_lookup_return_same_ids_and_current_status(): void
    {
        $first = $this->submit()->assertCreated()->json();
        $this->mock(SSOOfficeService::class)->shouldNotReceive('resolve');
        $reordered = array_reverse($this->payload, true);
        $this->submit($reordered)->assertOk()->assertExactJson($first);
        $this->assertDatabaseCount('procurements', 1);
        $this->assertDatabaseCount('purchase_requests', 1);
        $this->assertDatabaseHas('reference_sequences', ['last_sequence' => 1]);
        Transaction::findOrFail($first['transaction_id'])->update(['status' => 'On Hold']);
        $this->withToken(self::TOKEN)->getJson(self::ENDPOINT.'/'.$this->payload['idempotency_key'])
            ->assertOk()->assertJsonPath('transaction_status', 'On Hold');
        $this->withToken(self::TOKEN)->getJson(self::ENDPOINT.'/'.Str::uuid())->assertNotFound();
    }

    public function test_changed_retry_cannot_create_or_alter_records(): void
    {
        $this->submit()->assertCreated();
        $this->payload['purpose'] = 'Different purpose';
        $this->submit()->assertConflict();
        $this->assertDatabaseCount('procurements', 1);
        $this->assertDatabaseCount('planning_local_receipts', 1);
        $this->assertDatabaseHas('reference_sequences', ['last_sequence' => 1]);
    }

    public function test_access_is_denied_without_secret_and_outside_local_testing(): void
    {
        $this->postJson(self::ENDPOINT, $this->payload)->assertUnauthorized();
        $this->withToken('incorrect')->getJson('/api/planning-local/options')->assertUnauthorized();
        config(['planning_local.enabled' => false]);
        $this->submit()->assertNotFound();
        config(['planning_local.enabled' => true, 'planning_local.token' => 'short']);
        $this->submit()->assertStatus(503);
        config(['planning_local.token' => self::TOKEN]);
        $this->app->instance('env', 'production');
        $this->submit()->assertNotFound();
        $this->assertDatabaseCount('procurements', 0);
    }

    public function test_invalid_totals_quantity_and_source_are_rejected(): void
    {
        $this->submit(array_replace_recursive($this->payload, ['items' => [['total_centavos' => 49999]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('items.0.total_centavos');
        $this->submit(array_replace_recursive($this->payload, ['amount_centavos' => 49999]))
            ->assertUnprocessable()->assertJsonValidationErrors('amount_centavos');
        foreach (['0', '-1', '1.0001', '1e3', '9999999', '1,000'] as $quantity) {
            $this->submit(array_replace_recursive($this->payload, ['items' => [['quantity' => $quantity]]]))
                ->assertUnprocessable();
        }
        $this->submit(array_replace_recursive($this->payload, ['source' => ['app_id' => 0]]))
            ->assertUnprocessable()->assertJsonValidationErrors('source.app_id');
        $this->assertDatabaseCount('planning_local_receipts', 0);
    }

    public function test_fractional_quantity_rounds_half_up_to_centavos(): void
    {
        $this->payload['items'][0] = [
            'description' => 'Measured material', 'unit' => 'meter', 'quantity' => '0.125',
            'unit_cost_centavos' => 1004, 'total_centavos' => 126,
        ];
        $this->payload['amount_centavos'] = 126;
        $this->submit()->assertCreated();
        $this->assertDatabaseHas('procurements', ['abc_amount' => '1.26']);
    }

    public function test_inactive_office_and_sso_failure_do_not_create_records(): void
    {
        $this->office->is_active = false;
        $this->submit()->assertUnprocessable()->assertJsonValidationErrors('office_sso_id');
        $this->mock(SSOOfficeService::class)->shouldReceive('resolve')->andThrow(new SSOUnavailableException('Internal detail'));
        $this->submit()->assertStatus(503)->assertDontSee('Internal detail');
        $this->assertDatabaseCount('procurements', 0);
    }

    public function test_inactive_options_are_excluded_and_cannot_be_submitted(): void
    {
        FundType::whereKey($this->payload['fund_type_id'])->update(['is_active' => false]);
        Particular::whereKey($this->payload['particular_id'])->update(['is_active' => false]);
        $this->withToken(self::TOKEN)->getJson('/api/planning-local/options')
            ->assertOk()->assertExactJson(['fund_types' => [], 'particulars' => []]);
        $this->submit()->assertUnprocessable()->assertJsonValidationErrors('fund_type_id');
        FundType::whereKey($this->payload['fund_type_id'])->update(['is_active' => true]);
        $this->submit()->assertUnprocessable()->assertJsonValidationErrors('particular_id');
        $this->assertDatabaseCount('planning_local_receipts', 0);
        $this->assertDatabaseCount('procurements', 0);
    }

    public function test_missing_workflow_rolls_back_receipt_procurement_and_reference_number(): void
    {
        Workflow::query()->update(['is_active' => false]);
        $this->submit()->assertStatus(503);
        foreach (['planning_local_receipts', 'procurements', 'transactions', 'purchase_requests', 'reference_sequences'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_actor_must_remain_disabled_and_separate_from_employee_identity(): void
    {
        $this->actor->update(['is_active' => true]);
        $this->submit()->assertStatus(503);
        $this->artisan('opts:provision-planning-local-actor')->assertFailed();
        $this->assertTrue($this->actor->fresh()->is_active);
        $this->assertDatabaseCount('procurements', 0);
    }

    public function test_office_reference_uses_shared_annual_sequence_including_deleted_history(): void
    {
        $legacy = Transaction::factory()->create(['category' => 'PR', 'reference_number' => 'PR-GF-2026-02-017']);
        $legacy->delete();
        $receipt = $this->submit()->assertCreated()->assertJsonPath('reference', 'PR-SEF-MBO-2026-10-018')->json();
        $this->submit()->assertOk()->assertExactJson($receipt);
        $requester = Office::factory()->create(['abbreviation' => 'MAO-MISS']);
        $procurement = Procurement::factory()->create(['end_user_id' => $requester->id]);
        $encoder = User::factory()->create(['office_id' => $this->office->id]);
        $encoder->setCurrentSsoRole(SsoRole::Standard);
        $this->actingAs($encoder)->post(route('procurements.purchase-requests.store', $procurement), [
            'fund_type_id' => $this->payload['fund_type_id'], 'ref_year' => '2026', 'ref_month' => '11',
        ])->assertSessionHasNoErrors()->assertRedirect(route('procurements.show', $procurement));
        $this->assertDatabaseHas('transactions', ['procurement_id' => $procurement->id, 'reference_number' => 'PR-SEF-MAO-MISS-2026-11-019']);
        $this->assertSame('PR-GF-2026-02-017', Transaction::withTrashed()->findOrFail($legacy->id)->reference_number);
    }

    public function test_provisioning_is_idempotent_and_prohibited_in_production(): void
    {
        $this->artisan('opts:provision-planning-local-actor')->assertSuccessful();
        $this->assertDatabaseCount('users', 1);
        $this->app->instance('env', 'production');
        $this->artisan('opts:provision-planning-local-actor')->assertFailed();
    }

    public function test_multiple_approved_sources_create_one_pr_and_preserve_all_provenance(): void
    {
        $first = $this->payload['source'] + ['project_title' => 'First project', 'amount_centavos' => 50000];
        $second = [...$first, 'app_entry_id' => 5, 'project_id' => 9, 'ppmp_id' => 7, 'project_title' => 'Second project'];
        $this->payload['source']['allocations'] = [$first, $second];
        $this->payload['source']['purchasing_amendment_ids'] = [12, 13];
        $this->payload['source']['purchasing_review_digest'] = str_repeat('c', 64);
        $this->payload['items'][0]['source_app_entry_id'] = 4;
        $this->payload['items'][0]['source_item_key'] = (string) Str::uuid();
        $this->payload['items'][] = [...$this->payload['items'][0], 'source_app_entry_id' => 5];
        $this->payload['amount_centavos'] = 100000;
        $receipt = $this->submit()->assertCreated()->json();
        $this->submit()->assertOk()->assertExactJson($receipt);
        $this->assertDatabaseCount('procurements', 1);
        $this->assertDatabaseCount('purchase_requests', 1);
        $snapshot = json_decode(DB::table('planning_local_receipts')->value('source_snapshot'), true);
        $this->assertJsonStringEqualsJsonString(json_encode($this->payload['source']['allocations']), json_encode($snapshot['request']['source']['allocations']));
        $this->assertJsonStringEqualsJsonString(json_encode($this->payload['items']), json_encode($snapshot['request']['items']));
        $this->payload['source']['allocations'][1]['project_id'] = 10;
        $this->submit()->assertConflict();
    }

    public function test_multiple_sources_reject_unmatched_lines_and_wrong_subtotals(): void
    {
        $source = $this->payload['source'] + ['project_title' => 'First project', 'amount_centavos' => 50000];
        $this->payload['source']['allocations'] = [$source];
        $this->payload['items'][0]['source_app_entry_id'] = 5;
        $this->payload['items'][0]['source_item_key'] = (string) Str::uuid();
        $this->submit()->assertUnprocessable();
        $this->payload['items'][0]['source_app_entry_id'] = 4;
        $this->payload['source']['allocations'][0]['amount_centavos'] = 49999;
        $this->submit()->assertUnprocessable()->assertJsonValidationErrors('source.allocations');
        $this->payload['source']['allocations'][0]['amount_centavos'] = 50000;
        $this->payload['source']['allocations'][0]['app_version'] = 3;
        $this->submit()->assertUnprocessable()->assertJsonValidationErrors('source.allocations');
        $this->assertDatabaseCount('planning_local_receipts', 0);
    }

    private function epaPayload(): array
    {
        $payload = $this->payload;
        $payload['registration_basis'] = $payload['source']['registration_basis'] = 'indicative_epa';
        $payload['pr_digest'] = str_repeat('c', 64);
        $payload['items'][0]['source_item_key'] = (string) Str::uuid();
        $payload['items'][0]['source_app_entry_id'] = $payload['source']['app_entry_id'];

        return $payload;
    }

    private function consolidatedPayload(): array
    {
        $mmo = Office::factory()->create(['name' => 'Municipal Mayor’s Office', 'abbreviation' => 'MMO', 'sso_id' => 34]);
        $sourceOffice = Office::factory()->create(['name' => 'Engineering Office', 'abbreviation' => 'MEO', 'sso_id' => 72]);
        $directory = app(SSOOfficeService::class);
        $directory->shouldReceive('resolve')->with(34)->andReturn($mmo);
        $directory->shouldReceive('refreshIfStale')->andReturnNull();
        $payload = $this->payload;
        $payload['is_consolidated'] = true;
        FundType::whereKey($payload['fund_type_id'])->update(['abbreviation' => 'GF', 'name' => 'General Fund']);
        $payload['office_sso_id'] = $mmo->sso_id;
        $payload['source']['office_name'] = $mmo->name;
        $payload['source']['office_abbreviation'] = $mmo->abbreviation;
        $payload['items'] = [];
        foreach ([$this->office, $sourceOffice] as $index => $office) {
            $entry = $payload['source']['app_entry_id'] + $index;
            $row = [...$payload['source'], 'app_entry_id' => $entry, 'ppmp_id' => 3 + $index, 'project_id' => 10 + $index,
                'office_sso_id' => $office->sso_id, 'office_name' => $office->name, 'office_abbreviation' => $office->abbreviation,
                'fund_source' => 'GF', 'project_title' => 'Equipment', 'amount_centavos' => 50000];
            unset($row['allocations']);
            $payload['source']['allocations'][] = $row;
            $payload['items'][] = [...$this->payload['items'][0], 'source_app_entry_id' => $entry, 'source_item_key' => (string) Str::uuid()];
        }
        $payload['amount_centavos'] = 100000;

        return $payload;
    }

    public function test_consolidated_registration_preserves_contributors_and_uses_an_mmo_reference(): void
    {
        $payload = $this->consolidatedPayload();
        $receipt = $this->submit($payload)->assertCreated()->assertJsonPath('reference', 'PR-GF-MMO-2026-10-001')->json();
        $this->submit($payload)->assertOk()->assertExactJson($receipt);
        $this->assertSame('MMO', Procurement::findOrFail($receipt['procurement_id'])->endUser->abbreviation);
        $snapshot = json_decode(DB::table('planning_local_receipts')->value('source_snapshot'), true)['request'];
        $this->assertSame(['MBO', 'MEO'], array_column($snapshot['source']['allocations'], 'office_abbreviation'));
        $this->assertSame([4, 5], array_column($snapshot['items'], 'source_app_entry_id'));
        $this->assertDatabaseCount('purchase_requests', 1);
    }

    public function test_consolidation_rejects_unknown_offices_other_requesters_mixed_funds_and_mixed_apps(): void
    {
        $payload = $this->consolidatedPayload();
        foreach ([
            ['office_sso_id' => 71], ['source' => ['office_abbreviation' => 'MBO']],
            ['fund_type_id' => FundType::factory()->create(['name' => 'Trust Fund', 'abbreviation' => 'TF', 'is_active' => true])->id],
            ['source' => ['allocations' => [['office_sso_id' => 999]]]],
            ['source' => ['allocations' => [['office_name' => 'Other office']]]],
            ['source' => ['allocations' => [['fund_source' => 'TF']]]],
            ['source' => ['allocations' => [['app_id' => 99]]]],
        ] as $change) {
            $this->submit(array_replace_recursive($payload, $change))->assertUnprocessable();
        }
        Office::where('sso_id', 72)->update(['is_active' => false]);
        $this->submit($payload)->assertUnprocessable()->assertJsonValidationErrors('source.allocations');
        foreach ($payload['source']['allocations'] as &$source) {
            unset($source['office_sso_id'], $source['fund_source']);
        }
        unset($source, $payload['is_consolidated']);
        $this->submit($payload)->assertUnprocessable()->assertJsonValidationErrors('source.allocations');
        $this->assertDatabaseCount('procurements', 0);
    }

    public function test_epa_consolidation_keeps_source_allocations_during_reconciliation_and_release(): void
    {
        $payload = $this->consolidatedPayload();
        $payload['registration_basis'] = $payload['source']['registration_basis'] = 'indicative_epa';
        $payload['pr_digest'] = str_repeat('b', 64);
        $receipt = $this->submit($payload)->assertCreated()->assertJsonPath('epa_status', 'held')->json();
        $base = self::ENDPOINT.'/'.$payload['idempotency_key'];
        $evidence = ['final_app_id' => 17, 'final_app_version' => 3, 'final_app_digest' => str_repeat('d', 64),
            'revision' => 1, 'pr_digest' => $payload['pr_digest']];
        $revision = $evidence + ['twg_review_digest' => $payload['pr_digest'], 'previous_pr_digest' => $payload['pr_digest'],
            'amount_centavos' => $payload['amount_centavos'], 'items' => $payload['items']];
        $changed = $revision;
        $changed['items'][0]['source_app_entry_id'] = $changed['items'][1]['source_app_entry_id'];
        $changed['pr_digest'] = $changed['twg_review_digest'] = str_repeat('e', 64);
        $this->withToken(self::TOKEN)->postJson($base.'/reconcile', $changed)->assertUnprocessable();
        $matched = $this->withToken(self::TOKEN)->postJson($base.'/reconcile', $revision)->assertOk()->json();
        $this->withToken(self::TOKEN)->postJson($base.'/release', $evidence + ['funding_reference' => 'Approved allocation',
            'funding_effective_on' => today()->toDateString(), 'authorized_by' => 'BAC Secretariat', 'reconciliation_digest' => $matched['reconciliation_digest']])
            ->assertOk()->assertJsonPath('epa_status', 'released')->assertJsonPath('reference', $receipt['reference']);
        $this->assertDatabaseCount('purchase_requests', 1);
    }

    public function test_epa_requires_complete_marker_competitive_mode_and_known_item_lineage(): void
    {
        $payload = $this->epaPayload();
        $this->submit(array_replace_recursive($payload, ['source' => ['mode' => 'Direct Acquisition']]))
            ->assertUnprocessable()->assertJsonValidationErrors('source.mode');
        $this->submit(array_replace_recursive($payload, ['items' => [['source_app_entry_id' => 900]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('items');
        unset($payload['source']['registration_basis']);
        $this->submit($payload)->assertUnprocessable()->assertJsonValidationErrors('source.registration_basis');
        $this->assertDatabaseCount('purchase_requests', 0);
    }

    public function test_epa_correction_and_release_keep_original_receipt_and_routing_identity(): void
    {
        $payload = $this->epaPayload();
        $first = $this->submit($payload)->assertCreated()->assertJsonPath('epa_status', 'held')->json();
        $base = self::ENDPOINT.'/'.$payload['idempotency_key'];
        $original = DB::table('planning_local_receipts')->value('source_snapshot');
        $procurement = Procurement::findOrFail($first['procurement_id']);
        $rules = app(\App\Services\ProcurementBusinessRules::class);
        $this->assertFalse($rules->canCreatePO($procurement));
        $this->assertFalse($rules->canCreateVCH($procurement));

        $final = ['final_app_id' => 8, 'final_app_version' => 3, 'final_app_digest' => str_repeat('f', 64)];
        $revision = $final + [
            'revision' => 1, 'previous_pr_digest' => $first['pr_digest'], 'pr_digest' => $first['pr_digest'],
            'purchasing_review_digest' => $first['pr_digest'], 'twg_review_digest' => $first['pr_digest'],
            'amount_centavos' => $payload['amount_centavos'], 'items' => $payload['items'],
        ];
        $release = $final + [
            'revision' => 0, 'pr_digest' => $first['pr_digest'], 'reconciliation_digest' => str_repeat('0', 64),
            'authorized_by' => 'BAC Secretariat', 'funding_effective_on' => today()->toDateString(), 'funding_reference' => 'Budget authority 32',
        ];
        $post = fn ($action, $data) => $this->withToken(self::TOKEN)->postJson($base.'/'.$action, $data);
        $post('release', $release)->assertConflict();
        $post('reconcile', array_replace_recursive($revision, ['items' => [['description' => 'Unreviewed substitution']]]))->assertConflict();
        $matched = $post('reconcile', $revision)->assertOk()->assertJsonPath('epa_revision', 1)->json();
        $post('reconcile', $revision)->assertOk()->assertExactJson($matched);
        $post('reconcile', array_replace($revision, ['twg_review_digest' => str_repeat('9', 64)]))->assertUnprocessable();
        $post('reconcile', array_replace($revision, ['final_app_digest' => str_repeat('9', 64)]))->assertConflict();
        $revision['revision'] = 2;
        $revision['purchasing_review_digest'] = $revision['twg_review_digest'] = $revision['pr_digest'] = str_repeat('2', 64);
        $revision['amount_centavos'] = $revision['items'][0]['total_centavos'] = 25000;
        $revision['items'][0]['quantity'] = '1';
        $post('reconcile', array_replace_recursive($revision, ['items' => [['source_item_key' => (string) Str::uuid()]]]))->assertUnprocessable();
        $corrected = $post('reconcile', $revision)->assertOk()->assertJsonPath('epa_status', 'held')->assertJsonPath('epa_revision', 2)->json();
        $this->assertSame('250.00', $procurement->fresh()->abc_amount);
        $release['revision'] = 2;
        $release['pr_digest'] = $corrected['pr_digest'];
        $post('release', $release)->assertConflict();
        $release['reconciliation_digest'] = $corrected['reconciliation_digest'];
        $post('release', array_replace($release, ['funding_effective_on' => now('Asia/Manila')->addDay()->toDateString()]))->assertUnprocessable();
        $post('release', array_replace($release, ['final_app_id' => 99]))->assertConflict();
        $this->assertFalse($rules->canCreatePO($procurement->fresh()));
        $released = $post('release', $release)->assertOk()->assertJsonPath('epa_status', 'released')->json();
        $this->assertFalse($rules->canCreatePO($procurement->fresh()));
        $this->assertSame(64, strlen($released['release_digest']));
        $post('release', $release)->assertOk()->assertExactJson($released);
        $post('release', array_replace($release, ['funding_reference' => 'Other authority']))->assertConflict();
        $this->withToken(self::TOKEN)->getJson($base)->assertOk()->assertExactJson($released);
        $this->submit($payload)->assertOk()->assertExactJson($released);
        $this->assertSame($first['reference'], $released['reference']);
        $this->assertSame($first['transaction_id'], $released['transaction_id']);
        $this->assertSame($original, DB::table('planning_local_receipts')->value('source_snapshot'));
        $this->assertDatabaseCount('planning_epa_events', 3);
        $this->assertDatabaseCount('purchase_requests', 1);
    }

    public function test_epa_reconciliation_accepts_twg_only_evidence_without_inventing_purchasing_review(): void
    {
        $payload = $this->epaPayload();
        $first = $this->submit($payload)->assertCreated()->json();
        $base = self::ENDPOINT.'/'.$payload['idempotency_key'];
        $revision = [
            'final_app_id' => 8, 'final_app_version' => 3, 'final_app_digest' => str_repeat('f', 64),
            'revision' => 1, 'previous_pr_digest' => $first['pr_digest'], 'pr_digest' => $first['pr_digest'],
            'twg_review_digest' => $first['pr_digest'],
            'amount_centavos' => $payload['amount_centavos'], 'items' => $payload['items'],
        ];
        $post = fn ($data) => $this->withToken(self::TOKEN)->postJson($base.'/reconcile', $data);
        $post(collect($revision)->except('twg_review_digest')->all())
            ->assertUnprocessable()->assertJsonValidationErrors('twg_review_digest');
        $post(array_replace($revision, ['twg_review_digest' => str_repeat('9', 64)]))
            ->assertUnprocessable()->assertJsonValidationErrors('twg_review_digest');
        foreach ([null, '', str_repeat('9', 64), 'invalid'] as $review) {
            $post($revision + ['purchasing_review_digest' => $review])
                ->assertUnprocessable()->assertJsonValidationErrors('purchasing_review_digest');
        }
        $this->assertDatabaseCount('planning_epa_events', 0);
        $receipt = $post($revision)->assertOk()->assertJsonPath('epa_status', 'held')->json();
        $post($revision)->assertOk()->assertExactJson($receipt);
        $post($revision + ['purchasing_review_digest' => $first['pr_digest']])->assertConflict();
        $evidence = json_decode(DB::table('planning_epa_events')->value('evidence'), true);
        $this->assertArrayNotHasKey('purchasing_review_digest', $evidence);
        $this->assertSame($first['pr_digest'], $evidence['twg_review_digest']);
        $release = collect($revision)->only(['final_app_id', 'final_app_version', 'final_app_digest', 'revision', 'pr_digest'])->all() + [
            'reconciliation_digest' => $receipt['reconciliation_digest'],
            'funding_reference' => 'Effective budget authority', 'funding_effective_on' => today()->toDateString(),
            'authorized_by' => 'BAC Secretariat',
        ];
        $released = $this->withToken(self::TOKEN)->postJson($base.'/release', $release)
            ->assertOk()->assertJsonPath('epa_status', 'released')->json();
        $this->withToken(self::TOKEN)->postJson($base.'/release', $release)->assertOk()->assertExactJson($released);
        $this->assertSame($first['pr_id'], $released['pr_id']);
        $this->assertDatabaseCount('purchase_requests', 1);
        $this->assertDatabaseCount('planning_epa_events', 2);
    }
}
