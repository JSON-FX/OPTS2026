<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreWorkflowRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', 'string', 'in:PR,PO,VCH'],
            'description' => ['nullable', 'string'],
            'is_active' => ['boolean'],
            'steps' => ['required', 'array', 'list', 'min:2'],
            'steps.*' => ['array:office_id,expected_days,action_taken_id,substeps'],
            'steps.*.office_id' => ['required', 'integer', new \App\Rules\ActiveSsoOffice],
            'steps.*.expected_days' => ['required', 'integer', 'min:1'],
            'steps.*.action_taken_id' => ['nullable', 'integer', 'exists:action_taken,id'],
            'steps.*.substeps' => ['sometimes', 'array', 'list'],
            'steps.*.substeps.*' => ['array:office_id,expected_days,action_taken_id'],
            'steps.*.substeps.*.office_id' => ['required', 'integer', new \App\Rules\ActiveSsoOffice],
            'steps.*.substeps.*.expected_days' => ['required', 'integer', 'min:1'],
            'steps.*.substeps.*.action_taken_id' => ['nullable', 'integer', 'exists:action_taken,id'],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'steps.min' => 'A workflow must have at least 2 steps.',
            'steps.*.office_id.required' => 'Each step must have an office selected.',
            'steps.*.office_id.exists' => 'The selected office does not exist.',
            'steps.*.expected_days.required' => 'Each step must have expected days specified.',
            'steps.*.expected_days.min' => 'Expected days must be at least 1.',
        ];
    }

    /**
     * Configure the validator instance.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            foreach ($this->input('steps', []) as $index => $step) {
                $substeps = $step['substeps'] ?? [];
                if ($substeps === []) {
                    continue;
                }
                if (array_sum(array_column($substeps, 'expected_days')) !== (int) $step['expected_days']) {
                    $validator->errors()->add("steps.{$index}.substeps", 'Substep days must total exactly the main step’s expected days.');
                }
                if ((int) $substeps[0]['office_id'] !== (int) $step['office_id']) {
                    $validator->errors()->add("steps.{$index}.substeps.0.office_id", 'The first substep must use the main step’s office.');
                }
            }
        });
    }
}
