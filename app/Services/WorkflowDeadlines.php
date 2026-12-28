<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Office;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class WorkflowDeadlines
{
    public const TIMEZONE = 'Asia/Manila';

    public const RELATIONS = ['currentOffice', 'currentStep.office', 'currentStep.substeps', 'currentSubstep', 'procurement'];

    private const ACTIVE = ['Created', 'In Progress'];

    public function __construct(private EtaCalculationService $eta) {}

    public function candidates(?int $officeId = null): Builder
    {
        return Transaction::query()->with(self::RELATIONS)
            ->whereIn('status', self::ACTIVE)
            ->whereNotNull('current_step_id')
            ->where(fn ($query) => $query->whereNotNull('received_at')->orWhereNotNull('parent_started_at'))
            ->whereHas('procurement', fn ($query) => $query->whereIn('status', self::ACTIVE))
            ->when($officeId !== null, fn ($query) => $query->where(fn ($offices) => $offices
                ->where('current_office_id', $officeId)
                ->orWhereHas('currentStep', fn ($step) => $step->where('office_id', $officeId))));
    }

    public function dueAt(Transaction $transaction): ?Carbon
    {
        return $this->current($transaction)?->due;
    }

    /** A personal assignment only carries the target for the received work. */
    public function current(Transaction $transaction): ?WorkflowDeadline
    {
        if (! $this->active($transaction) || ! $transaction->received_at
            || ! $this->available($transaction->currentOffice)) {
            return null;
        }

        // Out-of-workflow receipts can retain the previous office's step.
        $target = $transaction->currentSubstep ?? $transaction->currentStep;
        if ($target->office_id !== $transaction->current_office_id) {
            return null;
        }

        $due = $transaction->current_substep_id
            ? $this->eta->getCurrentSubstepEta($transaction)
            : $this->eta->getCurrentStepEta($transaction);

        return $due ? new WorkflowDeadline($transaction->currentStep, $transaction->currentSubstep, $transaction->currentOffice, $due) : null;
    }

    /** The parent clock continues even while a handoff is awaiting receipt. */
    public function overall(Transaction $transaction): ?WorkflowDeadline
    {
        if (! $transaction->current_substep_id || ! $transaction->parent_started_at || ! $this->active($transaction)
            || ! $this->available($transaction->currentStep->office)) {
            return null;
        }

        $step = $transaction->currentStep;
        $due = $this->eta->getCurrentStepEta($transaction);

        return $due ? new WorkflowDeadline($step, null, $step->office, $due, overall: true) : null;
    }

    /** @return list<WorkflowDeadline> */
    public function targets(Transaction $transaction): array
    {
        $current = $this->current($transaction);
        $overall = $this->overall($transaction);

        if ($current && $overall && $current->office->id === $overall->office->id && $current->due->equalTo($overall->due)) {
            return [new WorkflowDeadline($overall->step, $current->substep, $overall->office, $overall->due, overall: true)];
        }

        return array_values(array_filter([$current, $overall]));
    }

    private function active(Transaction $transaction): bool
    {
        return $transaction->currentStep
            && (! $transaction->current_substep_id || $transaction->currentSubstep?->workflow_step_id === $transaction->current_step_id)
            && in_array($transaction->status, self::ACTIVE, true)
            && in_array($transaction->procurement?->status, self::ACTIVE, true)
            && $transaction->procurement->epa_status !== 'held';
    }

    private function available(?Office $office): bool
    {
        return $office?->is_active && $office->sso_id > 0;
    }

    public function inWindow(Carbon $due, int $days, Carbon $now): bool
    {
        $start = $due->copy()->setTimezone(self::TIMEZONE)->subWeekdays($days)->setTime(8, 0);

        return $now->gte($start) && $now->lt($due);
    }
}
