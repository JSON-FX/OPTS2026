<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Transaction;
use App\Models\Workflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WorkflowService
{
    /**
     * Create a workflow with its steps atomically.
     *
     * @param  array<string, mixed>  $workflowData
     * @param  array<int, array{office_id: int, expected_days: int}>  $stepsData
     */
    public function createWithSteps(array $workflowData, array $stepsData): Workflow
    {
        return DB::transaction(function () use ($workflowData, $stepsData) {
            $workflow = Workflow::create($workflowData);

            $stepCount = count($stepsData);
            foreach ($stepsData as $index => $stepData) {
                $step = $workflow->steps()->create([
                    'office_id' => $stepData['office_id'],
                    'expected_days' => $stepData['expected_days'],
                    'step_order' => $index + 1,
                    'is_final_step' => $index === $stepCount - 1,
                    'action_taken_id' => $stepData['action_taken_id'] ?? null,
                ]);
                $this->saveSubsteps($step, $stepData['substeps'] ?? []);
            }

            return $workflow->load('steps.office', 'steps.substeps.office');
        });
    }

    /**
     * Update a workflow with its steps atomically using positional sync.
     *
     * Matches incoming steps to existing steps by step_order (position)
     * to preserve step IDs where possible, keeping FK references
     * (transactions.current_step_id, transaction_actions.workflow_step_id) intact.
     *
     * @param  array<string, mixed>  $workflowData
     * @param  array<int, array{office_id: int, expected_days: int, action_taken_id?: int|null}>  $stepsData
     */
    public function updateWithSteps(Workflow $workflow, array $workflowData, array $stepsData): Workflow
    {
        return DB::transaction(function () use ($workflow, $workflowData, $stepsData) {
            $workflow = Workflow::whereKey($workflow->id)->lockForUpdate()->firstOrFail();
            if ($this->hasTransactions($workflow)) {
                if (($workflowData['category'] ?? $workflow->category) !== $workflow->category) {
                    throw ValidationException::withMessages(['category' => 'Create a new workflow to change a route already used by documents.']);
                }
                $existing = $workflow->steps()->with('substeps')->get()->map(fn ($step) => [
                    'office_id' => $step->office_id,
                    'expected_days' => $step->expected_days,
                    'action_taken_id' => $step->action_taken_id,
                    'substeps' => $step->substeps->toArray(),
                ])->all();
                if ($this->routeSignature($existing) !== $this->routeSignature($stepsData)) {
                    throw ValidationException::withMessages(['steps' => 'Create a new workflow to change a route already used by documents.']);
                }
                $workflow->update($workflowData);

                return $workflow->load('steps.office', 'steps.substeps.office');
            }
            $workflow->update($workflowData);

            $stepCount = count($stepsData);
            $usedExistingIds = [];

            // Temporarily offset all step_order values to avoid
            // UNIQUE(workflow_id, step_order) violations during reordering.
            $workflow->steps()->update(['step_order' => DB::raw('step_order + 10000')]);

            // Load existing steps AFTER offset, keyed by original position.
            // Subtract 10000 to get the original step_order for matching.
            $existingSteps = $workflow->steps()->orderBy('step_order')->get()
                ->keyBy(fn ($step) => $step->step_order - 10000);

            // Update existing steps (by position) and create new ones
            foreach ($stepsData as $index => $stepData) {
                $position = $index + 1;
                $existing = $existingSteps->get($position);

                if ($existing) {
                    // Update in place — preserves the step ID and all FK references
                    $existing->update([
                        'office_id' => $stepData['office_id'],
                        'step_order' => $position,
                        'expected_days' => $stepData['expected_days'],
                        'is_final_step' => $index === $stepCount - 1,
                        'action_taken_id' => $stepData['action_taken_id'] ?? null,
                    ]);
                    $this->saveSubsteps($existing, $stepData['substeps'] ?? []);
                    $usedExistingIds[] = $existing->id;
                } else {
                    // New step (workflow grew)
                    $newStep = $workflow->steps()->create([
                        'office_id' => $stepData['office_id'],
                        'expected_days' => $stepData['expected_days'],
                        'step_order' => $position,
                        'is_final_step' => $index === $stepCount - 1,
                        'action_taken_id' => $stepData['action_taken_id'] ?? null,
                    ]);
                    $this->saveSubsteps($newStep, $stepData['substeps'] ?? []);
                }
            }

            // Remove excess steps (workflow shrank)
            $stepsToRemove = $existingSteps->filter(
                fn ($step) => ! in_array($step->id, $usedExistingIds)
            );

            foreach ($stepsToRemove as $step) {
                $step->delete();
            }

            return $workflow->load('steps.office', 'steps.substeps.office');
        });
    }

    private function saveSubsteps(\App\Models\WorkflowStep $step, array $substeps): void
    {
        $step->substeps()->delete();
        foreach ($substeps as $index => $substep) {
            $step->substeps()->create([
                'office_id' => $substep['office_id'],
                'expected_days' => $substep['expected_days'],
                'action_taken_id' => $substep['action_taken_id'] ?? null,
                'step_order' => $index + 1,
            ]);
        }
    }

    private function routeSignature(array $steps): array
    {
        return array_map(fn ($step) => [
            (int) $step['office_id'], (int) $step['expected_days'],
            isset($step['action_taken_id']) ? (int) $step['action_taken_id'] : null,
            $this->routeSignature($step['substeps'] ?? []),
        ], $steps);
    }

    public function hasTransactions(Workflow $workflow): bool
    {
        return Transaction::withTrashed()->where('workflow_id', $workflow->id)->exists();
    }

    /**
     * Check if a workflow can be deactivated.
     * Returns false if this is the only active workflow for its category.
     */
    public function canDeactivate(Workflow $workflow): bool
    {
        if (! $workflow->is_active) {
            return true; // Already inactive
        }

        $activeCount = Workflow::where('category', $workflow->category)
            ->where('is_active', true)
            ->where('id', '!=', $workflow->id)
            ->count();

        return $activeCount > 0;
    }

    /**
     * Check if a workflow can be deleted (hard delete).
     * Returns false if any transactions reference this workflow.
     */
    public function canDelete(Workflow $workflow): bool
    {
        return ! $this->hasTransactions($workflow);
    }

    /**
     * Check if a workflow has active (non-completed) transactions.
     */
    public function hasActiveTransactions(Workflow $workflow): bool
    {
        return Transaction::where('workflow_id', $workflow->id)
            ->whereNotIn('status', ['Completed', 'Cancelled'])
            ->exists();
    }
}
