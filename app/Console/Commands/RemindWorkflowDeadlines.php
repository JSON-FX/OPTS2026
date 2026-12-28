<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Transaction;
use App\Notifications\WorkflowNotification;
use App\Services\SSOIdentityService;
use App\Services\WorkflowDeadline;
use App\Services\WorkflowDeadlines;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class RemindWorkflowDeadlines extends Command
{
    protected $signature = 'opts:remind-workflow-deadlines';

    protected $description = 'Notify the offices responsible for approaching step and substep deadlines';

    public function handle(WorkflowDeadlines $deadlines, SSOIdentityService $identities): int
    {
        $directory = null;
        foreach ($deadlines->candidates()->lazyById(100) as $transaction) {
            foreach ($deadlines->targets($transaction) as $target) {
                if (! $deadlines->inWindow($target->due, 3, now())) {
                    continue;
                }

                $directory ??= $identities->reminderRecipients();
                $members = $directory->get($target->office->sso_id);
                if ($members) {
                    $this->deliver($deadlines, $transaction, $target, $members);
                }
            }
        }

        return self::SUCCESS;
    }

    private function deliver(WorkflowDeadlines $deadlines, Transaction $transaction, WorkflowDeadline $target, Collection $members): void
    {
        $sent = DB::table('workflow_reminder_deliveries')->where('transaction_id', $transaction->id)
            ->where('target', $target->key())->pluck('user_id')->all();
        $pending = $members->whereNotIn('id', $sent)
            ->filter(fn ($user) => $deadlines->inWindow($target->due, $user->reminder_days, now()));

        if ($pending->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($transaction, $target, $pending, $deadlines) {
            // Recheck the specific target after directory lookup. A handoff may have
            // ended a substep without ending the main office's responsibility.
            $current = $deadlines->candidates()->lockForUpdate()->find($transaction->id);
            if (! $current || $target->due->lte(now())) {
                return;
            }

            $live = collect($deadlines->targets($current))->first(fn (WorkflowDeadline $candidate) => $candidate->key() === $target->key()
                && $candidate->office->id === $target->office->id
                && $candidate->office->sso_id === $target->office->sso_id);
            if (! $live) {
                return;
            }

            foreach ($pending as $user) {
                if (DB::table('workflow_reminder_deliveries')->insertOrIgnore([
                    'transaction_id' => $current->id, 'target' => $live->key(), 'user_id' => $user->id, 'sent_at' => now(),
                ])) {
                    $user->notify(WorkflowNotification::reminder($current, $live));
                }
            }
        });
    }
}
