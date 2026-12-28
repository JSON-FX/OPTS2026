<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Office;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;

class TimelineService
{
    public function __construct(
        protected EtaCalculationService $etaService
    ) {}

    /**
     * Build timeline data for a transaction.
     *
     * @return array{steps: list<array>, progress_percentage: int, total_steps: int, completed_steps: int, is_out_of_workflow: bool}
     */
    public function getTimeline(Transaction $transaction): array
    {
        $workflow = $transaction->workflow;
        if (! $workflow) {
            return $this->getEmptyTimeline();
        }

        $steps = $workflow->steps()->ordered()->with('office', 'substeps.office')->get();
        if ($steps->contains(fn ($step) => $step->substeps->isNotEmpty())) {
            return $this->getNestedTimeline($transaction, $steps);
        }
        $currentStepOrder = $transaction->currentStep?->step_order ?? 0;

        // Get receive actions keyed by workflow_step_id for completed step data
        $receiveActions = $transaction->actions()
            ->whereIn('action_type', ['receive', 'endorse', 'complete'])
            ->with(['fromUser:id,name', 'toUser:id,name', 'toOffice:id,name'])
            ->orderBy('created_at')
            ->get();

        $timelineSteps = [];
        $completedCount = 0;
        $isCompleted = $transaction->status === 'Completed';

        // For upcoming steps, calculate running ETA from current step ETA
        $runningEta = $transaction->eta_current_step
            ? Carbon::parse($transaction->eta_current_step)
            : now();

        foreach ($steps as $step) {
            if ($isCompleted) {
                // All steps are completed for a completed transaction
                $action = $receiveActions->where('workflow_step_id', $step->id)->first();
                $timelineSteps[] = [
                    'step_order' => $step->step_order,
                    'office' => $step->office,
                    'expected_days' => $step->expected_days,
                    'is_final_step' => $step->is_final_step,
                    'status' => 'completed',
                    'completed_at' => $action?->created_at?->toDateTimeString(),
                    'completed_by' => $action?->fromUser,
                    'actual_days' => null,
                ];
                $completedCount++;
            } elseif ($step->step_order < $currentStepOrder) {
                // Completed step
                $action = $receiveActions->where('workflow_step_id', $step->id)->first();

                // Calculate actual days spent at this step
                $actualDays = $this->calculateActualDays($step->id, $receiveActions);

                $timelineSteps[] = [
                    'step_order' => $step->step_order,
                    'office' => $step->office,
                    'expected_days' => $step->expected_days,
                    'is_final_step' => $step->is_final_step,
                    'status' => 'completed',
                    'completed_at' => $action?->created_at?->toDateTimeString(),
                    'completed_by' => $action?->fromUser,
                    'actual_days' => $actualDays,
                ];
                $completedCount++;
            } elseif ($step->step_order === $currentStepOrder) {
                // Current step
                $currentUser = $transaction->current_user_id
                    ? User::select(['id', 'name'])->find($transaction->current_user_id)
                    : null;

                $timelineSteps[] = [
                    'step_order' => $step->step_order,
                    'office' => $step->office,
                    'expected_days' => $step->expected_days,
                    'is_final_step' => $step->is_final_step,
                    'status' => 'current',
                    'current_holder' => $currentUser,
                    'awaiting_office' => $transaction->received_at === null
                        && $transaction->current_office_id !== $step->office_id
                        ? Office::select(['id', 'name'])->find($transaction->current_office_id)
                        : null,
                    'days_at_step' => $transaction->days_at_current_step,
                    'eta' => $transaction->eta_current_step,
                    'is_overdue' => $transaction->delay_days > 0,
                ];
            } else {
                // Upcoming step
                $runningEta = $this->etaService->addBusinessDays($runningEta, $step->expected_days);
                $timelineSteps[] = [
                    'step_order' => $step->step_order,
                    'office' => $step->office,
                    'expected_days' => $step->expected_days,
                    'is_final_step' => $step->is_final_step,
                    'status' => 'upcoming',
                    'estimated_arrival' => $runningEta->toDateString(),
                ];
            }
        }

        $totalSteps = $steps->count();

        return [
            'steps' => $timelineSteps,
            'progress_percentage' => $totalSteps > 0
                ? (int) round(($completedCount / $totalSteps) * 100)
                : 0,
            'total_steps' => $totalSteps,
            'completed_steps' => $completedCount,
            'is_out_of_workflow' => $transaction->actions()
                ->where('is_out_of_workflow', true)
                ->exists(),
        ];
    }

