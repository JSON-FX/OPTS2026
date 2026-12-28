<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\SsoRole;
use App\Models\Office;
use App\Models\PurchaseRequest;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class PlanningPurchaseRequestDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_pr_shows_only_its_saved_planning_items_and_provenance(): void
    {
        config(['planning_local.enabled' => true]);
        $user = User::factory()->create(['office_id' => Office::factory()->create()->id]);
        $user->setCurrentSsoRole(SsoRole::Guest);
        $transaction = Transaction::factory()->create(['category' => 'PR']);
        $pr = PurchaseRequest::factory()->create(['transaction_id' => $transaction->id]);
        $item = ['description' => "E2E A4 bond paper\n70 GSM; A4; 500 sheets per ream", 'unit' => 'ream', 'quantity' => '40.000', 'unit_cost_centavos' => 22000, 'total_centavos' => 880000];
        DB::table('planning_local_receipts')->insert([
            'idempotency_key' => Str::uuid()->toString(), 'payload_hash' => str_repeat('a', 64),
            'procurement_id' => $transaction->procurement_id, 'transaction_id' => $transaction->id, 'purchase_request_id' => $pr->id,
            'source_snapshot' => json_encode(['verified_office' => ['private' => 'internal'], 'request' => [
                'source' => ['app_id' => 16, 'app_version' => 2, 'ppmp_id' => 86, 'ppmp_version' => 1, 'project_id' => 202, 'funding' => 'General Fund', 'app_digest' => 'private-digest', 'purchasing_amendment_ids' => [12], 'purchasing_review_digest' => str_repeat('c', 64)],
                'items' => [$item + ['source_item_key' => Str::uuid()->toString()]], 'amount_centavos' => 880000,
                'idempotency_key' => 'private-key',
            ]]),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($user)->get(route('purchase-requests.show', $pr))->assertOk()->assertInertia(fn ($page) => $page
            ->component('PurchaseRequests/Show')
            ->where('canEdit', false)
            ->where('planningSource.source.app_id', 16)
            ->where('planningSource.source.app_version', 2)
            ->where('planningSource.source.ppmp_id', 86)
            ->where('planningSource.source.ppmp_version', 1)
            ->where('planningSource.source.project_id', 202)
            ->where('planningSource.source.purchasing_amendment_ids', [12])
            ->where('planningSource.items', [$item])
            ->where('planningSource.amount_centavos', 880000)
            ->missing('planningSource.source.app_digest')
            ->missing('planningSource.source.purchasing_review_digest')
            ->missing('planningSource.idempotency_key')
            ->missing('planningSource.verified_office')
        );

        $saved = json_decode(DB::table('planning_local_receipts')->value('source_snapshot'), true);
        $saved['request']['is_consolidated'] = true;
        $saved['request']['source']['office_abbreviation'] = 'MMO';
        $saved['request']['source']['allocations'] = [
            ['app_entry_id' => 21, 'project_id' => 202, 'ppmp_id' => 86, 'ppmp_version' => 1, 'project_title' => 'First source', 'office_abbreviation' => 'MEO', 'amount_centavos' => 440000, 'app_digest' => 'private-digest'],
            ['app_entry_id' => 22, 'project_id' => 203, 'ppmp_id' => 87, 'ppmp_version' => 2, 'project_title' => 'Second source', 'office_abbreviation' => 'MBO', 'amount_centavos' => 440000, 'app_digest' => 'private-digest'],
        ];
        $saved['request']['items'][0]['source_app_entry_id'] = 22;
        DB::table('planning_local_receipts')->update(['source_snapshot' => json_encode($saved)]);
        $this->actingAs($user)->get(route('purchase-requests.show', $pr))->assertOk()->assertInertia(fn ($page) => $page
            ->has('planningSource.source.allocations', 2)
            ->where('planningSource.is_consolidated', true)
            ->where('planningSource.source.office_abbreviation', 'MMO')
            ->where('planningSource.source.allocations.1.office_abbreviation', 'MBO')
            ->where('planningSource.source.allocations.1.project_title', 'Second source')
            ->where('planningSource.items.0.source_app_entry_id', 22)
            ->missing('planningSource.source.allocations.1.app_digest')
        );

        config(['planning_local.enabled' => false]);
        $this->actingAs($user)->get(route('purchase-requests.show', $pr))->assertOk()
            ->assertInertia(fn ($page) => $page->where('planningSource', null));

        config(['planning_local.enabled' => true]);
        $other = PurchaseRequest::factory()->create(['transaction_id' => Transaction::factory()->create(['category' => 'PR'])->id]);
        $this->actingAs($user)->get(route('purchase-requests.show', $other))->assertOk()
            ->assertInertia(fn ($page) => $page->where('planningSource', null));
    }

    public function test_pr_page_works_when_optional_receipts_table_is_absent(): void
    {
        config(['planning_local.enabled' => true]);
        Schema::drop('planning_local_receipts');
        $user = User::factory()->create(['office_id' => Office::factory()->create()->id]);
        $user->setCurrentSsoRole(SsoRole::Guest);
        $pr = PurchaseRequest::factory()->create(['transaction_id' => Transaction::factory()->create(['category' => 'PR'])->id]);

        $this->actingAs($user)->get(route('purchase-requests.show', $pr))->assertOk()
            ->assertInertia(fn ($page) => $page->where('planningSource', null));
    }

    public function test_unauthenticated_user_cannot_read_planning_items(): void
    {
        $pr = PurchaseRequest::factory()->create(['transaction_id' => Transaction::factory()->create(['category' => 'PR'])->id]);
        $this->get(route('purchase-requests.show', $pr))->assertRedirect(route('login'));
    }
}
