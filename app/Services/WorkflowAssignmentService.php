<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\TransactionAssigned;
use App\Exceptions\NoActiveWorkflowException;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Workflow;
use Illuminate\Support\Facades\DB;

/**
 * Service for assigning workflows to transactions on creation.
 *
 * Story 3.11 - Workflow Assignment on Transaction Creation
 */
class WorkflowAssignmentService
{
    /**
     * Get the active workflow for a given category.
     *
     * @param  string  $category  PR|PO|VCH
     * @return Workflow|null The active workflow, or null if none exists
     */
    public function getActiveWorkflow(string $category): ?Workflow
    {
        return Workflow::where('category', $category)
            ->where('is_active', true)
            ->withAvailableOffices()
            ->with('steps.office', 'steps.substeps.office')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Check if an active workflow exists for a given category.
     *
     * @param  string  $category  PR|PO|VCH
     */
    public function hasActiveWorkflow(string $category): bool
    {
        return $this->getActiveWorkflow($category) !== null;
    }

    /**
     * Assign the active workflow to a transaction.
     *
     * Sets the workflow, first step, current office/user, and received_at timestamp.
     *
     * @param  Transaction  $transaction  The transaction to assign
     * @param  User  $user  The user creating the transaction
     *
     * @throws NoActiveWorkflowException If no active workflow exists for the category
     */
    public function assignWorkflow(Transaction $transaction, User $user, ?int $workflowId = null): void
    {
        DB::transaction(function () use ($transaction, $user, $workflowId) {
            // Serialize the first assignment against structural edits of the same definition.
            $query = Workflow::where('category', $transaction->category)->where('is_active', true)
                ->withAvailableOffices()->orderByDesc('created_at')->orderByDesc('id')->lockForUpdate();
            if ($workflowId !== null) {
                $query->whereKey($workflowId);
            }
            $workflow = $query->first();
            if (! $workflow) {
                throw new NoActiveWorkflowException("No active workflow found for category: {$transaction->category}");
            }
            $firstStep = $workflow->getFirstStep();
            $firstSubstep = $firstStep?->substeps()->first();
            $transaction->update([
                'workflow_id' => $workflow->id,
                'current_step_id' => $firstStep?->id,
                'current_substep_id' => $firstSubstep?->id,
                'parent_started_at' => $firstSubstep ? now() : null,
                'current_office_id' => $firstStep?->office_id ?? $user->office_id,
                'current_user_id' => $firstStep?->office_id === $user->office_id ? $user->id : null,
                'received_at' => now(),
            ]);
            $transaction->unsetRelations();
            if ($transaction->current_user_id && $transaction->wasChanged('current_user_id')) {
                event(new TransactionAssigned($transaction->id, $transaction->current_user_id));
            }
        });
    }

    /**
     * Get a preview of the workflow for a given category.
     *
     * Returns the workflow name, total steps, expected days, and step details
     * for display on the transaction creation form.
     *
     * @param  string  $category  PR|PO|VCH
     * @return array{workflow_id: int, workflow_name: string, total_steps: int, total_expected_days: int, steps: array}|null
     */
    public function getWorkflowPreview(string $category): ?array
    {
        $workflow = $this->getActiveWorkflow($category);

        if (! $workflow) {
            return null;
        }

        $steps = $workflow->steps()->orderBy('step_order')->with('office', 'substeps.office')->get();

        return [
            'workflow_id' => $workflow->id,
            'workflow_name' => $workflow->name,
            'total_steps' => $steps->count(),
            'total_expected_days' => $steps->sum('expected_days'),
            'steps' => $steps->map(fn ($step) => [
                'step_order' => $step->step_order,
                'office_name' => $step->office?->name ?? 'Unknown',
                'office_abbreviation' => $step->office?->abbreviation ?? 'Unknown',
                'expected_days' => $step->expected_days,
                'is_final_step' => $step->is_final_step,
                'substeps' => $step->substeps,
            ])->toArray(),
        ];
    }
}
