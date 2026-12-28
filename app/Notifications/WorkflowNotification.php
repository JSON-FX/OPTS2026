<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Transaction;
use App\Models\TransactionAction;
use App\Notifications\Concerns\BroadcastsInvalidation;
use App\Services\WorkflowDeadline;
use App\Services\WorkflowDeadlines;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

class WorkflowNotification extends Notification implements ShouldBroadcast
{
    use BroadcastsInvalidation;

    private function __construct(private array $payload) {}

    public static function endorsed(TransactionAction $action): self
    {
        $transaction = $action->transaction;

        return new self([
            ...self::document($transaction),
            'type' => 'endorsed',
            'message' => "{$transaction->reference_number} was endorsed to your office.",
            'from_office_name' => $action->fromOffice?->name,
            'to_office_name' => $action->toOffice?->name,
            'endorsed_by_name' => $action->fromUser?->name,
        ]);
    }

    public static function assigned(Transaction $transaction, ?Carbon $due): self
    {
        return new self([
            ...self::document($transaction),
            'type' => 'assigned',
            'message' => "{$transaction->reference_number} was assigned to you.",
            'due_at' => $due?->toISOString(),
        ]);
    }

    public static function reminder(Transaction $transaction, WorkflowDeadline $target): self
    {
        $label = $target->label();
        $when = $target->due->copy()->setTimezone(WorkflowDeadlines::TIMEZONE)->format('M j \a\t g:i A');

        return new self([
            ...self::document($transaction),
            'type' => 'due_soon',
            'message' => "{$transaction->reference_number} · {$label} · {$when}",
            'office_id' => $target->office->id,
            'deadline_kind' => $target->kind(),
            'deadline_label' => $label,
            'due_at' => $target->due->toISOString(),
            'step_id' => $target->step->id,
            'substep_id' => $target->substep?->id,
        ]);
    }

    private static function document(Transaction $transaction): array
    {
        return [
            'transaction_id' => $transaction->id,
            'reference_number' => $transaction->reference_number,
            'category' => $transaction->category,
            'office_id' => $transaction->current_office_id,
        ];
    }

    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    public function toArray(object $notifiable): array
    {
        return $this->payload;
    }
}
