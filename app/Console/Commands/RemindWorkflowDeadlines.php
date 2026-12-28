<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Notifications\WorkflowNotification;
use App\Services\SSOIdentityService;
use App\Services\WorkflowDeadlines;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RemindWorkflowDeadlines extends Command
{
    protected $signature = 'opts:remind-workflow-deadlines';

    protected $description = 'Notify current office members about approaching workflow targets';

    public function handle(WorkflowDeadlines $deadlines, SSOIdentityService $identities): int
    {
        $directory = null;
        foreach ($deadlines->candidates()->lazyById(100) as $transaction) {
            $due = $deadlines->dueAt($transaction);
            $office = $transaction->currentOffice?->sso_id;
            if (! $office || ! $due || ! $deadlines->inWindow($due, 3, now())) {
                continue;
            }

            // A holder must still belong to this office. Office and personal audiences overlap.
            $directory ??= $identities->reminderRecipients();
            $target = implode(':', [$transaction->current_step_id, $transaction->current_substep_id ?? 0, $due->timestamp]);
            $sent = DB::table('workflow_reminder_deliveries')->where('transaction_id', $transaction->id)
                ->where('target', $target)->pluck('user_id')->all();
            $pending = $directory->get($office, collect())->whereNotIn('id', $sent)
                ->filter(fn ($user) => $deadlines->inWindow($due, $user->reminder_days, now()));
            if ($pending->isEmpty()) {
                continue;
            }

            DB::transaction(function () use ($transaction, $target, $due, $pending, $deadlines) {
                // A handoff or hold may have occurred while we were looking up recipients.
                $current = $deadlines->candidates()->lockForUpdate()->find($transaction->id);
                if (! $current || $current->current_office_id !== $transaction->current_office_id
                    || $current->current_step_id !== $transaction->current_step_id
                    || $current->current_substep_id !== $transaction->current_substep_id
                    || $current->currentOffice?->sso_id !== $transaction->currentOffice->sso_id
                    || ! $deadlines->dueAt($current)?->equalTo($due) || $due->lte(now())) {
                    return;
                }

                foreach ($pending as $user) {
                    if (DB::table('workflow_reminder_deliveries')->insertOrIgnore([
                        'transaction_id' => $current->id, 'target' => $target, 'user_id' => $user->id, 'sent_at' => now(),
                    ])) {
                        $user->notify(WorkflowNotification::reminder($current, $due));
                    }
                }
            });
        }

        return self::SUCCESS;
    }
}
