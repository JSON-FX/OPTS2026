<?php

namespace Tests\Feature;

use App\Enums\SsoRole;
use App\Models\FundType;
use App\Models\Office;
use App\Models\Procurement;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\Supplier;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Voucher;
use App\Services\ReferenceNumberService;
use App\Services\WorkflowAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AutomaticDocumentReferenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 10, 15));
        $user = User::factory()->create(['office_id' => Office::factory()->create()->id]);
        $user->setCurrentSsoRole(SsoRole::Standard);
        $this->actingAs($user);
    }

    public static function categories(): array
    {
        return [['PR', 'purchase-requests'], ['PO', 'purchase-orders'], ['VCH', 'vouchers']];
    }

    private function procurement(string $category): Procurement
    {
        $office = Office::firstWhere('abbreviation', 'MBO') ?? Office::factory()->create(['abbreviation' => 'MBO']);
        $procurement = Procurement::factory()->create(['end_user_id' => $office->id]);
        if ($category !== 'PR') {
            $transaction = Transaction::factory()->create(['procurement_id' => $procurement->id, 'category' => 'PR', 'status' => 'Completed', 'reference_number' => 'EXISTING-PR-'.$procurement->id]);
            PurchaseRequest::factory()->create(['transaction_id' => $transaction->id]);
        }
        if ($category === 'VCH') {
            $transaction = Transaction::factory()->create(['procurement_id' => $procurement->id, 'category' => 'PO', 'status' => 'Completed', 'reference_number' => 'EXISTING-PO-'.$procurement->id]);
            PurchaseOrder::factory()->create(['transaction_id' => $transaction->id]);
        }

        return $procurement;
    }

    private function payload(string $category, array $overrides = []): array
    {
        $data = ['ref_year' => '2026', 'ref_month' => '10'];
        if ($category === 'PR') {
            $data['fund_type_id'] = (FundType::where('abbreviation', 'GF')->first() ?? FundType::factory()->create(['abbreviation' => 'GF']))->id;
        } elseif ($category === 'PO') {
            $data += ['supplier_id' => Supplier::factory()->create()->id, 'contract_price' => '1250.75'];
        } else {
            $data['payee'] = 'Demo Payee';
        }

        return array_replace($data, $overrides);
    }

    #[DataProvider('categories')]
    public function test_create_estimates_do_not_reserve_a_number(string $category, string $resource): void
    {
        $procurement = $this->procurement($category);
        $this->travelTo(now()->setDate(2026, 10, 15));
        foreach ([1, 2] as $attempt) {
            $this->get(route("procurements.{$resource}.create", $procurement))->assertOk()
                ->assertInertia(fn ($page) => $page->where('referenceNumbering', ['year' => '2026', 'month' => '10', 'next_number' => '001']));
        }
        $this->assertDatabaseCount('reference_sequences', 0);
    }

    #[DataProvider('categories')]
    public function test_default_creation_allocates_even_when_client_sends_a_stale_or_forced_number(string $category, string $resource): void
    {
        $payload = $this->payload($category, ['ref_number' => '999', 'reference_number' => 'CLIENT-FORCED', 'manual_reference' => false]);
        foreach (['001', '002'] as $expected) {
            $procurement = $this->procurement($category);
            $this->post(route("procurements.{$resource}.store", $procurement), $payload)
                ->assertSessionHasNoErrors()->assertRedirect(route('procurements.show', $procurement));
            $reference = ($category === 'PR' ? 'PR-GF-MBO' : $category.'-MBO').'-2026-10-'.$expected;
            $this->assertDatabaseHas('transactions', ['procurement_id' => $procurement->id, 'category' => $category, 'reference_number' => $reference]);
        }
        $this->assertDatabaseHas('reference_sequences', ['category' => $category, 'year' => 2026, 'last_sequence' => 2]);
    }

    public function test_pr_manual_override_is_accepted_at_creation_and_update_preserves_it(): void
    {
        $procurement = $this->procurement('PR');
        $this->post(route('procurements.purchase-requests.store', $procurement), $this->payload('PR', [
            'manual_reference' => true, 'reference_number' => 'PR-GF-MBO-2026-10-045', 'ref_number' => ['bad'],
        ]))->assertSessionHasNoErrors();
        $pr = $procurement->purchaseRequest()->firstOrFail();
        $this->assertSame('PR-GF-MBO-2026-10-045', $pr->transaction->reference_number);
        $fund = FundType::factory()->create();
        $this->put(route('purchase-requests.update', $pr), [
            'fund_type_id' => $fund->id, 'reference_number' => 'FORCED', 'ref_number' => '888', 'ref_year' => '2027', 'is_continuation' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame('PR-GF-MBO-2026-10-045', $pr->transaction->fresh()->reference_number);
        $this->assertFalse($pr->transaction->fresh()->is_continuation);
        $this->assertSame($fund->id, $pr->fresh()->fund_type_id);
    }

    public function test_manual_pr_only_accepts_canonical_codes_and_an_unused_annual_sequence(): void
    {
        $procurement = $this->procurement('PR');
        $existing = Transaction::factory()->create(['category' => 'PR', 'reference_number' => 'CONT-PR-SEF-2026-01-042']);
        $existing->delete();
        foreach ([
            'EXTERNAL-001', 'PR-SEF-MBO-2026-10-043', 'PR-GF-MMO-2026-10-043',
            'PR-GF-MBO-2026-13-043', 'PR-GF-MBO-2026-10-42', 'PR-GF-MBO-2026-10-042',
            'CONT-PR-GF-MBO-2026-10-043',
        ] as $invalid) {
            $this->post(route('procurements.purchase-requests.store', $procurement), $this->payload('PR', [
                'manual_reference' => true, 'reference_number' => $invalid,
            ]))->assertSessionHasErrors('reference_number');
        }
        $this->assertDatabaseCount('purchase_requests', 0);
        $this->post(route('procurements.purchase-requests.store', $procurement), $this->payload('PR', [
            'manual_reference' => true, 'reference_number' => 'PR-GF-MBO-2026-10-043',
        ]))->assertSessionHasNoErrors()->assertRedirect(route('procurements.show', $procurement));
        $this->assertDatabaseHas('reference_sequences', ['category' => 'PR', 'year' => 2026, 'last_sequence' => 43]);
    }

    public static function overridableCategories(): array
    {
        return [['PO', 'purchase-orders'], ['VCH', 'vouchers']];
    }

    #[DataProvider('overridableCategories')]
    public function test_office_reference_override_is_explicit_and_unique_including_deleted_documents(string $category, string $resource): void
    {
        $first = $this->procurement($category);
        $payload = $this->payload($category, ['manual_reference' => true, 'reference_number' => $category.'-MBO-2026-01-042', 'ref_year' => '', 'ref_month' => '']);
        $this->post(route("procurements.{$resource}.store", $first), $payload)->assertSessionHasNoErrors();
        $transaction = $first->transactions()->where('category', $category)->firstOrFail();
        $this->assertSame($category.'-MBO-2026-01-042', $transaction->reference_number);
        $this->assertDatabaseHas('reference_sequences', ['category' => $category, 'year' => 2026, 'last_sequence' => 42]);
        $transaction->delete();
        $second = $this->procurement($category);
        $this->post(route("procurements.{$resource}.store", $second), $payload)->assertSessionHasErrors('reference_number');
        $this->assertSame(0, $second->transactions()->where('category', $category)->count());
    }

    #[DataProvider('categories')]
    public function test_recognized_manual_reference_advances_the_automatic_high_water_mark(string $category, string $resource): void
    {
        $first = $this->procurement($category);
        $prefix = $category === 'PR' ? 'PR-GF-MBO' : $category.'-MBO';
        $payload = $this->payload($category, ['manual_reference' => true, 'reference_number' => $prefix.'-2026-01-145']);
        $this->post(route("procurements.{$resource}.store", $first), $payload)->assertSessionHasNoErrors();
        $second = $this->procurement($category);
        $this->post(route("procurements.{$resource}.store", $second), $this->payload($category))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('transactions', ['procurement_id' => $second->id, 'category' => $category, 'reference_number' => $prefix.'-2026-10-146']);
    }

    #[DataProvider('categories')]
    public function test_failed_save_rolls_back_sequence_and_document(string $category, string $resource): void
    {
        $procurement = $this->procurement($category);
        $this->mock(WorkflowAssignmentService::class, function ($mock) {
            $mock->shouldReceive('assignWorkflow')->once()->andThrow(new \RuntimeException('Simulated save failure'));
        });
        $this->post(route("procurements.{$resource}.store", $procurement), $this->payload($category))->assertSessionHas('error');
        $this->assertSame(0, $procurement->transactions()->where('category', $category)->count());
        $this->assertDatabaseCount('reference_sequences', 0);
        $this->assertSame('001', app(ReferenceNumberService::class)->previewSequence($category, 2026));
    }

    #[DataProvider('overridableCategories')]
    public function test_manual_office_number_must_match_requester_and_unused_yearly_suffix(string $category, string $resource): void
    {
        $procurement = $this->procurement($category);
        $older = Transaction::factory()->create(['category' => $category, 'reference_number' => $category.'-2026-01-040']);
        $older->delete();
        foreach ([$category.'-MBO-2026-12-040', $category.'-MMO-2026-10-041', $category.'-2026-10-041', 'OUTSIDE-123'] as $invalid) {
            $this->post(route("procurements.{$resource}.store", $procurement), $this->payload($category, [
                'manual_reference' => true, 'reference_number' => $invalid,
            ]))->assertSessionHasErrors('reference_number');
        }
        $this->post(route("procurements.{$resource}.store", $procurement), $this->payload($category))
            ->assertSessionHasNoErrors()->assertRedirect(route('procurements.show', $procurement));
        $this->assertDatabaseHas('transactions', ['procurement_id' => $procurement->id, 'reference_number' => $category.'-MBO-2026-10-041']);
        $this->assertSame($category.'-2026-01-040', Transaction::withTrashed()->findOrFail($older->id)->reference_number);
    }

    #[DataProvider('categories')]
    public function test_invalid_auto_dates_do_not_allocate_and_viewers_remain_forbidden(string $category, string $resource): void
    {
        $procurement = $this->procurement($category);
        $payload = $this->payload($category, ['ref_year' => '26', 'ref_month' => '13']);
        $this->post(route("procurements.{$resource}.store", $procurement), $payload)->assertSessionHasErrors(['ref_year', 'ref_month']);
        $this->assertDatabaseCount('reference_sequences', 0);
        $viewer = User::factory()->create(['office_id' => Office::factory()->create()->id]);
        $viewer->setCurrentSsoRole(SsoRole::Guest);
        $this->actingAs($viewer)->post(route("procurements.{$resource}.store", $procurement), $this->payload($category))->assertForbidden();
        $this->assertDatabaseCount('reference_sequences', 0);
    }

    public function test_po_update_keeps_existing_legacy_reference_and_continuation(): void
    {
        $transaction = Transaction::factory()->create(['category' => 'PO', 'reference_number' => 'CONT-PO-2025-12-009', 'is_continuation' => true]);
        $po = PurchaseOrder::factory()->create(['transaction_id' => $transaction->id]);
        $this->get(route('purchase-orders.edit', $po))->assertOk()->assertInertia(
            fn ($page) => $page->where('purchaseOrder.transaction.reference_number', 'CONT-PO-2025-12-009')
        );
        $this->put(route('purchase-orders.update', $po), ['reference_number' => 'CONT-PO-2025-12-009', 'supplier_id' => $po->supplier_id, 'contract_price' => '345.50'])->assertSessionHasNoErrors();
        $this->assertSame('CONT-PO-2025-12-009', $transaction->fresh()->reference_number);
        $this->assertTrue($transaction->fresh()->is_continuation);
        $this->assertSame('345.50', $po->fresh()->contract_price);
    }

    public function test_voucher_edit_preserves_legacy_number_but_new_reference_must_use_the_requesting_office(): void
    {
        $procurement = $this->procurement('VCH');
        $transaction = Transaction::factory()->create(['procurement_id' => $procurement->id, 'category' => 'VCH', 'reference_number' => 'VCH-2025-000012']);
        $voucher = Voucher::factory()->create(['transaction_id' => $transaction->id]);
        $this->get(route('vouchers.edit', $voucher))->assertOk()->assertInertia(
            fn ($page) => $page->where('voucher.transaction.reference_number', 'VCH-2025-000012')
        );
        $this->put(route('vouchers.update', $voucher), ['reference_number' => 'VCH-2025-000012', 'payee' => 'Revised payee'])
            ->assertSessionHasNoErrors();
        $this->put(route('vouchers.update', $voucher), ['reference_number' => 'VCH-MMO-2026-12-012', 'payee' => 'Wrong office'])
            ->assertSessionHasErrors('reference_number');
        $this->assertSame('VCH-2025-000012', $transaction->fresh()->reference_number);
        $this->assertSame('Revised payee', $voucher->fresh()->payee);
    }

    public function test_continuation_po_and_voucher_use_independent_yearly_sequences(): void
    {
        $procurement = $this->procurement('PO');
        $this->post(route('procurements.purchase-orders.store', $procurement), $this->payload('PO', ['is_continuation' => true]))
            ->assertSessionHasNoErrors();
        $procurement->purchaseOrder->transaction->update(['status' => 'Completed']);
        $this->post(route('procurements.vouchers.store', $procurement), $this->payload('VCH'))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('transactions', ['procurement_id' => $procurement->id, 'reference_number' => 'CONT-PO-MBO-2026-10-001']);
        $this->assertDatabaseHas('transactions', ['procurement_id' => $procurement->id, 'reference_number' => 'VCH-MBO-2026-10-001']);
    }

    #[DataProvider('categories')]
    public function test_valid_numeric_year_and_month_values_are_accepted(string $category, string $resource): void
    {
        $procurement = $this->procurement($category);
        $this->post(route("procurements.{$resource}.store", $procurement), $this->payload($category, [
            'ref_year' => 2026, 'ref_month' => 10,
        ]))->assertSessionHasNoErrors()->assertRedirect(route('procurements.show', $procurement));
        $this->assertSame(1, $procurement->transactions()->where('category', $category)->count());
    }

    #[DataProvider('overridableCategories')]
    public function test_manual_mode_requires_a_nonempty_bounded_reference(string $category, string $resource): void
    {
        $procurement = $this->procurement($category);
        foreach (['', str_repeat('x', 51)] as $reference) {
            $this->post(route("procurements.{$resource}.store", $procurement), $this->payload($category, [
                'manual_reference' => true, 'reference_number' => $reference,
            ]))->assertSessionHasErrors('reference_number');
        }
        $this->assertDatabaseCount('reference_sequences', 0);
    }

    public function test_legacy_po_using_pr_prefix_does_not_block_future_automatic_prs(): void
    {
        $poProcurement = $this->procurement('PO');
        Transaction::factory()->create([
            'procurement_id' => $poProcurement->id, 'category' => 'PO', 'reference_number' => 'pr-gf-2026-10-001',
        ]);
        $prProcurement = $this->procurement('PR');
        $this->post(route('procurements.purchase-requests.store', $prProcurement), $this->payload('PR'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('transactions', ['procurement_id' => $prProcurement->id, 'reference_number' => 'PR-GF-MBO-2026-10-002']);
        $this->assertDatabaseHas('reference_sequences', ['category' => 'PR', 'year' => 2026, 'last_sequence' => 2]);
    }

    #[DataProvider('categories')]
    public function test_automatic_references_require_the_current_server_year(string $category, string $resource): void
    {
        foreach (['2025', '2027'] as $year) {
            $procurement = $this->procurement($category);
            $this->post(route("procurements.{$resource}.store", $procurement), $this->payload($category, [
                'ref_year' => $year,
            ]))->assertSessionHasErrors('ref_year');
            $this->assertSame(0, $procurement->transactions()->where('category', $category)->count());
        }
        $this->assertDatabaseCount('reference_sequences', 0);
    }

    #[DataProvider('overridableCategories')]
    public function test_manual_references_can_keep_an_office_issued_historical_year(string $category, string $resource): void
    {
        $procurement = $this->procurement($category);
        $this->post(route("procurements.{$resource}.store", $procurement), $this->payload($category, [
            'manual_reference' => true, 'reference_number' => $category.'-MBO-2025-12-071', 'ref_year' => '2025',
        ]))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('transactions', [
            'procurement_id' => $procurement->id, 'category' => $category, 'reference_number' => $category.'-MBO-2025-12-071',
        ]);
    }
}
