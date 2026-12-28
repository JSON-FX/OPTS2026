<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\WorkflowService;

class UpdateWorkflowRequest extends StoreWorkflowRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        $workflow = $this->route('workflow');
        // Used routes may reference retired offices. Their unchanged metadata remains editable.
        if ($workflow && app(WorkflowService::class)->hasTransactions($workflow)) {
            $rules['steps.*.office_id'] = ['required', 'integer'];
            $rules['steps.*.substeps.*.office_id'] = ['required', 'integer'];
        }

        return $rules;
    }
}
