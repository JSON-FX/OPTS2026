<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\SsoRole;
use App\Models\ActionTaken;
use App\Models\Office;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Workflow;
use App\Services\DashboardService;
use App\Services\EndorsementService;
use App\Services\EtaCalculationService;
use App\Services\TimelineService;
use App\Services\WorkflowAssignmentService;
use App\Services\WorkflowService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WorkflowSubworkflowTest extends TestCase
{
    use RefreshDatabase;

    private function setupRoute(string $category = 'PR'): array
    {
        $this->travelTo(Carbon::parse('2026-10-19 09:00:00'));
        $offices = Office::factory()->count(4)->create();
        $users = $offices->map(function ($office) {
            $user = User::factory()->create(['office_id' => $office->id]);
            $user->setCurrentSsoRole(SsoRole::Standard);

            return $user;
        });
        $steps = [
            ['office_id' => $offices[0]->id, 'expected_days' => 5, 'substeps' => [
                ['office_id' => $offices[0]->id, 'expected_days' => 2],
                ['office_id' => $offices[1]->id, 'expected_days' => 3],
            ]],
            ['office_id' => $offices[2]->id, 'expected_days' => 3, 'substeps' => [
                ['office_id' => $offices[2]->id, 'expected_days' => 1],
                ['office_id' => $offices[3]->id, 'expected_days' => 2],
            ]],
        ];
        $workflow = app(WorkflowService::class)->createWithSteps(['name' => 'Nested '.$category, 'category' => $category, 'is_active' => true], $steps);
        $tx = Transaction::factory()->create(['category' => $category]);
        app(WorkflowAssignmentService::class)->assignWorkflow($tx, $users[0], $workflow->id);
        $action = ActionTaken::factory()->create();

        return compact('workflow', 'tx', 'offices', 'users', 'steps', 'action');
    }

    private function handoff(array $s, int $from, int $to): void
    {
        $service = app(EndorsementService::class);
        $service->endorse($s['tx'], $s['users'][$from], $s['action']->id, $s['offices'][$to]->id, $s['tx']->reference_number);
        $service->receive($s['tx'], $s['users'][$to], $s['tx']->reference_number);
    }

    public static function categories(): array
    {
        return [['PR'], ['PO'], ['VCH']];
    }

    #[DataProvider('categories')]
    public function test_nested_route_advances_only_on_receipt_and_completes_at_final_child(string $category): void
    {
        $s = $this->setupRoute($category);
        $service = app(EndorsementService::class);
        $parent = $s['workflow']->steps[0];
        $firstChild = $parent->substeps[0];
        $this->assertSame($firstChild->id, $s['tx']->current_substep_id);
        $service->endorse($s['tx'], $s['users'][0], $s['action']->id, $s['offices'][1]->id, $s['tx']->reference_number);
        $this->assertSame($firstChild->id, $s['tx']->current_substep_id);
        $this->assertFalse($s['tx']->actions()->latest('id')->first()->is_out_of_workflow);
        $service->receive($s['tx'], $s['users'][1], $s['tx']->reference_number);
        $this->assertSame($parent->id, $s['tx']->current_step_id);
        $this->assertSame($parent->substeps[1]->id, $s['tx']->current_substep_id);
        $this->handoff($s, 1, 2);
        $this->assertFalse($service->canComplete($s['tx'], $s['users'][2]));
        $this->assertTrue($service->canEndorse($s['tx'], $s['users'][2]));
        $this->handoff($s, 2, 3);
        $this->assertTrue($service->canComplete($s['tx'], $s['users'][3]));
        $this->assertFalse($service->canEndorse($s['tx'], $s['users'][3]));
        $service->complete($s['tx'], $s['users'][3], $s['action']->id);
        $timeline = app(TimelineService::class)->getTimeline($s['tx']);
        $this->assertSame(2, $timeline['completed_steps']);
        $this->assertSame(['completed', 'completed'], array_column($timeline['steps'][0]['substeps'], 'status'));
        $this->assertSame(8, array_sum(array_column($timeline['steps'], 'expected_days')));
        $this->assertNotNull($s['tx']->actions()->first()->parent_started_at);
        $this->assertSame($firstChild->id, $s['tx']->actions()->where('action_type', 'receive')->first()->workflow_substep_id);
    }

    public function test_late_receipt_keeps_fixed_cumulative_deadlines_and_parent_eta(): void
    {
        $s = $this->setupRoute();
        $eta = app(EtaCalculationService::class);
        $this->assertSame('2026-10-21', $s['tx']->eta_current_substep);
        $this->assertSame('2026-10-26', $s['tx']->eta_current_step);
        $this->assertSame('2026-10-29', $s['tx']->eta_completion);
        $this->travelTo(Carbon::parse('2026-10-23 09:00:00'));
        app(EndorsementService::class)->endorse($s['tx'], $s['users'][0], $s['action']->id, $s['offices'][1]->id, $s['tx']->reference_number);
        $this->assertNull($s['tx']->received_at);
        $this->assertSame(2, $eta->getActiveDelayDays($s['tx']));
        $this->assertSame('2026-10-26', $s['tx']->eta_current_step);
        app(EndorsementService::class)->receive($s['tx'], $s['users'][1], $s['tx']->reference_number);
        $this->assertSame('2026-10-26', $s['tx']->eta_current_substep);
        $this->assertSame('2026-10-19', $s['tx']->parent_started_at->toDateString());
        $this->assertSame('2026-10-29', $s['tx']->eta_completion);
        $s['tx']->update(['status' => 'On Hold']);
        $this->travelTo(Carbon::parse('2026-10-27 09:00:00'));
        $this->assertSame(1, $eta->getActiveDelayDays($s['tx']));
        $this->assertSame('2026-10-26', $s['tx']->eta_current_substep);
    }

    public function test_deviations_cannot_skip_children_and_return_restores_custody(): void
    {
        $s = $this->setupRoute();
        $firstChild = $s['tx']->current_substep_id;
        $this->handoff($s, 0, 2);
        $this->assertSame($firstChild, $s['tx']->current_substep_id);
        $this->handoff($s, 2, 0);
        $this->assertSame($firstChild, $s['tx']->current_substep_id);
        $this->handoff($s, 0, 1);
        $this->assertNotSame($firstChild, $s['tx']->current_substep_id);
        $this->assertSame('2026-10-19', $s['tx']->parent_started_at->toDateString());
        $timeline = app(TimelineService::class)->getTimeline($s['tx']);
        $this->assertTrue($timeline['is_out_of_workflow']);
        $this->assertSame(['completed', 'current'], array_column($timeline['steps'][0]['substeps'], 'status'));
    }

    public function test_stale_duplicate_receipt_cannot_advance_twice(): void
    {
        $s = $this->setupRoute();
        app(EndorsementService::class)->endorse($s['tx'], $s['users'][0], $s['action']->id, $s['offices'][1]->id, $s['tx']->reference_number);
        $stale = $s['tx']->fresh();
        app(EndorsementService::class)->receive($s['tx'], $s['users'][1], $s['tx']->reference_number);
        $this->expectException(AuthorizationException::class);
        app(EndorsementService::class)->receive($stale, $s['users'][1], $s['tx']->reference_number);
    }

    public function test_cancellation_does_not_complete_unfinished_children(): void
    {
        $s = $this->setupRoute();
        $this->handoff($s, 0, 1);
        $s['tx']->update(['status' => 'Cancelled']);
        $timeline = app(TimelineService::class)->getTimeline($s['tx']);
        $this->assertSame(0, $timeline['completed_steps']);
        $this->assertSame(['completed', 'current'], array_column($timeline['steps'][0]['substeps'], 'status'));
        $this->assertSame(['upcoming', 'upcoming'], array_column($timeline['steps'][1]['substeps'], 'status'));
    }

    public static function invalidRoutes(): array
    {
        return array_map(fn ($case) => [$case], ['short', 'long', 'zero', 'fraction', 'wrong-first', 'inactive', 'nested', 'gapped']);
    }

    #[DataProvider('invalidRoutes')]
    public function test_invalid_subworkflow_configuration_is_rejected(string $case): void
    {
        $s = $this->setupRoute();
        $s['users'][0]->setCurrentSsoRole(SsoRole::Administrator);
        $steps = $s['steps'];
        switch ($case) {
            case 'short': $steps[0]['substeps'][1]['expected_days'] = 2;
                break;
            case 'long': $steps[0]['substeps'][1]['expected_days'] = 4;
                break;
            case 'zero': $steps[0]['substeps'][0]['expected_days'] = 0;
                break;
            case 'fraction': $steps[0]['substeps'][0]['expected_days'] = 2.5;
                break;
            case 'wrong-first': $steps[0]['substeps'][0]['office_id'] = $s['offices'][1]->id;
                break;
            case 'inactive': $s['offices'][1]->update(['is_active' => false]);
                break;
            case 'nested': $steps[0]['substeps'][0]['substeps'] = [];
                break;
            case 'gapped': unset($steps[0]['substeps'][0]);
                break;
        }
        $this->actingAs($s['users'][0])->post('/admin/workflows', ['name' => 'Invalid route', 'category' => 'PR', 'steps' => $steps])->assertSessionHasErrors();
        $this->assertSame(1, Workflow::count());
    }

    public function test_unused_route_can_be_saved_and_edited_but_used_structure_is_frozen(): void
    {
        $s = $this->setupRoute();
        $admin = $s['users'][0];
        $admin->setCurrentSsoRole(SsoRole::Administrator);
        $payload = ['name' => 'New route', 'category' => 'PR', 'steps' => $s['steps']];
        $this->actingAs($admin)->post('/admin/workflows', $payload)->assertSessionHasNoErrors();
        $unused = Workflow::latest('id')->first();
        $payload['steps'][0]['substeps'][0]['expected_days'] = 1;
        $payload['steps'][0]['substeps'][1]['expected_days'] = 4;
        $this->put('/admin/workflows/'.$unused->id, $payload)->assertSessionHasNoErrors();
        $this->put('/admin/workflows/'.$s['workflow']->id, $payload)->assertSessionHasErrors('steps');
        $payload['steps'] = $s['steps'];
        $s['offices'][1]->update(['is_active' => false]);
        $this->put('/admin/workflows/'.$s['workflow']->id, $payload)->assertSessionHasNoErrors();
        $this->assertSame('New route', $s['workflow']->fresh()->name);
        $this->assertSame(2, $s['workflow']->steps[0]->substeps[0]->expected_days);
    }

    public function test_inactive_child_offices_block_assignment_and_child_targets_drive_attention(): void
    {
        $s = $this->setupRoute();
        $this->travelTo(Carbon::parse('2026-10-22 09:00:00'));
        $attention = app(DashboardService::class)->mapDocument($s['tx'], $s['users'][0])['attention'];
        $this->assertSame(2, $attention['expected_days']);
        $this->assertSame(1, $attention['delay_days']);
        $s['offices'][1]->update(['is_active' => false]);
        $this->assertNull(app(WorkflowAssignmentService::class)->getActiveWorkflow('PR'));
    }

    public function test_bulk_receipt_advances_a_child_only_once_and_rejects_wrong_scans(): void
    {
        $s = $this->setupRoute();
        $service = app(EndorsementService::class);
        $source = $s['tx']->current_substep_id;
        $service->endorse($s['tx'], $s['users'][0], $s['action']->id, $s['offices'][1]->id, $s['tx']->reference_number);
        $failed = $service->receiveBulk([$s['tx']->id], $s['users'][1], [$s['tx']->id => 'WRONG']);
        $this->assertCount(1, $failed['failed']);
        $this->assertSame($source, $s['tx']->fresh()->current_substep_id);
        $success = $service->receiveBulk([$s['tx']->id, $s['tx']->id], $s['users'][1], [$s['tx']->id => $s['tx']->reference_number]);
        $this->assertSame([$s['tx']->id], $success['success']);
        $this->assertSame(1, $s['tx']->actions()->where('action_type', 'receive')->count());
        $this->assertSame($s['workflow']->steps[0]->substeps[1]->id, $s['tx']->fresh()->current_substep_id);
    }

    public function test_repeated_offices_and_mixed_flat_steps_keep_distinct_history(): void
    {
        $s = $this->setupRoute();
        $workflow = app(WorkflowService::class)->createWithSteps(['name' => 'Mixed repeated route', 'category' => 'PR', 'is_active' => true], [
            ['office_id' => $s['offices'][0]->id, 'expected_days' => 5, 'substeps' => [
                ['office_id' => $s['offices'][0]->id, 'expected_days' => 2],
                ['office_id' => $s['offices'][1]->id, 'expected_days' => 1],
                ['office_id' => $s['offices'][0]->id, 'expected_days' => 2],
            ]],
            ['office_id' => $s['offices'][2]->id, 'expected_days' => 1],
            ['office_id' => $s['offices'][3]->id, 'expected_days' => 2, 'substeps' => [
                ['office_id' => $s['offices'][3]->id, 'expected_days' => 2],
            ]],
        ]);
        $s['tx'] = Transaction::factory()->create(['category' => 'PR']);
        app(WorkflowAssignmentService::class)->assignWorkflow($s['tx'], $s['users'][0], $workflow->id);
        $this->handoff($s, 0, 1);
        $this->travel(1)->days();
        $this->handoff($s, 1, 0);
        $this->assertSame($workflow->steps[0]->substeps[2]->id, $s['tx']->current_substep_id);
        $this->assertSame('2026-10-26', $s['tx']->eta_current_substep);
        $this->handoff($s, 0, 2);
        $this->assertNull($s['tx']->current_substep_id);
        $this->assertNull($s['tx']->parent_started_at);
        $this->travel(1)->days();
        $this->handoff($s, 2, 3);
        $this->assertSame('2026-10-21', $s['tx']->parent_started_at->toDateString());
        app(EndorsementService::class)->complete($s['tx'], $s['users'][3], $s['action']->id);
        $timeline = app(TimelineService::class)->getTimeline($s['tx']);
        $this->assertSame(3, $timeline['completed_steps']);
        $this->assertCount(3, $timeline['steps'][0]['substeps']);
        $this->assertSame(['completed', 'completed', 'completed'], array_column($timeline['steps'][0]['substeps'], 'status'));
        $this->assertNotSame($timeline['steps'][0]['substeps'][0]['id'], $timeline['steps'][0]['substeps'][2]['id']);
        $this->assertSame('2026-10-21', substr($timeline['steps'][2]['substeps'][0]['completed_at'], 0, 10));
    }

    public function test_reporting_uses_child_targets_and_the_actual_office_name(): void
    {
        $s = $this->setupRoute();
        $this->handoff($s, 0, 1);
        $this->travel(1)->days();
        $this->handoff($s, 1, 2);
        $this->travel(1)->days();
        $this->handoff($s, 2, 3);
        $report = collect(app(DashboardService::class)->getOfficePerformance())->keyBy('office_id');
        $this->assertEquals(3, $report[$s['offices'][1]->id]['expected_days']);
        $this->assertEquals(1, $report[$s['offices'][2]->id]['expected_days']);
        $offices = app(DashboardService::class)->getOfficeWorkload()->pluck('office_id')->all();
        $this->assertContains($s['offices'][1]->id, $offices);
        $notice = (new \App\Notifications\TransactionOverdueNotification($s['tx'], 1))->toArray($s['users'][3]);
        $this->assertSame($s['offices'][3]->name, $notice['current_office_name']);
    }

    public function test_soft_deleted_documents_still_protect_their_workflow_structure(): void
    {
        $s = $this->setupRoute();
        $s['tx']->delete();
        $this->assertTrue(app(WorkflowService::class)->hasTransactions($s['workflow']));
        $this->assertFalse(app(WorkflowService::class)->canDelete($s['workflow']));
        $s['users'][0]->setCurrentSsoRole(SsoRole::Administrator);
        $steps = $s['steps'];
        $steps[0]['substeps'] = array_reverse($steps[0]['substeps']);
        $this->actingAs($s['users'][0])->put('/admin/workflows/'.$s['workflow']->id, ['name' => 'Changed', 'category' => 'PR', 'steps' => $steps])->assertSessionHasErrors();
        $this->assertSame($s['offices'][0]->id, $s['workflow']->steps[0]->substeps[0]->office_id);
    }

    public function test_default_preview_and_assignment_use_the_same_newest_workflow_on_tied_dates(): void
    {
        $s = $this->setupRoute();
        $newer = app(WorkflowService::class)->createWithSteps(['name' => 'New default', 'category' => 'PR', 'is_active' => true], $s['steps']);
        $assignment = app(WorkflowAssignmentService::class);
        $tx = Transaction::factory()->create(['category' => 'PR']);
        $assignment->assignWorkflow($tx, $s['users'][0]);
        $this->assertSame($newer->id, $tx->workflow_id);
        $this->assertSame($tx->workflow_id, $assignment->getWorkflowPreview('PR')['workflow_id']);
    }

    public function test_additive_migration_keeps_flat_records_and_initializes_new_fields_to_null(): void
    {
        $tx = Transaction::factory()->create(['status' => 'In Progress']);
        $migration = require database_path('migrations/2026_10_21_000000_add_workflow_substeps.php');
        $migration->down();
        $before = (array) \Illuminate\Support\Facades\DB::table('transactions')->where('id', $tx->id)->first();
        $migration->up();
        $after = (array) \Illuminate\Support\Facades\DB::table('transactions')->where('id', $tx->id)->first();
        $this->assertNull($after['current_substep_id']);
        $this->assertNull($after['parent_started_at']);
        unset($after['current_substep_id'], $after['parent_started_at']);
        $this->assertSame($before, $after);
    }
}
