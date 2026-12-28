<?php

namespace App\Services;

use App\Exceptions\NoActiveWorkflowException;
use App\Exceptions\SSOUnavailableException;
use App\Models\FundType;
use App\Models\Office;
use App\Models\Particular;
use App\Models\Procurement;
use App\Models\ProcurementStatusHistory;
use App\Models\PurchaseRequest;
use App\Models\Transaction;
use App\Models\TransactionStatusHistory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlanningLocalImport
{
    public function __construct(
        private SSOOfficeService $offices,
        private ReferenceNumberService $references,
        private WorkflowAssignmentService $workflows,
    ) {}

    public function create(array $payload): array
    {
        $this->validateTotals($payload);
        if (isset($payload['registration_basis'])) {
            $sources = [$payload['source'], ...($payload['source']['allocations'] ?? [])];
            foreach ($sources as $source) {
                if (strcasecmp(trim($source['mode'] ?? ''), 'Competitive Bidding') !== 0) {
                    throw ValidationException::withMessages(['source.mode' => 'EPA requires Competitive Bidding for every source.']);
                }
            }
            $entries = array_map('intval', array_column($sources, 'app_entry_id'));
            $seen = [];
            foreach ($payload['items'] as $item) {
                $line = ($item['source_app_entry_id'] ?? '').':'.($item['source_item_key'] ?? '');
                if (empty($item['source_item_key']) || ! in_array((int) ($item['source_app_entry_id'] ?? 0), $entries, true) || isset($seen[$line])) {
                    throw ValidationException::withMessages(['items' => 'EPA requires a unique approved source allocation and item key for each line.']);
                }
                $seen[$line] = true;
            }
        }
        $payload['idempotency_key'] = strtolower($payload['idempotency_key']);
        $hash = hash('sha256', json_encode($this->canonicalize($payload), JSON_THROW_ON_ERROR));
        $existing = DB::table('planning_local_receipts')->where('idempotency_key', $payload['idempotency_key'])->first();
        if ($existing) {
            abort_unless(hash_equals($existing->payload_hash, $hash), 409, 'This retry key already belongs to a different purchase request.');

            return ['created' => false, 'receipt' => $this->receipt($existing)];
        }

        $actor = User::find(config('planning_local.actor_id'));
        abort_unless($actor && ! $actor->is_active && $actor->office_id === null && $actor->sso_uuid === null
            && $actor->password === null && $actor->email === 'procurement-planning-local@integration.invalid'
            && $actor->name === 'Procurement Planning local integration',
            503, 'The disabled local integration actor has not been configured.');

        try {
            $office = $this->offices->resolve((int) $payload['office_sso_id']);
        } catch (SSOUnavailableException) {
            abort(503, 'The SSO office directory is temporarily unavailable.');
        }
        if (! $office || ! $office->is_active || $office->sso_id === null) {
            throw ValidationException::withMessages(['office_sso_id' => 'Choose an active SSO office with a valid reference abbreviation.']);
        }
        if (($payload['is_consolidated'] ?? false) === true) {
            $this->verifyConsolidatingOffices($payload, $office);
        }

        return DB::transaction(function () use ($payload, $hash, $actor, $office) {
            // The unique upsert obtains an exclusive lock without overwriting a
            // prior payload. Concurrent retries wait for the first transaction.
            DB::table('planning_local_receipts')->upsert([[
                'idempotency_key' => $payload['idempotency_key'],
                'payload_hash' => $hash,
                'source_snapshot' => json_encode([
                    'source_system' => 'Procurement Planning local integration',
                    'request' => $payload,
                    'verified_office' => [
                        'id' => $office->id, 'sso_id' => $office->sso_id,
                        'name' => $office->name, 'abbreviation' => $office->abbreviation,
                    ],
                ], JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]], ['idempotency_key'], ['idempotency_key']);
            $receipt = DB::table('planning_local_receipts')->where('idempotency_key', $payload['idempotency_key'])
                ->lockForUpdate()->first();
            abort_unless(hash_equals($receipt->payload_hash, $hash), 409, 'This retry key already belongs to a different purchase request.');
            if ($receipt->purchase_request_id !== null) {
                return ['created' => false, 'receipt' => $this->receipt($receipt)];
            }

            $fund = FundType::whereKey($payload['fund_type_id'])->where('is_active', true)->first();
            if (! $fund) {
                throw ValidationException::withMessages(['fund_type_id' => 'Choose an active OPTS fund type.']);
            }
            if (($payload['is_consolidated'] ?? false) === true) {
                $accepted = [mb_strtolower(trim($fund->name)), mb_strtolower(trim($fund->abbreviation ?? ''))];
                foreach ($payload['source']['allocations'] as $allocation) {
                    if (! in_array(mb_strtolower(trim($allocation['fund_source'])), $accepted, true)) {
                        throw ValidationException::withMessages(['fund_type_id' => 'Choose the approved fund shared by all contributing items.']);
                    }
                }
            }
            if (! Particular::whereKey($payload['particular_id'])->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['particular_id' => 'Choose an active OPTS particular.']);
            }

            $amount = (int) $payload['amount_centavos'];
            $procurement = Procurement::create([
                'end_user_id' => $office->id,
                'particular_id' => $payload['particular_id'],
                'purpose' => $payload['purpose'],
                'abc_amount' => intdiv($amount, 100).'.'.str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT),
                'date_of_entry' => now()->toDateString(),
                'status' => Procurement::STATUS_IN_PROGRESS,
                'created_by_user_id' => $actor->id,
            ]);
            if (isset($payload['registration_basis'])) {
                $procurement->epa_status = 'held';
                $procurement->save();
            }
            $registeredAt = now();
            $transaction = Transaction::create([
                'procurement_id' => $procurement->id,
                'category' => Transaction::CATEGORY_PURCHASE_REQUEST,
                'reference_number' => $this->references->allocateDocumentReference(
                    'PR', $registeredAt->format('Y'), $registeredAt->format('m'), $fund->abbreviation, officeAbbreviation: $office->abbreviation
                ),
                'status' => 'Created',
                'is_continuation' => false,
                'created_by_user_id' => $actor->id,
            ]);

            try {
                // The actor has no office, so no employee is represented as the
                // current holder. The workflow owns the first receiving office.
                $this->workflows->assignWorkflow($transaction, $actor);
            } catch (NoActiveWorkflowException) {
                abort(503, 'Configure an active PR workflow before registering Planning requests.');
            }

            $pr = PurchaseRequest::create([
                'transaction_id' => $transaction->id,
                'fund_type_id' => $payload['fund_type_id'],
            ]);
            $reason = 'Created by the local Procurement Planning integration; source APP v'.$payload['source']['app_version'].'. PR approval/signatures remain pending.';
            ProcurementStatusHistory::create([
                'procurement_id' => $procurement->id, 'old_status' => null,
                'new_status' => $procurement->status, 'reason' => $reason,
                'changed_by_user_id' => $actor->id, 'created_at' => now(),
            ]);
            TransactionStatusHistory::create([
                'transaction_id' => $transaction->id, 'old_status' => null,
                'new_status' => $transaction->status, 'reason' => $reason,
                'changed_by_user_id' => $actor->id, 'created_at' => now(),
            ]);
            DB::table('planning_local_receipts')->where('id', $receipt->id)->update([
                'procurement_id' => $procurement->id,
                'transaction_id' => $transaction->id,
                'purchase_request_id' => $pr->id,
                'pr_digest' => $payload['pr_digest'] ?? null,
                'updated_at' => now(),
            ]);

            return ['created' => true, 'receipt' => $this->find($payload['idempotency_key'])];
        }, 5);
    }

    public function recordEpaEvent(string $key, string $operation, array $payload): array
    {
        $key = strtolower($key);
        $hash = hash('sha256', json_encode($this->canonicalize($payload), JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($key, $operation, $payload, $hash) {
            // SQLite ignores SELECT FOR UPDATE. A write before the first read serializes competing retries on both engines.
            $receipts = DB::table('planning_local_receipts')->where('idempotency_key', $key);
            $receipts->update(['idempotency_key' => $key]);
            $receipt = $receipts->first();
            abort_unless($receipt, 404);
            $procurement = Procurement::whereKey($receipt->procurement_id)->lockForUpdate()->first();
            $transaction = Transaction::whereKey($receipt->transaction_id)->where('procurement_id', $receipt->procurement_id)->lockForUpdate()->first();
            $pr = PurchaseRequest::whereKey($receipt->purchase_request_id)->where('transaction_id', $receipt->transaction_id)->lockForUpdate()->first();
            abort_unless($procurement && $transaction && $pr && $procurement->epa_status !== null, 409, 'The original EPA registration must exist.');
            $event = DB::table('planning_epa_events')->where('receipt_id', $receipt->id)
                ->where('operation', $operation)->where('revision', $payload['revision'])->first();
            if ($event) {
                abort_unless(hash_equals($event->payload_hash, $hash), 409, 'Evidence conflicts with the saved EPA operation.');

                return $this->receipt($receipt);
            }
            abort_unless($procurement->epa_status === 'held' && $transaction->status !== 'Cancelled'
                && $procurement->status !== 'Cancelled', 409, 'This EPA record cannot be changed.');
            $original = json_decode($receipt->source_snapshot, true, flags: JSON_THROW_ON_ERROR)['request'];
            abort_if((int) $payload['final_app_id'] === (int) $original['source']['app_id'], 422, 'Final APP evidence must identify a separate approved plan.');
            if ($operation === 'reconcile') {
                abort_unless((int) $payload['revision'] === $receipt->epa_revision + 1
                    && hash_equals($receipt->pr_digest, $payload['previous_pr_digest']), 409, 'The EPA revision has changed.');
                $this->validateTotals($payload);
                if (hash_equals($receipt->pr_digest, $payload['pr_digest'])) {
                    $previous = $original;
                    if ($receipt->epa_revision > 0) {
                        $snapshot = DB::table('planning_epa_events')->where('receipt_id', $receipt->id)
                            ->where('operation', 'reconcile')->where('revision', $receipt->epa_revision)->value('evidence');
                        $previous = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
                    }
                    abort_unless((int) $previous['amount_centavos'] === (int) $payload['amount_centavos']
                        && $this->canonicalize($previous['items']) === $this->canonicalize($payload['items']),
                        409, 'Changed PR content needs a newly reviewed digest.');
                }
                $originalKeys = [];
                foreach ($original['items'] as $item) {
                    $originalKeys[$item['source_app_entry_id'].':'.$item['source_item_key']] = $item['unit'];
                }
                $seen = [];
                foreach ($payload['items'] as $item) {
                    $line = $item['source_app_entry_id'].':'.$item['source_item_key'];
                    if (($originalKeys[$line] ?? null) !== $item['unit'] || isset($seen[$line])) {
                        throw ValidationException::withMessages(['items' => 'Corrected lines must use unique original source identities and units.']);
                    }
                    $seen[$line] = true;
                }
                $amount = (int) $payload['amount_centavos'];
                $procurement->abc_amount = intdiv($amount, 100).'.'.str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
                DB::table('planning_local_receipts')->where('id', $receipt->id)->update([
                    'pr_digest' => $payload['pr_digest'], 'epa_revision' => $payload['revision'], 'updated_at' => now(),
                ]);
            } else {
                abort_unless((int) $payload['revision'] === (int) $receipt->epa_revision
                    && hash_equals($receipt->pr_digest, $payload['pr_digest']), 409, 'Release requires the current reviewed PR revision.');
                $prior = DB::table('planning_epa_events')->where('receipt_id', $receipt->id)
                    ->where('operation', 'reconcile')->where('revision', $receipt->epa_revision)->first();
                abort_unless($prior && hash_equals($prior->payload_hash, $payload['reconciliation_digest']), 409, 'Release requires the confirmed reconciliation evidence.');
                $evidence = json_decode($prior->evidence, true, flags: JSON_THROW_ON_ERROR);
                foreach (['final_app_id', 'final_app_version', 'final_app_digest'] as $field) {
                    abort_unless((string) $evidence[$field] === (string) $payload[$field], 409, 'Reconcile this PR against the selected Final APP first.');
                }
                $procurement->epa_status = 'released';
            }
            $procurement->save();
            DB::table('planning_epa_events')->insert([
                'receipt_id' => $receipt->id, 'operation' => $operation, 'revision' => $payload['revision'],
                'payload_hash' => $hash, 'evidence' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);

            return $this->find($key);
        }, 5);
    }

    public function find(string $key): array
    {
        $row = DB::table('planning_local_receipts')->where('idempotency_key', strtolower($key))->first();
        abort_unless($row, 404);

        return $this->receipt($row);
    }

    private function receipt(object $row): array
    {
        $transaction = Transaction::withTrashed()->find($row->transaction_id);
        $procurement = Procurement::withTrashed()->find($row->procurement_id);
        abort_unless($transaction && $procurement && $row->purchase_request_id, 503, 'The integration receipt is incomplete.');

        $digests = $procurement->epa_status === null ? [] : DB::table('planning_epa_events')->where('receipt_id', $row->id)
            ->where('revision', $row->epa_revision)->pluck('payload_hash', 'operation')->all();

        return [
            'procurement_id' => $procurement->id,
            'pr_id' => $row->purchase_request_id,
            'transaction_id' => $transaction->id,
            'reference' => $transaction->reference_number,
            'procurement_status' => $procurement->trashed() ? 'Deleted' : $procurement->status,
            'transaction_status' => $transaction->trashed() ? 'Deleted' : $transaction->status,
            ...($procurement->epa_status === null ? [] : [
                'epa_status' => $procurement->epa_status,
                'epa_revision' => (int) $row->epa_revision,
                'pr_digest' => $row->pr_digest,
                ...(isset($digests['reconcile']) ? ['reconciliation_digest' => $digests['reconcile']] : []),
                ...(isset($digests['release']) ? ['release_digest' => $digests['release']] : []),
            ]),
            'workflow_assigned' => $transaction->workflow_id !== null,
        ];
    }

    private function verifyConsolidatingOffices(array $payload, Office $requester): void
    {
        $source = $payload['source'];
        if ($requester->abbreviation !== 'MMO' || $source['office_abbreviation'] !== $requester->abbreviation
            || $source['office_name'] !== $requester->name) {
            throw ValidationException::withMessages(['office_sso_id' => 'Only the Municipal Mayor’s Office can register a consolidated PR.']);
        }
        try {
            $this->offices->refreshIfStale();
        } catch (SSOUnavailableException) {
            abort(503, 'The SSO office directory is temporarily unavailable.');
        }
        $allocations = collect($source['allocations']);
        $offices = Office::where('is_active', true)->whereIn('sso_id', $allocations->pluck('office_sso_id')->unique())->get()->keyBy('sso_id');
        foreach ($allocations as $allocation) {
            $office = $offices->get($allocation['office_sso_id']);
            if (! $office || $office->abbreviation !== $allocation['office_abbreviation'] || $office->name !== $allocation['office_name']) {
                throw ValidationException::withMessages(['source.allocations' => 'Each contributing office must match its active SSO directory record.']);
            }
        }
    }

    private function validateTotals(array $payload): void
    {
        $allocations = $payload['source']['allocations'] ?? null;
        $consolidated = ($payload['is_consolidated'] ?? false) === true;
        if ($consolidated && empty($allocations)) {
            throw ValidationException::withMessages(['source.allocations' => 'Choose allocations charged to one approved fund for this consolidated PR.']);
        }
        if ($allocations !== null) {
            $byEntry = collect($allocations)->keyBy('app_entry_id');
            if ($byEntry->count() !== count($allocations)) {
                throw ValidationException::withMessages(['source.allocations' => 'Each approved allocation must appear once.']);
            }
            $sharedFields = ['app_id', 'app_version', 'app_digest', 'fiscal_year'];
            if (! $consolidated) {
                array_push($sharedFields, 'office_name', 'office_abbreviation');
            }
            foreach ($allocations as $allocation) {
                foreach ($sharedFields as $field) {
                    if ($allocation[$field] !== $payload['source'][$field]) {
                        throw ValidationException::withMessages(['source.allocations' => $consolidated
                            ? 'All consolidated sources must belong to the same approved APP.'
                            : 'All sources must belong to the same office and approved APP.']);
                    }
                }
                $subtotal = collect($payload['items'])->where('source_app_entry_id', $allocation['app_entry_id'])->sum('total_centavos');
                if ($subtotal !== $allocation['amount_centavos']) {
                    throw ValidationException::withMessages(['source.allocations' => 'Each source amount must equal its item total.']);
                }
            }
            $seen = [];
            foreach ($payload['items'] as $item) {
                $entry = $item['source_app_entry_id'] ?? null;
                $key = $entry.':'.($item['source_item_key'] ?? '');
                if (! $byEntry->has($entry) || empty($item['source_item_key']) || isset($seen[$key])) {
                    throw ValidationException::withMessages(['items' => 'Each item must identify one unique approved source item.']);
                }
                $seen[$key] = true;
            }
        }
        $sum = 0;
        foreach ($payload['items'] as $index => $item) {
            [$whole, $fraction] = array_pad(explode('.', $item['quantity'], 2), 2, '');
            $quantity = ((int) $whole * 1000) + (int) str_pad($fraction, 3, '0');
            $total = intdiv($quantity * (int) $item['unit_cost_centavos'] + 500, 1000);
            if ($quantity <= 0 || $total <= 0 || $total !== (int) $item['total_centavos']) {
                throw ValidationException::withMessages(["items.{$index}.total_centavos" => 'The item total must match its quantity and unit cost, rounded to the nearest centavo.']);
            }
            $sum += $total;
        }
        if ($sum !== (int) $payload['amount_centavos']) {
            throw ValidationException::withMessages(['amount_centavos' => 'The PR amount must equal the sum of its item totals.']);
        }
    }

    private function canonicalize(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalize($item);
            }
        }

        return $value;
    }
}