    /**
     * Get action history for a transaction.
     *
     * @return list<array>
     */
    public function getActionHistory(Transaction $transaction): array
    {
        return $transaction->actions()
            ->with([
                'fromUser:id,name',
                'toUser:id,name',
                'fromOffice:id,name,abbreviation',
                'toOffice:id,name,abbreviation',
                'actionTaken:id,description',
                'workflowStep:id,step_order',
                'workflowSubstep:id,step_order',
            ])
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(fn ($action) => [
                'id' => $action->id,
                'action_type' => $action->action_type,
                'from_user' => $action->fromUser ? ['id' => $action->fromUser->id, 'name' => $action->fromUser->name] : null,
                'to_user' => $action->toUser ? ['id' => $action->toUser->id, 'name' => $action->toUser->name] : null,
                'from_office' => $action->fromOffice ? ['id' => $action->fromOffice->id, 'name' => $action->fromOffice->name, 'abbreviation' => $action->fromOffice->abbreviation] : null,
                'to_office' => $action->toOffice ? ['id' => $action->toOffice->id, 'name' => $action->toOffice->name, 'abbreviation' => $action->toOffice->abbreviation] : null,
                'action_taken' => $action->actionTaken?->description,
                'notes' => $action->notes,
                'reason' => $action->reason,
                'is_out_of_workflow' => $action->is_out_of_workflow,
                'workflow_step_order' => $action->workflowStep?->step_order,
                'workflow_substep_order' => $action->workflowSubstep?->step_order,
                'created_at' => $action->created_at->toISOString(),
            ])
            ->all();
    }

