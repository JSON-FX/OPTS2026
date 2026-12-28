<?php

declare(strict_types=1);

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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseOrderControllerTest extends TestCase
{
    use RefreshDatabase;

    protected User $endorser;

    protected User $administrator;

    protected User $viewer;

    protected Procurement $procurement;

    protected FundType $fundType;

    protected Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->endorser = User::factory()->create(['office_id' => Office::factory()->create()->id]);
        $this->endorser->setCurrentSsoRole(SsoRole::Standard);

        $this->administrator = User::factory()->create(['office_id' => Office::factory()->create()->id]);
        $this->administrator->setCurrentSsoRole(SsoRole::Administrator);

        $this->viewer = User::factory()->create(['office_id' => Office::factory()->create()->id]);
        $this->viewer->setCurrentSsoRole(SsoRole::Guest);

        $this->fundType = FundType::factory()->create(['abbreviation' => 'GAA']);
        $this->supplier = Supplier::factory()->create([
            'name' => 'Test Supplier Inc.',
            'address' => '123 Main Street',
        ]);

        $this->procurement = Procurement::factory()->create([
            'end_user_id' => Office::factory()->create(['abbreviation' => 'MBO'])->id,
            'status' => 'Created',
        ]);
    }

    /** @test */
    public function test_endorser_can_create_po_with_manual_reference_number(): void
    {
        // Create PR first (prerequisite for PO)
        $prTransaction = Transaction::factory()->create([
            'procurement_id' => $this->procurement->id,
            'category' => 'PR',
            'reference_number' => 'PR-GAA-2025-10-001',
            'status' => 'Completed',
        ]);
        PurchaseRequest::factory()->create([
            'transaction_id' => $prTransaction->id,
            'fund_type_id' => $this->fundType->id,
        ]);

        // Refresh procurement to ensure relationship is loaded for business rule check
        $this->procurement->refresh();

        $response = $this->actingAs($this->endorser)
            ->post(route('procurements.purchase-orders.store', $this->procurement), [
                'supplier_id' => $this->supplier->id,
                'contract_price' => 125000.50,
                'ref_year' => '2025',
                'ref_month' => '10',
                'manual_reference' => true,
                'reference_number' => 'PO-MBO-2025-10-042',
                'ref_number' => '042',
                'is_continuation' => false,
            ]);

        $response->assertRedirect(route('procurements.show', $this->procurement));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('transactions', [
            'procurement_id' => $this->procurement->id,
            'category' => 'PO',
            'reference_number' => 'PO-MBO-2025-10-042',
            'is_continuation' => false,
            'status' => 'Created',
        ]);

        $transaction = Transaction::where('reference_number', 'PO-MBO-2025-10-042')->first();
        $this->assertDatabaseHas('purchase_orders', [
            'transaction_id' => $transaction->id,
            'supplier_id' => $this->supplier->id,
            'supplier_address' => '123 Main Street', // Snapshot
            'contract_price' => 125000.50,
        ]);
    }

    public function test_store_rejects_duplicate_po_reference_number(): void
    {
        $prTransaction = Transaction::factory()->create([
            'procurement_id' => $this->procurement->id,
            'category' => 'PR',
            'status' => 'Completed',
            'reference_number' => 'PR-GAA-2025-10-001',
        ]);
        PurchaseRequest::factory()->create([
            'transaction_id' => $prTransaction->id,
            'fund_type_id' => $this->fundType->id,
        ]);
        Transaction::factory()->create([
            'category' => 'PO',
            'reference_number' => 'PO-MBO-2025-10-042',
        ]);

        $response = $this->actingAs($this->endorser)
            ->post(route('procurements.purchase-orders.store', $this->procurement), [
                'supplier_id' => $this->supplier->id,
                'contract_price' => 125000.50,
                'ref_year' => '2025',
                'ref_month' => '10',
                'manual_reference' => true,
                'reference_number' => 'PO-MBO-2025-10-042',
                'ref_number' => '042',
                'is_continuation' => false,
            ]);

        $response->assertSessionHasErrors('reference_number');
        $this->assertEquals(1, Transaction::where('reference_number', 'PO-MBO-2025-10-042')->count());
    }

    public function test_store_rejects_second_po_for_same_procurement_with_different_reference(): void
    {
        $prTransaction = Transaction::factory()->create([
            'procurement_id' => $this->procurement->id,
            'category' => 'PR',
            'status' => 'Completed',
        ]);
        PurchaseRequest::factory()->create(['transaction_id' => $prTransaction->id]);
        $poTransaction = Transaction::factory()->create([
            'procurement_id' => $this->procurement->id,
            'category' => 'PO',
            'reference_number' => 'PO-2025-10-041',
        ]);
        PurchaseOrder::factory()->create(['transaction_id' => $poTransaction->id]);

        $response = $this->actingAs($this->endorser)
            ->post(route('procurements.purchase-orders.store', $this->procurement), [
                'supplier_id' => $this->supplier->id,
                'contract_price' => 1000,
                'ref_year' => '2025',
                'ref_month' => '10',
                'manual_reference' => true,
                'reference_number' => 'PO-MBO-2025-10-042',
                'ref_number' => '042',
                'is_continuation' => false,
            ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('procurement');
        $this->assertSame(1, $this->procurement->transactions()->where('category', 'PO')->count());
        $this->assertDatabaseMissing('transactions', ['reference_number' => 'PO-MBO-2025-10-042']);
    }

    /** @test */
    public function test_create_po_fails_if_no_pr_exists(): void
    {
        $response = $this->actingAs($this->endorser)
            ->post(route('procurements.purchase-orders.store', $this->procurement), [
                'supplier_id' => $this->supplier->id,
                'contract_price' => 125000.50,
                'ref_year' => '2025',
                'ref_month' => '10',
                'manual_reference' => true,
                'reference_number' => 'PO-MBO-2025-10-042',
                'ref_number' => '042',
                'is_continuation' => false,
            ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('procurement');
        $this->assertDatabaseMissing('transactions', [
            'procurement_id' => $this->procurement->id,
            'category' => 'PO',
        ]);
    }

    /** @test */
    public function test_create_po_with_continuation_flag(): void
    {
        // Create PR first
        $prTransaction = Transaction::factory()->create([
            'procurement_id' => $this->procurement->id,
            'category' => 'PR',
            'status' => 'Completed',
            'reference_number' => 'PR-GAA-2024-12-999',
        ]);
        PurchaseRequest::factory()->create([
            'transaction_id' => $prTransaction->id,
            'fund_type_id' => $this->fundType->id,
        ]);

        $response = $this->actingAs($this->endorser)
            ->post(route('procurements.purchase-orders.store', $this->procurement), [
                'supplier_id' => $this->supplier->id,
                'contract_price' => 50000.00,
                'ref_year' => '2024',
                'ref_month' => '12',
                'manual_reference' => true,
                'reference_number' => 'CONT-PO-MBO-2024-12-9999',
                'ref_number' => '9999',
                'is_continuation' => true,
            ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('transactions', [
            'procurement_id' => $this->procurement->id,
            'category' => 'PO',
            'reference_number' => 'CONT-PO-MBO-2024-12-9999',
            'is_continuation' => true,
        ]);
    }

    /** @test */
    public function test_supplier_address_is_snapshot_not_reference(): void
    {
        // Create PR
        $prTransaction = Transaction::factory()->create([
            'procurement_id' => $this->procurement->id,
            'category' => 'PR',
            'status' => 'Completed',
            'reference_number' => 'PR-GAA-2025-10-001',
        ]);
        PurchaseRequest::factory()->create([
            'transaction_id' => $prTransaction->id,
            'fund_type_id' => $this->fundType->id,
        ]);

        // Create PO
        $this->actingAs($this->endorser)
            ->post(route('procurements.purchase-orders.store', $this->procurement), [
                'supplier_id' => $this->supplier->id,
                'contract_price' => 100000.00,
                'ref_year' => '2025',
                'ref_month' => '10',
                'manual_reference' => true,
                'reference_number' => 'PO-MBO-2025-10-050',
                'ref_number' => '050',
                'is_continuation' => false,
            ]);

        $poTransaction = Transaction::where('reference_number', 'PO-MBO-2025-10-050')->first();
        $po = PurchaseOrder::where('transaction_id', $poTransaction->id)->first();

        $this->assertEquals('123 Main Street', $po->supplier_address);

        // Update supplier address
        $this->supplier->update(['address' => '456 Oak Avenue']);

        // Reload PO and verify address hasn't changed
        $po->refresh();
        $this->assertEquals('123 Main Street', $po->supplier_address); // Still old address
    }

    /** @test */
    public function test_update_po_changes_reference_number(): void
    {
        // Create PR + PO
        $prTransaction = Transaction::factory()->create([
            'procurement_id' => $this->procurement->id,
            'category' => 'PR',
            'reference_number' => 'PR-GAA-2025-10-001',
        ]);
        PurchaseRequest::factory()->create([
            'transaction_id' => $prTransaction->id,
            'fund_type_id' => $this->fundType->id,
        ]);

        $poTransaction = Transaction::factory()->create([
            'procurement_id' => $this->procurement->id,
            'category' => 'PO',
            'reference_number' => 'PO-2025-10-050',
            'is_continuation' => false,
        ]);
        $po = PurchaseOrder::factory()->create([
            'transaction_id' => $poTransaction->id,
            'supplier_id' => $this->supplier->id,
            'supplier_address' => '123 Main Street',
            'contract_price' => 100000.00,
        ]);

        $response = $this->actingAs($this->endorser)
            ->put(route('purchase-orders.update', $po->id), [
                'supplier_id' => $this->supplier->id,
                'contract_price' => 100000.00,
                'ref_year' => '2025',
                'ref_month' => '11',
                'ref_number' => '075',
                'is_continuation' => false,
            ]);

        $response->assertRedirect(route('purchase-orders.show', $po->id));

        $this->assertDatabaseHas('transactions', [
            'id' => $poTransaction->id,
            'reference_number' => 'PO-MBO-2025-11-075',
        ]);
    }

    /** @test */
    public function test_update_po_with_supplier_change_updates_address_snapshot(): void
    {
        // Create PR + PO
        $prTransaction = Transaction::factory()->create([
            'procurement_id' => $this->procurement->id,
            'category' => 'PR',
            'reference_number' => 'PR-GAA-2025-10-001',
        ]);
        PurchaseRequest::factory()->create([
            'transaction_id' => $prTransaction->id,
            'fund_type_id' => $this->fundType->id,
        ]);

        $poTransaction = Transaction::factory()->create([
            'procurement_id' => $this->procurement->id,
            'category' => 'PO',
            'reference_number' => 'PO-2025-10-050',
        ]);
        $po = PurchaseOrder::factory()->create([
            'transaction_id' => $poTransaction->id,
            'supplier_id' => $this->supplier->id,
            'supplier_address' => '123 Main Street',
            'contract_price' => 100000.00,
        ]);

        // Create new supplier
        $newSupplier = Supplier::factory()->create([
            'name' => 'New Supplier Co.',
            'address' => '789 Elm Street',
        ]);

        $response = $this->actingAs($this->endorser)
            ->put(route('purchase-orders.update', $po->id), [
                'supplier_id' => $newSupplier->id,
                'contract_price' => 100000.00,
                'ref_year' => '2025',
                'ref_month' => '10',
                'ref_number' => '050',
                'is_continuation' => false,
            ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('purchase_orders', [
            'id' => $po->id,
            'supplier_id' => $newSupplier->id,
            'supplier_address' => '789 Elm Street', // Updated to new supplier's address
        ]);
    }

    /** @test */
    public function test_delete_po_fails_if_voucher_exists(): void
    {
        // Create full chain: PR → PO → VCH
        $prTransaction = Transaction::factory()->create([
            'procurement_id' => $this->procurement->id,
            'category' => 'PR',
            'reference_number' => 'PR-GAA-2025-10-001',
        ]);
        PurchaseRequest::factory()->create([
            'transaction_id' => $prTransaction->id,
            'fund_type_id' => $this->fundType->id,
        ]);

        $poTransaction = Transaction::factory()->create([
            'procurement_id' => $this->procurement->id,
            'category' => 'PO',
            'reference_number' => 'PO-2025-10-050',
        ]);
        $po = PurchaseOrder::factory()->create([
            'transaction_id' => $poTransaction->id,
            'supplier_id' => $this->supplier->id,
            'supplier_address' => '123 Main Street',
            'contract_price' => 100000.00,
        ]);

        $vchTransaction = Transaction::factory()->create([
            'procurement_id' => $this->procurement->id,
            'category' => 'VCH',
            'reference_number' => 'VCH-2025-000001',
        ]);
        Voucher::factory()->create([
            'transaction_id' => $vchTransaction->id,
            'payee' => 'Test Payee',
        ]);

        $response = $this->actingAs($this->endorser)
            ->delete(route('purchase-orders.destroy', $po->id));

        $response->assertRedirect();
        $response->assertSessionHas('error', 'Cannot delete Purchase Order because Voucher VCH-2025-000001 exists. Delete the Voucher first.');

        $this->assertDatabaseHas('purchase_orders', ['id' => $po->id]);
        $this->assertDatabaseHas('transactions', ['id' => $poTransaction->id, 'deleted_at' => null]);
    }

    /** @test */
    public function test_viewer_cannot_create_po(): void
    {
        // Create PR first
        $prTransaction = Transaction::factory()->create([
            'procurement_id' => $this->procurement->id,
            'category' => 'PR',
            'reference_number' => 'PR-GAA-2025-10-001',
        ]);
        PurchaseRequest::factory()->create([
            'transaction_id' => $prTransaction->id,
            'fund_type_id' => $this->fundType->id,
        ]);

        $response = $this->actingAs($this->viewer)
            ->post(route('procurements.purchase-orders.store', $this->procurement), [
                'supplier_id' => $this->supplier->id,
                'contract_price' => 125000.50,
                'ref_year' => '2025',
                'ref_month' => '10',
                'manual_reference' => true,
                'reference_number' => 'PO-2025-10-042',
                'ref_number' => '042',
                'is_continuation' => false,
            ]);

        $response->assertForbidden();
    }

    /** @test */
    public function test_contract_price_validation(): void
    {
        // Create PR first
        $prTransaction = Transaction::factory()->create([
            'procurement_id' => $this->procurement->id,
            'category' => 'PR',
            'reference_number' => 'PR-GAA-2025-10-001',
        ]);
        PurchaseRequest::factory()->create([
            'transaction_id' => $prTransaction->id,
            'fund_type_id' => $this->fundType->id,
        ]);

        // Test min value violation
        $response = $this->actingAs($this->endorser)
            ->post(route('procurements.purchase-orders.store', $this->procurement), [
                'supplier_id' => $this->supplier->id,
                'contract_price' => 0.00, // Below min 0.01
                'ref_year' => '2025',
                'ref_month' => '10',
                'manual_reference' => true,
                'reference_number' => 'PO-2025-10-042',
                'ref_number' => '042',
                'is_continuation' => false,
            ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('contract_price');

        // Test required
        $response = $this->actingAs($this->endorser)
            ->post(route('procurements.purchase-orders.store', $this->procurement), [
                'supplier_id' => $this->supplier->id,
                // contract_price missing
                'ref_year' => '2025',
                'ref_month' => '10',
                'manual_reference' => true,
                'reference_number' => 'PO-2025-10-043',
                'ref_number' => '043',
                'is_continuation' => false,
            ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('contract_price');
    }
}
