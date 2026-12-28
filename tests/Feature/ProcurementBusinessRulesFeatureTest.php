<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\SsoRole;
use App\Http\Requests\StorePurchaseOrderRequest;
use App\Http\Requests\StoreVoucherRequest;
use App\Models\Office;
use App\Models\Particular;
use App\Models\Procurement;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\Supplier;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProcurementBusinessRulesFeatureTest extends TestCase
{
    use RefreshDatabase;

    private array $usersByRole = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (SsoRole::cases() as $role) {
            $this->usersByRole[$role->value] = User::factory()->create(['office_id' => Office::factory()->create()->id])
                ->setCurrentSsoRole($role);
        }
    }

    public function test_po_validation_fails_when_no_pr_exists(): void
    {
        $procurement = $this->createProcurement();

        $response = $this->actingAs($this->usersByRole['standard'])
            ->post(route('procurements.purchase-orders.store', $procurement), $this->poInput());

        $response->assertRedirect();
        $response->assertSessionHasErrors('procurement');
        $this->assertDatabaseMissing('transactions', ['procurement_id' => $procurement->id, 'category' => 'PO']);
    }

    public static function unfinishedDocuments(): iterable
    {
        foreach (['Created', 'In Progress', 'On Hold', 'Cancelled'] as $status) {
            yield "PR $status" => ['PO', 'purchase-orders', $status, 'Complete the purchase request before creating a purchase order.'];
            yield "PO $status" => ['VCH', 'vouchers', $status, 'Complete the purchase order before creating a voucher.'];
        }
    }

    #[DataProvider('unfinishedDocuments')]
    public function test_incomplete_predecessor_blocks_workspace_form_and_save(string $category, string $resource, string $status, string $reason): void
    {
        $procurement = $this->createProcurement();
        $pr = $this->createPurchaseRequest($procurement);
        $previous = $pr;
        if ($category === 'VCH') {
            $pr->update(['status' => 'Completed']);
            $previous = $this->createPurchaseOrder($procurement, $pr);
        }
        $previous->update(['status' => $status]);

        $this->actingAs($this->usersByRole['standard']);
        $this->get(route('procurements.show', $procurement))
            ->assertInertia(fn ($page) => $page->where('canCreate'.$category, false));
        $this->get(route("procurements.$resource.create", $procurement))
            ->assertRedirect(route('procurements.show', $procurement))
            ->assertSessionHas('error', $reason);
        $input = $category === 'PO' ? $this->poInput() : ['payee' => 'Demo Payee', 'ref_month' => '10'];
        $input['ref_year'] = now()->format('Y');
        $this->post(route("procurements.$resource.store", $procurement), $input)
            ->assertSessionHasErrors(['procurement' => $reason]);
        $this->assertDatabaseMissing('transactions', ['procurement_id' => $procurement->id, 'category' => $category]);
        $this->assertDatabaseCount('reference_sequences', 0);
    }

    public function test_po_validation_passes_when_pr_completed(): void
    {
        $procurement = $this->createProcurement();
        $this->createPurchaseRequest($procurement)->update(['status' => 'Completed']);

        $response = $this->actingAs($this->usersByRole['standard'])
            ->post(route('procurements.purchase-orders.store', $procurement), $this->poInput());

        $response->assertRedirect(route('procurements.show', $procurement));
        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('transactions', ['procurement_id' => $procurement->id, 'category' => 'PO']);
    }

    public function test_vch_validation_fails_when_no_po_exists(): void
    {
        $procurement = $this->createProcurement();
        $this->createPurchaseRequest($procurement);

        $response = $this->actingAs($this->usersByRole['standard'])
            ->post(route('procurements.vouchers.store', $procurement), [
                'ref_year' => '2026',
                'ref_month' => '10',
                'payee' => 'Demo Payee',
            ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('procurement');
        $this->assertDatabaseMissing('transactions', ['procurement_id' => $procurement->id, 'category' => 'VCH']);
    }

    public function test_vch_validation_passes_when_po_completed(): void
    {
        $procurement = $this->createProcurement();
        $pr = $this->createPurchaseRequest($procurement);
        $pr->update(['status' => 'Completed']);
        $this->createPurchaseOrder($procurement, $pr)->update(['status' => 'Completed']);

        $response = $this->actingAs($this->usersByRole['standard'])
            ->post(route('procurements.vouchers.store', $procurement), [
                'ref_year' => '2026',
                'ref_month' => '10',
                'payee' => 'Demo Payee',
            ]);

        $response->assertRedirect(route('procurements.show', $procurement));
        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('transactions', ['procurement_id' => $procurement->id, 'category' => 'VCH']);
    }

    private function poInput(): array
    {
        return [
            'supplier_id' => Supplier::factory()->create()->id,
            'contract_price' => 10000,
            'ref_year' => '2026',
            'ref_month' => '10',
            'ref_number' => '001',
            'is_continuation' => false,
        ];
    }

    /** @test */
    public function authorization_fails_for_viewer_role_on_po_request(): void
    {
        $user = $this->usersByRole['guest'];
        $procurement = $this->createProcurement();

        $request = StorePurchaseOrderRequest::createFrom(
            request()->replace(['procurement_id' => $procurement->id])
        );
        $request->setUserResolver(fn () => $user);

        $this->assertFalse($request->authorize());
    }

    /** @test */
    public function authorization_passes_for_endorser_role_on_po_request(): void
    {
        $user = $this->usersByRole['standard'];
        $procurement = $this->createProcurement();

        $request = StorePurchaseOrderRequest::createFrom(
            request()->replace(['procurement_id' => $procurement->id])
        );
        $request->setUserResolver(fn () => $user);

        $this->assertTrue($request->authorize());
    }

    /** @test */
    public function authorization_fails_for_viewer_role_on_vch_request(): void
    {
        $user = $this->usersByRole['guest'];
        $procurement = $this->createProcurement();

        $request = StoreVoucherRequest::createFrom(
            request()->replace(['procurement_id' => $procurement->id])
        );
        $request->setUserResolver(fn () => $user);

        $this->assertFalse($request->authorize());
    }

    /** @test */
    public function authorization_passes_for_administrator_role_on_vch_request(): void
    {
        $user = $this->usersByRole['administrator'];
        $procurement = $this->createProcurement();

        $request = StoreVoucherRequest::createFrom(
            request()->replace(['procurement_id' => $procurement->id])
        );
        $request->setUserResolver(fn () => $user);

        $this->assertTrue($request->authorize());
    }

    private function createProcurement(): Procurement
    {
        $user = $this->usersByRole['standard'];
        $office = Office::factory()->create();
        $particular = Particular::factory()->create();

        return Procurement::create([
            'end_user_id' => $office->id,
            'particular_id' => $particular->id,
            'purpose' => 'Test Purpose',
            'abc_amount' => 10000.00,
            'date_of_entry' => now()->toDateString(),
            'status' => Procurement::STATUS_CREATED,
            'created_by_user_id' => $user->id,
        ]);
    }

    private function createPurchaseRequest(Procurement $procurement): Transaction
    {
        $transaction = Transaction::create([
            'procurement_id' => $procurement->id,
            'category' => Transaction::CATEGORY_PURCHASE_REQUEST,
            'reference_number' => 'PR-TEST-'.uniqid(),
            'status' => 'Created',
            'created_by_user_id' => $procurement->created_by_user_id,
        ]);

        PurchaseRequest::factory()->create(['transaction_id' => $transaction->id]);

        return $transaction;
    }

    private function createPurchaseOrder(Procurement $procurement, Transaction $prTransaction): Transaction
    {
        $transaction = Transaction::create([
            'procurement_id' => $procurement->id,
            'category' => Transaction::CATEGORY_PURCHASE_ORDER,
            'reference_number' => 'PO-TEST-'.uniqid(),
            'status' => 'Created',
            'created_by_user_id' => $procurement->created_by_user_id,
        ]);

        PurchaseOrder::factory()->create(['transaction_id' => $transaction->id]);

        return $transaction;
    }
}
