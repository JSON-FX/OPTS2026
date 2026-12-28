<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Office;
use App\Models\WorkflowStep;
use App\Models\WorkflowSubstep;
use Illuminate\Support\Carbon;

/** One office's responsibility for a dated target within a main step. */
final readonly class WorkflowDeadline
{
    public function __construct(
        public WorkflowStep $step,
        public ?WorkflowSubstep $substep,
        public Office $office,
        public Carbon $due,
        public bool $overall = false,
    ) {}

    public function kind(): string
    {
        if ($this->overall) {
            return $this->substep ? 'combined' : 'overall';
        }

        return $this->substep ? 'substep' : 'step';
    }

    public function label(): string
    {
        if ($this->substep) {
            $number = $this->step->step_order.'.'.$this->substep->step_order;

            return 'Substep '.$number.($this->overall ? ' and overall deadline' : '');
        }

        return $this->overall ? 'Overall deadline' : 'Workflow step';
    }

    /** A main deadline survives changes of substep, including a return to the main office. */
    public function key(): string
    {
        return implode(':', [$this->step->id, $this->overall ? 0 : ($this->substep?->id ?? 0), $this->due->timestamp]);
    }

    public function matches(array $data): bool
    {
        if ($this->step->id !== ($data['step_id'] ?? null)
            || $this->office->id !== ($data['office_id'] ?? null)
            || $this->due->toISOString() !== ($data['due_at'] ?? null)) {
            return false;
        }

        if (in_array($data['deadline_kind'] ?? null, ['overall', 'combined'], true)) {
            return $this->overall;
        }

        return $this->substep?->id === ($data['substep_id'] ?? null);
    }
}
