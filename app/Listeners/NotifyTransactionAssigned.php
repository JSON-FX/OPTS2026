<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\TransactionAssigned;
use App\Models\Transaction;
use App\Notifications\WorkflowNotification;
use App\Services\SSOIdentityService;
use App\Services\WorkflowDeadlines;

class NotifyTransactionAssigned
{
    public function __construct(private SSOIdentityService $identities, private WorkflowDeadlines $deadlines) {}

    public function handle(TransactionAssigned $event): void
    {
        // Receipt can advance the step after the holder changes. Read the committed target.
        $transaction = Transaction::with(['currentUser', ...WorkflowDeadlines::RELATIONS])
            ->where('current_user_id', $event->userId)->find($event->transactionId);
        $user = $transaction?->currentUser;
        if (! $user?->is_active || ! $transaction->currentOffice?->is_active
            || ! $this->identities->eligibleRecipient($user, ['standard', 'administrator', 'super_administrator'], $transaction->current_office_id)) {
            return;
        }

        $user->notify(WorkflowNotification::assigned($transaction, $this->deadlines->dueAt($transaction)));
    }
}
