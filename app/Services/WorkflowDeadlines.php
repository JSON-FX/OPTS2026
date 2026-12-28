<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class WorkflowDeadlines
{
    public const TIMEZONE = 'Asia/Manila';

    public const RELATIONS = ['currentOffice', 'currentStep.substeps', 'currentSubstep', 'procurement'];

    private const ACTIVE = ['Created', 'In Progress'];

    public function __construct(private EtaCalculationService $eta) {}

    public function candidates(): Builder
    {
        return Transaction::query()->with(self::RELATIONS)
            ->whereIn('status', self::ACTIVE)
            ->whereNotNull('received_at')->whereNotNull('current_office_id')->whereNotNull('current_step_id')
            ->whereHas('procurement', fn ($query) => $query->whereIn('status', self::ACTIVE));
    }

    public function dueAt(Transaction $transaction): ?Carbon
    {
        if (! $transaction->received_at || ! $transaction->currentStep || ! $transaction->currentOffice?->is_active
            || ! $transaction->currentOffice->sso_id
            || ! in_array($transaction->status, self::ACTIVE, true)
            || ! in_array($transaction->procurement?->status, self::ACTIVE, true)
            || $transaction->procurement->epa_status === 'held') {
            return null;
        }

        // Out-of-workflow receipts can retain the previous office's step.
        $target = $transaction->current_substep_id ? $transaction->currentSubstep : $transaction->currentStep;
        if ($target?->office_id !== $transaction->current_office_id) {
            return null;
        }

        return $transaction->current_substep_id
            ? $this->eta->getCurrentSubstepEta($transaction)
            : $this->eta->getCurrentStepEta($transaction);
    }

    public function inWindow(Carbon $due, int $days, Carbon $now): bool
    {
        $start = $due->copy()->setTimezone(self::TIMEZONE)->subWeekdays($days)->setTime(8, 0);

        return $now->gte($start) && $now->lt($due);
    }
}
