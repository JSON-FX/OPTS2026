<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Transaction;
use App\Models\User;
use App\Notifications\TransactionOverdueNotification;
use App\Services\EtaCalculationService;
use App\Services\SSOIdentityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

class CheckOverdueTransactions extends Command
{
    protected $signature = 'opts:check-overdue';

    protected $description = 'Check for overdue transactions and send notifications';

    public function handle(EtaCalculationService $etaService, SSOIdentityService $identities): int
    {
        $transactions = Transaction::where('status', 'In Progress')
            ->whereNotNull('current_step_id')
            ->where(function ($query) {
                $query->whereNull('last_overdue_notified_at')
                    ->orWhere('last_overdue_notified_at', '<=', now()->subHours(24));
            })
            ->with(['currentStep.office', 'currentStep.substeps', 'currentSubstep', 'currentOffice', 'workflow.steps'])
            ->get();

        $notifiedCount = 0;

        foreach ($transactions as $transaction) {
            $delayDays = $etaService->getActiveDelayDays($transaction);

            if ($delayDays <= 0) {
                continue;
            }

            // Send to current holder
            $recipients = collect();
            if ($transaction->current_user_id) {
                $currentUser = User::find($transaction->current_user_id);
                if ($currentUser && $identities->eligibleRecipient($currentUser, ['standard', 'administrator', 'super_administrator'], $transaction->current_office_id)) {
                    $recipients->push($currentUser);
                }
            }

            // Send to all administrators
            $admins = $identities->eligibleRecipients(['administrator', 'super_administrator']);
            $recipients = $recipients->merge($admins)->unique('id');

            if ($recipients->isEmpty()) {
                continue;
            }

            Notification::send($recipients, new TransactionOverdueNotification($transaction, $delayDays));

            $transaction->update(['last_overdue_notified_at' => now()]);
            $notifiedCount++;
        }

        $this->info("Sent overdue notifications for {$notifiedCount} transaction(s).");

        return self::SUCCESS;
    }
}
