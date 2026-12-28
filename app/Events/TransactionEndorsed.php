<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\TransactionAction;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

class TransactionEndorsed implements ShouldDispatchAfterCommit
{
    public function __construct(public TransactionAction $action) {}
}
