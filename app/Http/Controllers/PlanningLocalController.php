<?php

namespace App\Http\Controllers;

use App\Models\FundType;
use App\Models\Particular;
use App\Services\PlanningLocalImport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlanningLocalController extends Controller
{
    public function options(): JsonResponse
    {
        return response()->json([
            'fund_types' => FundType::where('is_active', true)->orderBy('name')->get(['id', 'name', 'abbreviation']),
            'particulars' => Particular::where('is_active', true)->orderBy('description')->get(['id', 'description']),
        ]);
    }

    public function store(Request $request, PlanningLocalImport $imports): JsonResponse
    {
        $rules = [
            'idempotency_key' => ['required', 'uuid'],
            'office_sso_id' => ['required', 'integer', 'min:1'],
            'is_consolidated' => ['sometimes', 'boolean:strict'],
            'purpose' => ['required', 'string', 'max:1000'],
            'project_title' => ['required', 'string', 'max:1000'],
            'fund_type_id' => ['required', 'integer', 'min:1'],
            'particular_id' => ['required', 'integer', 'min:1'],
            'amount_centavos' => ['required', 'integer', 'min:1', 'max:99999999999999'],
            ...$this->itemRules(),
            'source' => ['required', 'array:registration_basis,app_id,app_version,fiscal_year,app_digest,app_entry_id,project_id,ppmp_id,ppmp_version,ppmp_digest,office_name,office_abbreviation,funding,mode,itemized,allocations,purchasing_amendment_ids,purchasing_review_digest'],
            'source.itemized' => ['sometimes', 'boolean'],
            'source.app_id' => ['required', 'integer', 'min:1'],
            'source.app_version' => ['required', 'integer', 'min:1'],
            'source.fiscal_year' => ['required', 'integer', 'between:2000,2100'],
            'source.app_digest' => ['required', 'string', 'max:128'],
            'source.app_entry_id' => ['required', 'integer', 'min:1'],
            'source.project_id' => ['required', 'integer', 'min:1'],
            'source.ppmp_id' => ['required', 'integer', 'min:1'],
            'source.ppmp_version' => ['required', 'integer', 'min:1'],
            'source.ppmp_digest' => ['required', 'string', 'max:128'],
            'source.office_name' => ['required', 'string', 'max:255'],
            'source.office_abbreviation' => ['required', 'string', 'max:100'],
            'source.funding' => ['nullable', 'string', 'max:1000'],
            'source.mode' => ['nullable', 'string', 'max:255'],
        ];
        $consolidated = $request->input('is_consolidated') === true;
        $rules['source.allocations'] = $consolidated ? ['required', 'array', 'min:1', 'max:100'] : ['sometimes', 'required', 'array', 'min:1', 'max:100'];
        $fields = 'app_id,app_version,fiscal_year,app_digest,app_entry_id,project_id,ppmp_id,ppmp_version,ppmp_digest,office_name,office_abbreviation,funding,mode,itemized,project_title,amount_centavos';
        $rules['source.allocations.*'] = ['required', 'array:'.$fields.($consolidated ? ',office_sso_id,fund_source' : '')];
        foreach ($rules as $field => $validation) {
            if (str_starts_with($field, 'source.') && ! str_starts_with($field, 'source.allocations')) {
                $rules['source.allocations.*.'.substr($field, 7)] = $validation;
            }
        }
        $rules['source.allocations.*.project_title'] = ['required', 'string', 'max:1000'];
        $rules['source.allocations.*.amount_centavos'] = ['required', 'integer', 'min:1', 'max:99999999999999'];
        if ($consolidated) {
            $rules['source.allocations.*.office_sso_id'] = ['required', 'integer', 'min:1'];
            $rules['source.allocations.*.fund_source'] = ['required', 'string', 'max:255'];
        }
        $rules['source.purchasing_amendment_ids'] = ['required_with:source.purchasing_review_digest', 'array', 'min:1', 'max:100'];
        $rules['source.purchasing_amendment_ids.*'] = ['required', 'integer', 'min:1', 'distinct'];
        $rules['source.purchasing_review_digest'] = ['required_with:source.purchasing_amendment_ids', 'string', 'regex:/^[a-f0-9]{64}$/D'];
        $rules['registration_basis'] = ['required_with:source.registration_basis,pr_digest', 'in:indicative_epa'];
        $rules['source.registration_basis'] = ['required_with:registration_basis', 'in:indicative_epa'];
        $rules['pr_digest'] = ['required_with:registration_basis', ...$this->digestRules()];
        $payload = $request->validate($rules);

        $result = $imports->create($payload);

        return response()->json($result['receipt'], $result['created'] ? 201 : 200);
    }

    private function itemRules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*' => ['required', 'array:description,unit,quantity,unit_cost_centavos,total_centavos,source_item_key,source_app_entry_id'],
            'items.*.source_app_entry_id' => ['required_with:source.allocations', 'integer', 'min:1'],
            'items.*.source_item_key' => ['sometimes', 'nullable', 'uuid'],
            'items.*.description' => ['required', 'string', 'max:2000'],
            'items.*.unit' => ['required', 'string', 'max:50'],
            'items.*.quantity' => ['required', 'string', 'regex:/^(?:0|[1-9]\d{0,5})(?:\.\d{1,3})?$/D'],
            'items.*.unit_cost_centavos' => ['required', 'integer', 'min:1', 'max:999999999'],
            'items.*.total_centavos' => ['required', 'integer', 'min:1', 'max:99999999999999'],
        ];
    }

    private function digestRules(): array
    {
        return ['string', 'regex:/^[a-f0-9]{64}$/D'];
    }

    private function finalAppRules(): array
    {
        return [
            'revision' => ['required', 'integer', 'min:0'],
            'pr_digest' => ['required', ...$this->digestRules()],
            'final_app_id' => ['required', 'integer', 'min:1'],
            'final_app_version' => ['required', 'integer', 'min:1'],
            'final_app_digest' => ['required', ...$this->digestRules()],
        ];
    }

    public function reconcile(Request $request, string $key, PlanningLocalImport $imports): JsonResponse
    {
        $payload = $request->validate([
            ...$this->finalAppRules(),
            'revision' => ['required', 'integer', 'min:1'],
            'previous_pr_digest' => ['required', ...$this->digestRules()],
            'purchasing_review_digest' => ['sometimes', 'required', 'same:pr_digest', ...$this->digestRules()],
            'twg_review_digest' => ['required', 'same:pr_digest', ...$this->digestRules()],
            'amount_centavos' => ['required', 'integer', 'min:1', 'max:99999999999999'],
            ...$this->itemRules(),
            'items.*.source_item_key' => ['required', 'uuid'],
            'items.*.source_app_entry_id' => ['required', 'integer', 'min:1'],
        ]);

        return response()->json($imports->recordEpaEvent($key, 'reconcile', $payload));
    }

    public function release(Request $request, string $key, PlanningLocalImport $imports): JsonResponse
    {
        $payload = $request->validate([
            ...$this->finalAppRules(),
            'funding_reference' => ['required', 'string', 'max:1000'],
            'funding_effective_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Manila')->toDateString()],
            'reconciliation_digest' => ['required', ...$this->digestRules()],
            'authorized_by' => ['required', 'string', 'max:255'],
            'bac_disposition' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        return response()->json($imports->recordEpaEvent($key, 'release', $payload));
    }

    public function show(string $key, PlanningLocalImport $imports): JsonResponse
    {
        return response()->json($imports->find($key));
    }
}
