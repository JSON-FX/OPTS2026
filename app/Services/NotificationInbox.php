<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Transaction;
use App\Models\TransactionAction;
use App\Models\User;
use Illuminate\Support\Collection;

class NotificationInbox
{
    private const LINKS = ['purchaseRequest:id,transaction_id', 'purchaseOrder:id,transaction_id', 'voucher:id,transaction_id'];

    private const TARGET = [...WorkflowDeadlines::RELATIONS, 'currentStep.actionTaken', 'currentSubstep.actionTaken'];

    private const DETAILS = ['currentUser:id,name', 'recentActions'];

    public function __construct(private WorkflowDeadlines $deadlines, private DashboardService $dashboard) {}

    public function bell(?User $user): array
    {
        return [
            'server_time' => now()->toISOString(),
            'unread_count' => $user?->unreadNotifications()->count() ?? 0,
            'recent' => $user ? $this->present($user->notifications()->orderByDesc('id')->limit(10)->get()) : [],
        ];
    }

    public function present(Collection $notifications, bool $details = false): Collection
    {
        $hasTargets = $notifications->contains(fn ($notice) => in_array($notice->data['type'] ?? null, ['assigned', 'due_soon'], true));
        $transactions = Transaction::query()
            ->whereIn('id', $notifications->map(fn ($notice) => $notice->data['transaction_id'] ?? null)->filter()->unique())
            ->whereHas('procurement')
            ->with(self::LINKS)
            ->with($details || $hasTargets ? self::TARGET : ['procurement:id,purpose'])
            ->when($details, fn ($query) => $query->with(self::DETAILS))
            ->get()->keyBy('id');

        return $notifications->map(function ($notice) use ($transactions, $details) {
            $transaction = $transactions->get($notice->data['transaction_id'] ?? null);
            $type = $notice->data['type'] ?? 'general';
            $target = $transaction && in_array($type, ['assigned', 'due_soon'], true)
                ? $this->target($transaction) : null;

            // Resolve links from live entity IDs only, never a saved URL or the transaction ID.
            return [
                'id' => $notice->id,
                'type' => $type,
                'target' => $target,
                'message' => $notice->data['message'] ?? '',
                'read_at' => $notice->read_at?->toISOString(),
                'created_at' => $notice->created_at->diffForHumans(),
                'created_at_raw' => $notice->created_at->toISOString(),
                'data' => [
                    ...$notice->data,
                    'purpose' => $transaction?->procurement?->purpose,
                    'document_url' => $transaction ? $this->dashboard->documentUrl($transaction) : null,
                ],
                'document' => $details && $transaction ? $this->document($transaction) : null,
            ];
        });
    }

    /** Calendar scope is independent of the selected inbox page, read filters and fiscal year. */
    public function upcoming(User $user): array
    {
        if (! $user->office?->is_active || ! $user->office->sso_id) {
            return [];
        }
        $now = now(WorkflowDeadlines::TIMEZONE);
        $end = $now->copy()->startOfDay()->addDays(7);

        $upcoming = $this->deadlines->candidates()->where('current_office_id', $user->office_id)
            ->get()->filter(function ($transaction) use ($now, $end) {
                $due = $this->deadlines->dueAt($transaction);

                return $due && $due->gt($now) && $due->lt($end);
            });
        $upcoming->load([...self::LINKS, ...self::DETAILS, 'currentStep.actionTaken', 'currentSubstep.actionTaken']);

        return $upcoming->map(fn ($transaction) => $this->document($transaction))
            ->sortBy('due_at')->values()->all();
    }

    private function target(Transaction $transaction): array
    {
        $step = $transaction->currentSubstep ?? $transaction->currentStep;

        return [
            'holder_id' => $transaction->current_user_id,
            'due_at' => $this->deadlines->dueAt($transaction)?->toISOString(),
            'step' => $step?->actionTaken?->description ?? 'Workflow step',
            'step_id' => $transaction->current_step_id,
            'substep_id' => $transaction->current_substep_id,
        ];
    }

    private function document(Transaction $transaction): array
    {
        $step = $transaction->currentSubstep ?? $transaction->currentStep;

        return [
            'id' => $transaction->id,
            'ref' => $transaction->reference_number,
            'category' => $transaction->category,
            'purpose' => $transaction->procurement->purpose,
            'status' => $transaction->status,
            'office' => $transaction->currentOffice?->name,
            'holder' => $transaction->currentUser?->name,
            'received_at' => $transaction->received_at?->toISOString(),
            ...$this->target($transaction),
            'target_days' => $step?->expected_days,
            'url' => $this->dashboard->documentUrl($transaction),
            'history' => $transaction->recentActions->reverse()->values()->map(fn (TransactionAction $action) => [
                'id' => $action->id,
                'kind' => $action->action_type,
                'office' => $action->fromOffice?->name,
                'recipient' => $action->toUser?->name ?? $action->toOffice?->name,
                'at' => $action->created_at->toISOString(),
            ]),
        ];
    }
}
