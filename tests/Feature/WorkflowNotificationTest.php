<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\SsoRole;
use App\Events\TransactionAssigned;
use App\Exceptions\SSOUnavailableException;
use App\Models\ActionTaken;
use App\Models\Office;
use App\Models\PurchaseRequest;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowStep;
use App\Notifications\WorkflowNotification;
use App\Services\EndorsementService;
use App\Services\SSOService;
use App\Services\WorkflowAssignmentService;
use App\Services\WorkflowDeadlines;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WorkflowNotificationTest extends TestCase
{
    use RefreshDatabase;

    private Office $office;

    private Office $other;

    private User $holder;

    private User $peer;

    private User $sender;

    private Transaction $document;

    private WorkflowStep $step;

    private array $directory = [];

    private bool $offline = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-14 02:00 UTC')); // Wednesday, 10 AM in Quezon
        $this->office = Office::factory()->create();
        $this->other = Office::factory()->create();
        $this->holder = $this->member($this->office);
        $this->peer = $this->member($this->office);
        $this->sender = $this->member($this->other);
        $workflow = Workflow::factory()->create(['category' => 'PR', 'is_active' => true]);
        $this->step = WorkflowStep::factory()->create([
            'workflow_id' => $workflow->id, 'office_id' => $this->office->id, 'expected_days' => 3,
            'step_order' => 1, 'is_final_step' => true,
        ]);
        $this->document = Transaction::factory()->create([
            'status' => 'In Progress', 'category' => 'PR', 'workflow_id' => $workflow->id,
            'current_office_id' => $this->office->id, 'current_user_id' => $this->holder->id,
            'current_step_id' => $this->step->id, 'received_at' => now(),
        ]);
        PurchaseRequest::factory()->create(['transaction_id' => $this->document->id]);
        $api = $this->mock(SSOService::class);
        $api->shouldReceive('directory')->andReturnUsing(fn () => $this->offline ? throw new SSOUnavailableException('unavailable') : [
            'data' => array_values($this->directory), 'meta' => ['page' => 1, 'has_more' => false],
        ]);
        $api->shouldReceive('directoryUser')->andReturnUsing(fn ($uuid) => $this->directory[$uuid] ?? null);
    }

    private function member(Office $office): User
    {
        $user = User::factory()->create(['office_id' => $office->id, 'sso_uuid' => (string) Str::uuid()]);
        $this->directory[$user->sso_uuid] = ['uuid' => $user->sso_uuid, 'office_id' => $office->sso_id, 'role' => 'standard'];

        return $user->setCurrentSsoRole(SsoRole::Standard);
    }

    private function checkDeadlines(): void
    {
        $this->artisan('opts:remind-workflow-deadlines')->assertSuccessful();
    }

    private function types(User $user): array
    {
        return $user->notifications()->get()->pluck('data.type')->all();
    }

    public function test_handoff_reaches_current_directory_office_then_only_the_receiver_gets_an_assignment(): void
    {
        $transferred = $this->member($this->office);
        $this->directory[$transferred->sso_uuid]['office_id'] = $this->other->sso_id;
        $this->step->update(['step_order' => 2]);
        $first = WorkflowStep::factory()->create(['workflow_id' => $this->step->workflow_id, 'office_id' => $this->other->id]);
        $this->document->update(['current_step_id' => $first->id, 'current_office_id' => $this->other->id, 'current_user_id' => $this->sender->id]);
        $service = app(EndorsementService::class);
        $service->endorse($this->document, $this->sender, ActionTaken::factory()->create()->id, $this->office->id, $this->document->reference_number);
        $this->assertSame(['endorsed'], $this->types($this->holder));
        $this->assertSame(['endorsed'], $this->types($this->peer));
        $this->assertSame([], $this->types($transferred));
        $this->assertSame([], $this->types($this->sender));
        $this->checkDeadlines();
        $this->assertDatabaseCount('workflow_reminder_deliveries', 0);

        $this->travel(1)->hour();
        $service->receive($this->document, $this->holder, $this->document->reference_number);
        $this->assertSame(['assigned', 'endorsed'], $this->types($this->holder));
        $this->assertSame(['received', 'endorsed'], $this->types($this->peer));
        $this->assertSame('2026-10-19T03:00:00.000000Z', $this->holder->notifications()->first()->data['due_at']);
    }

    public function test_creation_and_rechecks_require_an_active_authorized_holder_and_a_commit(): void
    {
        $tx = Transaction::factory()->create(['category' => 'PR']);
        $service = app(WorkflowAssignmentService::class);
        DB::beginTransaction();
        $service->assignWorkflow($tx, $this->holder);
        DB::rollBack();
        $this->assertSame([], $this->types($this->holder));
        $service->assignWorkflow($tx->refresh(), $this->holder);
        $this->assertSame(['assigned'], $this->types($this->holder));
        unset($this->directory[$this->holder->sso_uuid]);
        event(new TransactionAssigned($tx->id, $this->holder->id));
        event(new TransactionAssigned($tx->id, $this->peer->id));
        $this->assertSame(['assigned'], $this->types($this->holder));
        $this->assertSame([], $this->types($this->peer));
    }

    public function test_lead_times_use_business_days_and_manila_eight_am_once_even_after_deletion(): void
    {
        $this->actingAs($this->peer)->put(route('notifications.reminders'), ['days' => 4])->assertSessionHasErrors('days');
        $this->put(route('notifications.reminders'), ['days' => 2])->assertRedirect();
        $this->assertSame(2, $this->peer->fresh()->reminder_days);
        $this->assertSame(1, $this->holder->fresh()->reminder_days);
        // Monday due, two business days before is Thursday.
        $this->travelTo(Carbon::parse('2026-10-14 23:59 UTC'));
        $this->checkDeadlines();
        $this->assertDatabaseCount('notifications', 0);
        $this->travel(1)->minute();
        $this->checkDeadlines();
        $this->assertSame(['due_soon'], $this->types($this->peer));
        $this->assertSame([], $this->types($this->holder));
        $this->delete(route('notifications.destroy', $this->peer->notifications()->first()));
        $this->travel(1)->day();
        $this->checkDeadlines();
        $this->checkDeadlines();
        $this->assertSame(['due_soon'], $this->types($this->holder));
        $this->assertSame([], $this->types($this->peer));
        $this->assertSame([], $this->types($this->sender));
        $this->assertDatabaseCount('workflow_reminder_deliveries', 2);
    }

    public function test_short_target_and_cumulative_substep_deadlines_use_separate_delivery_keys(): void
    {
        $first = $this->step->substeps()->create(['step_order' => 1, 'office_id' => $this->office->id, 'expected_days' => 1]);
        $second = $this->step->substeps()->create(['step_order' => 2, 'office_id' => $this->office->id, 'expected_days' => 2]);
        $this->document->update(['current_substep_id' => $first->id, 'parent_started_at' => now()]);
        $this->checkDeadlines();
        $this->assertSame(['due_soon'], $this->types($this->holder));
        $this->travel(2)->days();
        $this->document->update(['current_substep_id' => $second->id, 'received_at' => now()]);
        $this->checkDeadlines();
        $this->assertSame(['due_soon', 'due_soon'], $this->types($this->holder));
        $this->assertSame('2026-10-19T02:00:00.000000Z', $this->holder->notifications()->first()->data['due_at']);
    }

    public function test_expired_inactive_unreceived_or_unrelated_targets_do_not_generate_reminders(): void
    {
        $this->travel(2)->days();
        foreach (['Completed', 'Cancelled', 'On Hold'] as $state) {
            $this->document->update(['status' => $state]);
            $this->checkDeadlines();
        }
        $this->document->update(['status' => 'In Progress', 'received_at' => null]);
        $this->checkDeadlines();
        $this->document->update(['received_at' => now()->subDays(2), 'current_office_id' => $this->other->id]);
        $this->checkDeadlines();
        $this->document->update(['current_office_id' => $this->office->id]);
        $this->document->procurement->update(['status' => 'On Hold']);
        $this->checkDeadlines();
        $this->document->procurement->update(['status' => 'In Progress']);
        $this->travel(3)->days();
        $this->checkDeadlines();
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_directory_failure_revocation_or_transfer_cannot_route_from_a_saved_office(): void
    {
        $this->travel(2)->days();
        $this->offline = true;
        $this->checkDeadlines();
        $this->assertDatabaseCount('notifications', 0);
        $this->offline = false;
        unset($this->directory[$this->holder->sso_uuid]);
        $this->directory[$this->peer->sso_uuid]['office_id'] = $this->other->sso_id;
        $this->directory[$this->sender->sso_uuid]['office_id'] = $this->office->sso_id;
        $this->member($this->office)->update(['is_active' => false]);
        $this->checkDeadlines();
        $this->assertDatabaseCount('notifications', 1);
        $this->assertSame(['due_soon'], $this->types($this->sender));
    }

    public function test_inbox_bell_and_week_have_independent_scope_and_actions_belong_to_the_recipient(): void
    {
        $this->travel(2)->days();
        $this->checkDeadlines();
        $this->holder->notify(WorkflowNotification::assigned($this->document, app(WorkflowDeadlines::class)->dueAt($this->document)));
        $this->actingAs($this->holder)->get(route('notifications.index', ['type' => 'deadlines', 'status' => 'unread']))
            ->assertInertia(fn (Assert $page) => $page->where('notifications.unread_count', 2)
                ->has('notifications.recent', 2)
                ->where('notifications.recent.0.target.due_at', '2026-10-19T02:00:00.000000Z')
                ->has('inbox.data', 1)
                ->where('inbox.data.0.type', 'due_soon')->where('inbox.data.0.document.url', route('purchase-requests.show', $this->document->purchaseRequest))
                ->has('deadlines', 1)->where('deadlines.0.due_at', '2026-10-19T02:00:00.000000Z'));
        $mine = $this->holder->notifications()->first();
        $theirs = $this->peer->notifications()->first();
        $this->post(route('notifications.bulk'), ['ids' => [$mine->id, $theirs->id], 'action' => 'read'])->assertRedirect();
        $this->assertNotNull($mine->fresh()->read_at);
        $this->assertNull($theirs->fresh()->read_at);
        $this->post(route('notifications.markAsUnread', $theirs))->assertNotFound();
        $this->post(route('notifications.markAsUnread', $mine))->assertRedirect();
        $this->assertNull($mine->fresh()->read_at);
        $this->actingAs($this->sender)->get(route('notifications.index'))->assertInertia(fn (Assert $page) => $page
            ->has('deadlines', 0)->has('inbox.data', 0)->where('notifications.unread_count', 0));
    }
}
