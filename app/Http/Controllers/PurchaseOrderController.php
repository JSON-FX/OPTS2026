<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\NoActiveWorkflowException;
use App\Http\Requests\StorePurchaseOrderRequest;
use App\Http\Requests\UpdatePurchaseOrderRequest;
use App\Models\ActionTaken;
use App\Models\Procurement;
use App\Models\PurchaseOrder;
use App\Models\Transaction;
use App\Services\EndorsementService;
use App\Services\ProcurementBusinessRules;
use App\Services\ReferenceNumberService;
use App\Services\TimelineService;
use App\Services\WorkflowAssignmentService;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PurchaseOrderController extends Controller
{
    public function __construct(
        private readonly ReferenceNumberService $refNumberService,
        private readonly ProcurementBusinessRules $businessRules,
        private readonly EndorsementService $endorsementService,
        private readonly WorkflowAssignmentService $workflowService,
        private readonly TimelineService $timelineService
    ) {}

    /**
     * Story 2.7 AC#6 - Display PO creation form with procurement summary, PR reference, and supplier list.
     */
    public function create(Procurement $procurement): Response|RedirectResponse
    {
        if (! $this->businessRules->canCreatePO($procurement)) {
            return redirect()
                ->route('procurements.show', $procurement)
                ->with('error', $procurement->epa_status === 'held' ? 'BAC Secretariat must release the EPA award restriction first.' : 'Purchase Request required before creating Purchase Order');
        }

        $procurement->load([
            'endUser:id,name,abbreviation',
            'particular:id,description',
            'purchaseRequest.fundType',
            'purchaseRequest.transaction',
            'purchaseOrder.transaction',
            'voucher.transaction',
        ])->makeVisible(['abc_amount']);

        $suppliers = \App\Models\Supplier::where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'address']);

        $workflows = \App\Models\Workflow::where('is_active', true)
            ->where('category', 'PO')
            ->withAvailableOffices()
            ->with('steps.office', 'steps.substeps.office')
            ->orderBy('name')
            ->get();

        return Inertia::render('PurchaseOrders/Create', [
            'procurement' => $procurement,
            'purchaseRequest' => $procurement->purchaseRequest,
            'suppliers' => $suppliers,
            'workflows' => $workflows,
            'workflowPreview' => $this->workflowService->getWorkflowPreview('PO'),
            'referenceNumbering' => $this->refNumberService->nextNumberingDefaults('PO'),
        ]);
    }

    /**
     * Story 2.7 AC#8-9 - Create PO with manual reference number and supplier address snapshot.
     */
    public function store(StorePurchaseOrderRequest $request, Procurement $procurement): RedirectResponse
    {
        // AC#5 - Business rule validation
        if (! $this->businessRules->canCreatePO($procurement)) {
            return back()
                ->withInput()
                ->withErrors(['procurement' => $procurement->epa_status === 'held' ? 'BAC Secretariat must release the EPA award restriction first.' : 'Purchase Request required before creating Purchase Order']);
        }

        try {
            // AC#9-10 - Get supplier for address snapshot (immutable)
            $supplier = \App\Models\Supplier::findOrFail($request->input('supplier_id'));

            $referenceNumber = DB::transaction(function () use ($request, $procurement, $supplier) {
                $lockedProcurement = Procurement::whereKey($procurement->id)->lockForUpdate()->firstOrFail();
                if (! $this->businessRules->canCreatePO($lockedProcurement)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['procurement' => $lockedProcurement->epa_status === 'held' ? 'BAC Secretariat must release the EPA award restriction first.' : 'The procurement already contains this document or its prerequisite is missing.']);
                }

                $office = (string) $lockedProcurement->endUser?->abbreviation;
                if ($request->boolean('manual_reference')) {
                    $referenceNumber = $request->string('reference_number')->toString();
                    $this->refNumberService->reserveManualDocumentReference('PO', $referenceNumber, $office, isContinuation: $request->boolean('is_continuation'));
                } else {
                    $referenceNumber = $this->refNumberService->allocateDocumentReference(
                        'PO', $request->string('ref_year')->toString(), $request->string('ref_month')->toString(),
                        isContinuation: $request->boolean('is_continuation'), officeAbbreviation: $office
                    );
                }

                $transaction = Transaction::create([
                    'procurement_id' => $procurement->id,
                    'category' => Transaction::CATEGORY_PURCHASE_ORDER,
                    'reference_number' => $referenceNumber,
                    'is_continuation' => $request->boolean('is_continuation'),
                    'status' => 'Created',
                    'created_by_user_id' => auth()->id(),
                ]);

                try {
                    $this->workflowService->assignWorkflow($transaction, auth()->user(), $request->filled('workflow_id') ? $request->integer('workflow_id') : null);
                } catch (NoActiveWorkflowException $e) {
                    // Workflow is optional - continue without it
                }

                PurchaseOrder::create([
                    'transaction_id' => $transaction->id,
                    'supplier_id' => $supplier->id,
                    'supplier_address' => $supplier->address, // Snapshot
                    'contract_price' => $request->input('contract_price'),
                ]);

                // AC#11 - Update procurement status
                if ($procurement->status === 'Created') {
                    $procurement->update(['status' => 'In Progress']);
                }

                return $referenceNumber;
            }, 5);

            // AC#12 - Redirect to procurement detail page
            return redirect()
                ->route('procurements.show', $procurement)
                ->with('success', "Purchase Order {$referenceNumber} created successfully");
        } catch (ValidationException $e) {
            throw $e;
        } catch (QueryException $e) {
            if ($this->refNumberService->isDuplicateReferenceException($e)) {
                throw ValidationException::withMessages(['reference_number' => 'This reference number is already in use. Enter a different reference number.']);
            }

            throw $e;
        } catch (\Exception $e) {
            return redirect()
                ->back()
                ->withInput()
                ->with('error', 'Error creating Purchase Order: '.$e->getMessage());
        }
    }

    /**
     * Story 2.7 AC#16 - Display PO details with supplier, contract price, related PR/procurement.
     */
    public function show(int $id): Response
    {
        $purchaseOrder = PurchaseOrder::with([
            'transaction.procurement.endUser:id,name,abbreviation',
            'transaction.procurement.particular:id,description',
            'transaction.procurement.purchaseRequest.transaction',
            'transaction.procurement.purchaseOrder.transaction',
            'transaction.procurement.voucher.transaction',
            'transaction.currentStep.office',
            'transaction.currentOffice:id,name,abbreviation',
            'transaction.createdBy:id,name',
            'supplier:id,name',
        ])->findOrFail($id);

        // Load related PR
        $purchaseRequest = $purchaseOrder->transaction->procurement->purchaseRequest;
        if ($purchaseRequest) {
            $purchaseRequest->loadMissing('transaction');
        }

        $user = auth()->user();
        $transaction = $purchaseOrder->transaction;

        $canEdit = $user->canProcessTransactions();
        $canDelete = $canEdit && $this->businessRules->canDeletePO($transaction->procurement);
        $canEndorse = $this->endorsementService->canEndorse($transaction, $user);
        $cannotEndorseReason = $canEndorse ? null : $this->endorsementService->getCannotEndorseReason($transaction, $user);
        $canReceive = $this->endorsementService->canReceive($transaction, $user);
        $cannotReceiveReason = $canReceive ? null : $this->endorsementService->getCannotReceiveReason($transaction, $user);
        $canComplete = $this->endorsementService->canComplete($transaction, $user);
        $cannotCompleteReason = $canComplete ? null : $this->endorsementService->getCannotCompleteReason($transaction, $user);
        $canHold = $this->endorsementService->canHold($transaction, $user);
        $cannotHoldReason = $canHold ? null : $this->endorsementService->getCannotHoldReason($transaction, $user);
        $canCancel = $this->endorsementService->canCancel($transaction, $user);
        $cannotCancelReason = $canCancel ? null : $this->endorsementService->getCannotCancelReason($transaction, $user);
        $canResume = $this->endorsementService->canResume($transaction, $user);
        $cannotResumeReason = $canResume ? null : $this->endorsementService->getCannotResumeReason($transaction, $user);

        // Out-of-workflow detection (Story 3.8)
        $outOfWorkflowAction = $transaction->actions()
            ->where('is_out_of_workflow', true)
            ->with(['toOffice:id,name'])
            ->latest()
            ->first();

        $outOfWorkflowInfo = $outOfWorkflowAction ? [
            'is_out_of_workflow' => true,
            'expected_office_name' => $this->endorsementService->getExpectedNextOffice($transaction)?->name,
            'actual_office_name' => $outOfWorkflowAction->toOffice?->name,
        ] : null;

        return Inertia::render('PurchaseOrders/Show', [
            'purchaseOrder' => $purchaseOrder,
            'purchaseRequest' => $purchaseRequest,
            'canEdit' => $canEdit,
            'canDelete' => $canDelete,
            'canEndorse' => $canEndorse,
            'cannotEndorseReason' => $cannotEndorseReason,
            'canReceive' => $canReceive,
            'cannotReceiveReason' => $cannotReceiveReason,
            'canComplete' => $canComplete,
            'cannotCompleteReason' => $cannotCompleteReason,
            'canHold' => $canHold,
            'cannotHoldReason' => $cannotHoldReason,
            'canCancel' => $canCancel,
            'cannotCancelReason' => $cannotCancelReason,
            'canResume' => $canResume,
            'cannotResumeReason' => $cannotResumeReason,
            'outOfWorkflowInfo' => $outOfWorkflowInfo,
            'timeline' => $this->timelineService->getTimeline($transaction),
            'actionHistory' => $this->timelineService->getActionHistory($transaction),
            'actionTakenOptions' => ActionTaken::query()
                ->where('is_active', true)
                ->orderBy('description')
                ->get(['id', 'description']),
            'defaultActionTakenId' => $transaction->currentStep?->action_taken_id,
        ]);
    }

    /**
     * Story 2.7 AC#13 - Display PO edit form with parsed reference number and supplier list.
     */
    public function edit(int $id): Response
    {
        $purchaseOrder = PurchaseOrder::with([
            'transaction.procurement.endUser:id,name,abbreviation',
            'transaction.procurement.particular:id,description',
            'transaction.procurement.purchaseRequest.transaction',
            'transaction.procurement.purchaseOrder.transaction',
            'transaction.procurement.voucher.transaction',
            'transaction.currentOffice:id,name,abbreviation',
            'transaction.createdBy:id,name',
            'transaction.workflow.steps.office:id,name,abbreviation',
            'transaction.workflow.steps.substeps.office:id,name,abbreviation',
            'transaction.currentSubstep',
            'supplier:id,name,address',
        ])->findOrFail($id);

        if (! auth()->user()->canProcessTransactions()) {
            abort(403);
        }

        $suppliers = \App\Models\Supplier::where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'address']);

        return Inertia::render('PurchaseOrders/Edit', [
            'purchaseOrder' => $purchaseOrder,
            'suppliers' => $suppliers,
        ]);
    }

    /**
     * Story 2.7 AC#13-14 - Update PO with supplier change handling (address snapshot update).
     */
    public function update(UpdatePurchaseOrderRequest $request, int $id): RedirectResponse
    {
        $purchaseOrder = PurchaseOrder::with('transaction')->findOrFail($id);

        // AC#14 - If supplier changed, get new supplier's current address for snapshot update
        $supplierAddress = $purchaseOrder->supplier_address; // Keep existing by default
        if ($request->integer('supplier_id') !== $purchaseOrder->supplier_id) {
            $newSupplier = \App\Models\Supplier::findOrFail($request->input('supplier_id'));
            $supplierAddress = $newSupplier->address; // Update to new supplier's address
        }

        try {
            DB::transaction(function () use ($request, $purchaseOrder, $supplierAddress) {
                $transaction = $purchaseOrder->transaction()->lockForUpdate()->firstOrFail();
                $continuation = $request->has('is_continuation') ? $request->boolean('is_continuation') : (bool) $transaction->is_continuation;
                $office = (string) $transaction->procurement->endUser?->abbreviation;
                $reference = $request->input('reference_number', $transaction->reference_number);
                if (! $request->filled('reference_number') && $request->filled('ref_number')) {
                    $reference = $this->refNumberService->buildDocumentReference(
                        'PO', $office, $request->input('ref_year'), $request->input('ref_month'),
                        $request->input('ref_number'), isContinuation: $continuation
                    );
                }
                if ($reference !== $transaction->reference_number || $continuation !== (bool) $transaction->is_continuation) {
                    $this->refNumberService->reserveManualDocumentReference(
                        'PO', $reference, $office, isContinuation: $continuation, excludeTransactionId: $transaction->id
                    );
                    $this->refNumberService->retireReplacedSequence($transaction->reference_number, $reference);
                }
                $purchaseOrder->update([
                    'supplier_id' => $request->input('supplier_id'),
                    'supplier_address' => $supplierAddress,
                    'contract_price' => $request->input('contract_price'),
                ]);

                $transaction->update([
                    'reference_number' => $reference,
                    'is_continuation' => $continuation,
                    'workflow_id' => $request->input('workflow_id', $transaction->workflow_id),
                ]);
            }, 5);
        } catch (QueryException $e) {
            if ($this->refNumberService->isDuplicateReferenceException($e)) {
                throw ValidationException::withMessages(['reference_number' => 'This reference number is already in use. Enter a different reference number.']);
            }

            throw $e;
        }

        return redirect()
            ->route('purchase-orders.show', $id)
            ->with('success', 'Purchase Order updated successfully');
    }

    /**
     * Story 2.7 AC#15 - Soft delete PO with business rule validation (cannot delete if VCH exists).
     */
    public function destroy(int $id): RedirectResponse
    {
        $purchaseOrder = PurchaseOrder::with('transaction.procurement')->findOrFail($id);
        $procurement = $purchaseOrder->transaction->procurement;

        // AC#15 - Business rule: cannot delete PO if Voucher exists
        if (! $this->businessRules->canDeletePO($procurement)) {
            $voucher = $procurement->voucher;
            $voucherRef = $voucher?->transaction?->reference_number ?? 'VCH-UNKNOWN';

            return back()
                ->with('error', "Cannot delete Purchase Order because Voucher {$voucherRef} exists. Delete the Voucher first.");
        }

        DB::transaction(function () use ($purchaseOrder) {
            $purchaseOrder->transaction->delete(); // Soft delete
            $purchaseOrder->delete(); // Soft delete
        });

        return redirect()
            ->route('procurements.show', $procurement->id)
            ->with('success', 'Purchase Order deleted successfully');
    }
}
