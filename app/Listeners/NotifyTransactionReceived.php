<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\TransactionReceived;
use App\Notifications\TransactionReceivedNotification;
use App\Services\SSOIdentityService;
use Illuminate\Support\Facades\Notification;

class NotifyTransactionReceived
{
    public function __construct(private SSOIdentityService $identities) {}

    public function handle(TransactionReceived $event): void
    {
        $action = $event->action;
        $toOfficeId = $action->to_office_id;

        if (! $toOfficeId) {
            return;
        }
        // The new holder receives a personal assignment instead of a second receipt alert.
        $officeUsers = $this->identities->eligibleRecipients(officeId: $toOfficeId)
            ->where('is_active', true)
            ->reject(fn ($user) => $user->id === $action->transaction->current_user_id);
        Notification::send($officeUsers, new TransactionReceivedNotification($action));
    }
}
