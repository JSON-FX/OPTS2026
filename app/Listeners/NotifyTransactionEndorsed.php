<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\TransactionEndorsed;
use App\Notifications\WorkflowNotification;
use App\Services\SSOIdentityService;
use Illuminate\Support\Facades\Notification;

class NotifyTransactionEndorsed
{
    public function __construct(private SSOIdentityService $identities) {}

    public function handle(TransactionEndorsed $event): void
    {
        $action = $event->action;
        if (! $action->to_office_id || ! $action->toOffice?->is_active) {
            return;
        }

        $recipients = $this->identities->eligibleRecipients(officeId: $action->to_office_id)
            ->where('is_active', true);
        Notification::send($recipients, WorkflowNotification::endorsed($action));
    }
}
