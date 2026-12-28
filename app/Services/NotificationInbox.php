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

    private const TARGET = [...WorkflowDeadlines::RELATIONS, 'currentStep.actionTaken'];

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
            $deadline = null;
            if ($transaction && $type === 'due_soon') {
                $deadline = collect($this->deadlines->targets($transaction))
                    ->first(fn (WorkflowDeadline $item) => $item->matches($notice->data));
            }

            $target = $transaction && ($type === 'assigned' || $deadline)
                ? $this->target($transaction, $deadline) : null;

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
                'document' => $details && $transaction ? $this->document($transaction, $deadline) : null,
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

        $transactions = $this->deadlines->candidates($user->office_id)->get();
        $upcoming = [];
        foreach ($transactions as $transaction) {
            foreach ($this->deadlines->targets($transaction) as $target) {
                if ($target->office->id === $user->office_id && $target->due->gt($now) && $target->due->lt($end)) {
                    $upcoming[$transaction->id][] = $target;
                }
            }
        }

        return $transactions->only(array_keys($upcoming))
            ->loadMissing([...self::LINKS, ...self::DETAILS, 'currentStep.actionTaken'])
            ->flatMap(fn ($transaction) => array_map(
                fn ($target) => $this->document($transaction, $target),
                $upcoming[$transaction->id]
            ))->sortBy('due_at')->values()->all();
    }

    private function target(Transaction $transaction, ?WorkflowDeadline $deadline = null): array
    {
        $deadline ??= $this->deadlines->current($transaction);

        return [
            'holder_id' => $transaction->current_user_id,
            'due_at' => $deadline?->due->toISOString(),
            'step' => $deadline && $deadline->kind() !== 'step'
                ? $deadline->label()
                : ($transaction->currentStep?->actionTaken?->description ?? 'Workflow step'),
            'step_id' => $transaction->current_step_id,
            'substep_id' => $deadline?->substep?->id,
            'deadline_kind' => $deadline?->kind(),
            'deadline_office' => $deadline?->office->name,
        ];
    }

    private function document(Transaction $transaction, ?WorkflowDeadline $deadline = null): array
    {
        $deadline ??= $this->deadlines->current($transaction);
        $step = $deadline?->overall ? $transaction->currentStep : ($transaction->currentSubstep ?? $transaction->currentStep);
        $overall = $transaction->current_substep_id ? $this->deadlines->overall($transaction) : null;

        return [
            'id' => $transaction->id,
            'ref' => $transaction->reference_number,
            'category' => $transaction->category,
            'purpose' => $transaction->procurement->purpose,
            'status' => $transaction->status,
            'office' => $transaction->currentOffice?->name,
            'holder' => $transaction->currentUser?->name,
            'received_at' => $transaction->received_at?->toISOString(),
            ...$this->target($transaction, $deadline),
            'main_office' => $overall?->office->name,
            'overall_due_at' => $overall?->due->toISOString(),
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