    /** Replay source-cursor handoff pairs; office names cannot identify repeated visits. */
    private function getNestedTimeline(Transaction $transaction, $steps): array
    {
        $leaves = $steps->flatMap(fn ($step) => $step->substeps->isEmpty() ? [$step] : $step->substeps->all())->values();
        $key = fn ($leaf) => ($leaf instanceof \App\Models\WorkflowSubstep ? 'child:' : 'step:').$leaf->id;
        $actionKey = fn ($action) => $action->workflow_substep_id ? 'child:'.$action->workflow_substep_id : 'step:'.$action->workflow_step_id;
        $actions = $transaction->actions()->with('fromUser:id,name')->orderBy('id')->get();
        $entered = [$key($leaves->first()) => $actions->first()?->parent_started_at ?? $transaction->created_at];
        $completed = [];
        $pending = null;
        foreach ($actions as $action) {
            $source = $actionKey($action);
            if ($action->action_type === 'endorse') {
                $pending = $action;
            } elseif ($action->action_type === 'receive' && $pending
                && ! $pending->is_out_of_workflow && $source === $actionKey($pending)
                && $action->to_office_id === $pending->to_office_id) {
                $position = $leaves->search(fn ($leaf) => $key($leaf) === $source);
                if ($position !== false && $leaves->get($position + 1)?->office_id === $action->to_office_id) {
                    $completed[$source] = $action;
                    $entered[$key($leaves[$position + 1])] = $action->created_at;
                }
                $pending = null;
            } elseif ($action->action_type === 'complete') {
                $completed[$source] = $action;
            }
        }

        $currentKey = $transaction->current_substep_id ? 'child:'.$transaction->current_substep_id : 'step:'.$transaction->current_step_id;
        $currentOrder = $transaction->currentStep?->step_order ?? 0;
        $active = ! in_array($transaction->status, ['Completed', 'Cancelled'], true);
        $runningStart = $this->etaService->getCurrentStepEta($transaction) ?? now();
        $timeline = [];
        foreach ($steps as $step) {
            $children = $step->substeps;
            $firstLeaf = $children->first() ?? $step;
            $start = $entered[$key($firstLeaf)] ?? null;
            $snapshot = $actions->first(fn ($action) => $action->workflow_step_id === $step->id && $action->parent_started_at);
            $start = $snapshot?->parent_started_at ?? $start;
            if ($step->id === $transaction->current_step_id) {
                $start = $transaction->parent_started_at ?? $start;
            } elseif ($step->step_order > $currentOrder) {
                $start = $runningStart;
            }
            $parentDue = $start ? $this->etaService->addBusinessDays(Carbon::parse($start), $step->expected_days) : null;
            if ($step->step_order >= $currentOrder) {
                $runningStart = $parentDue ?? $runningStart;
            }
            $cumulative = 0;
            $childRows = [];
            foreach ($children as $child) {
                $cumulative += $child->expected_days;
                $childKey = $key($child);
                $finish = $completed[$childKey] ?? null;
                $due = $start ? $this->etaService->addBusinessDays(Carbon::parse($start), $cumulative) : null;
                $childRows[] = [
                    'id' => $child->id, 'step_order' => $child->step_order, 'office' => $child->office,
                    'expected_days' => $child->expected_days,
                    'status' => $finish ? 'completed' : ($childKey === $currentKey ? 'current' : 'upcoming'),
                    'eta' => $due?->toDateString(), 'completed_at' => $finish?->created_at?->toISOString(),
                    'actual_days' => $finish && isset($entered[$childKey]) ? $this->etaService->businessDaysBetween(Carbon::parse($entered[$childKey]), $finish->created_at) : null,
                    'is_overdue' => $active && ! $finish && $childKey === $currentKey && $due && now()->gt($due),
                ];
            }
            $lastLeaf = $children->last() ?? $step;
            $finish = $completed[$key($lastLeaf)] ?? null;
            $current = $step->id === $transaction->current_step_id && ! $finish;
            $timeline[] = [
                'id' => $step->id, 'step_order' => $step->step_order, 'office' => $step->office,
                'expected_days' => $step->expected_days, 'is_final_step' => $step->is_final_step,
                'status' => $finish ? 'completed' : ($current ? 'current' : 'upcoming'),
                'completed_at' => $finish?->created_at?->toISOString(), 'completed_by' => $finish?->fromUser,
                'actual_days' => $finish && $start ? $this->etaService->businessDaysBetween(Carbon::parse($start), $finish->created_at) : null,
                'eta' => $parentDue?->toDateString(), 'estimated_arrival' => $parentDue?->toDateString(),
                'current_holder' => $current ? $transaction->currentUser : null,
                'awaiting_office' => $current && ! $transaction->received_at ? $transaction->currentOffice : null,
                'days_at_step' => $current && $start ? $this->etaService->businessDaysBetween(Carbon::parse($start), now()) : 0,
                'is_overdue' => $active && $current && $parentDue && now()->gt($parentDue),
                'substeps' => $childRows, 'completed_substeps' => collect($childRows)->where('status', 'completed')->count(),
            ];
        }
        $completedCount = collect($timeline)->where('status', 'completed')->count();

        return [
            'steps' => $timeline, 'total_steps' => $steps->count(), 'completed_steps' => $completedCount,
            'progress_percentage' => (int) round($completedCount / $steps->count() * 100),
            'is_out_of_workflow' => $actions->contains('is_out_of_workflow', true),
        ];
    }

    /**
     * Calculate actual business days spent at a step using action timestamps.
     */
    private function calculateActualDays(int $stepId, $actions): ?int
    {
        // Find the receive action for this step (when it arrived)
        $receiveAction = $actions->where('workflow_step_id', $stepId)
            ->whereIn('action_type', ['receive', 'endorse'])
            ->sortBy('created_at')
            ->first();

        if (! $receiveAction) {
            return null;
        }

        // Find the next action after this (endorse from this step = departure)
        $departureAction = $actions
            ->where('created_at', '>', $receiveAction->created_at)
            ->sortBy('created_at')
            ->first();

        if (! $departureAction) {
            return null;
        }

        return $this->etaService->businessDaysBetween(
            Carbon::parse($receiveAction->created_at),
            Carbon::parse($departureAction->created_at)
        );
    }

    /**
     * @return array{steps: list<never>, progress_percentage: int, total_steps: int, completed_steps: int, is_out_of_workflow: bool}
     */
    private function getEmptyTimeline(): array
    {
        return [
            'steps' => [],
            'progress_percentage' => 0,
            'total_steps' => 0,
            'completed_steps' => 0,
            'is_out_of_workflow' => false,
        ];
    }
}
