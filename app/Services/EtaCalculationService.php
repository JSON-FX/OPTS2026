<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Transaction;
use Illuminate\Support\Carbon;

class EtaCalculationService
{
    protected int $idleThresholdDays;

    public function __construct()
    {
        $this->idleThresholdDays = (int) config('opts.idle_threshold_days', 2);
    }

    /**
     * Calculate ETA for current step completion.
     * Returns the date when the current step should be completed.
     */
    public function getCurrentStepEta(Transaction $transaction): ?Carbon
    {
        if ($transaction->status === 'Completed' || $transaction->status === 'Cancelled') {
            return null;
        }

        $start = $transaction->parent_started_at ?? $transaction->received_at;
        if (! $start || ! $transaction->currentStep) {
            return null;
        }

        $expectedDays = $transaction->currentStep->expected_days;

        return $this->addBusinessDays(
            Carbon::parse($start),
            $expectedDays
        );
    }

    /**
     * Calculate ETA for overall transaction completion.
     * Sums expected_days for all remaining steps from the current position.
     */
    public function getCompletionEta(Transaction $transaction): ?Carbon
    {
        if ($transaction->status === 'Completed' || $transaction->status === 'Cancelled') {
            return null;
        }

        $currentStepOrder = $transaction->currentStep?->step_order ?? 0;
        $workflow = $transaction->workflow;

        if (! $workflow) {
            return null;
        }

        if ($transaction->parent_started_at && $transaction->currentStep) {
            $remainingDays = $workflow->steps->where('step_order', '>', $currentStepOrder)->sum('expected_days');

            return $this->addBusinessDays($this->getCurrentStepEta($transaction), $remainingDays);
        }

        $remainingSteps = $workflow->steps()
            ->where('step_order', '>=', $currentStepOrder)
            ->get();

        if ($remainingSteps->isEmpty()) {
            return null;
        }

        $startDate = $transaction->received_at
            ? Carbon::parse($transaction->received_at)
            : now();

        $totalDays = $remainingSteps->sum('expected_days');

        if ($transaction->received_at) {
            $daysSpent = $this->businessDaysBetween(
                Carbon::parse($transaction->received_at),
                now()
            );
            $totalDays = max(0, $totalDays - $daysSpent);
        }

        return $this->addBusinessDays(now(), $totalDays);
    }

    /**
     * Calculate delay in business days for current step.
     */
    public function getDelayDays(Transaction $transaction): int
    {
        $eta = $this->getCurrentStepEta($transaction);

        if (! $eta || now()->lte($eta)) {
            return 0;
        }

        return $this->businessDaysBetween($eta, now());
    }

    public function getCurrentSubstepEta(Transaction $transaction): ?Carbon
    {
        if (in_array($transaction->status, ['Completed', 'Cancelled'], true)
            || ! $transaction->parent_started_at || ! $transaction->currentSubstep) {
            return null;
        }
        $days = $transaction->currentStep->substeps
            ->where('step_order', '<=', $transaction->currentSubstep->step_order)->sum('expected_days');

        return $this->addBusinessDays($transaction->parent_started_at, $days);
    }

    public function getSubstepDelayDays(Transaction $transaction): int
    {
        $eta = $this->getCurrentSubstepEta($transaction);

        return $eta && now()->gt($eta) ? $this->businessDaysBetween($eta, now()) : 0;
    }

    public function getActiveDelayDays(Transaction $transaction): int
    {
        return $transaction->current_substep_id ? $this->getSubstepDelayDays($transaction) : $this->getDelayDays($transaction);
    }

    /**
     * Determine if transaction is stagnant.
     * Stagnant when delayed OR no movement for idle threshold days.
     */
    public function isStagnant(Transaction $transaction): bool
    {
        if ($transaction->status === 'Completed' || $transaction->status === 'Cancelled') {
            return false;
        }

        if ($this->getActiveDelayDays($transaction) > 0) {
            return true;
        }

        $lastAction = $transaction->latestAction;
        if (! $lastAction) {
            return false;
        }

        $daysSinceAction = $this->businessDaysBetween(
            Carbon::parse($lastAction->created_at),
            now()
        );

        return $daysSinceAction >= $this->idleThresholdDays;
    }

    /**
     * Get delay severity level.
     */
    public function getDelaySeverity(Transaction $transaction): string
    {
        return $this->delaySeverity($this->getDelayDays($transaction));
    }

    public function getActiveDelaySeverity(Transaction $transaction): string
    {
        return $this->delaySeverity($this->getActiveDelayDays($transaction));
    }

    private function delaySeverity(int $delayDays): string
    {
        return match (true) {
            $delayDays === 0 => 'on_track',
            $delayDays <= 2 => 'warning',
            default => 'overdue',
        };
    }

    /**
     * Get days at current step (business days since received_at).
     */
    public function getDaysAtCurrentStep(Transaction $transaction): int
    {
        if (! $transaction->received_at) {
            return 0;
        }

        if ($transaction->status === 'Completed' || $transaction->status === 'Cancelled') {
            return 0;
        }

        return $this->businessDaysBetween(
            Carbon::parse($transaction->received_at),
            now()
        );
    }

    /**
     * Calculate business days between two dates (excluding weekends).
     */
    public function businessDaysBetween(Carbon $start, Carbon $end): int
    {
        $startDay = $start->copy()->startOfDay();
        $endDay = $end->copy()->startOfDay();

        $totalDays = (int) $startDay->diffInDays($endDay);
        if ($totalDays === 0) {
            return 0;
        }

        $fullWeeks = intdiv($totalDays, 7);
        $remaining = $totalDays % 7;

        $businessDays = $fullWeeks * 5;

        $current = $startDay->copy()->addDays($fullWeeks * 7);
        for ($i = 0; $i < $remaining; $i++) {
            if (! $current->isWeekend()) {
                $businessDays++;
            }
            $current->addDay();
        }

        return $businessDays;
    }

    /**
     * Add business days to a date (skipping weekends).
     */
    public function addBusinessDays(Carbon $date, int $days): Carbon
    {
        $result = $date->copy();

        if ($days === 0) {
            return $result;
        }

        $added = 0;

        while ($added < $days) {
            $result->addDay();
            if (! $result->isWeekend()) {
                $added++;
            }
        }

        return $result;
    }
}
