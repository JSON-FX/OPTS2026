<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkflowSubstep extends Model
{
    protected $fillable = ['workflow_step_id', 'office_id', 'step_order', 'expected_days', 'action_taken_id'];

    protected function casts(): array
    {
        return ['step_order' => 'integer', 'expected_days' => 'integer', 'action_taken_id' => 'integer'];
    }

    public function workflowStep(): BelongsTo
    {
        return $this->belongsTo(WorkflowStep::class);
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    public function actionTaken(): BelongsTo
    {
        return $this->belongsTo(ActionTaken::class);
    }
}
