<?php

declare(strict_types=1);

namespace App\Modules\Payments\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\DB;

/** A withdrawal was asked for, answered, paid, or came back from the bank. Sent after the commit, with the id only: who hears it reads the row. */
final readonly class WithdrawalMoved
{
    use Dispatchable;

    public function __construct(public string $requestId) {}

    public static function afterCommit(string $requestId): void
    {
        DB::afterCommit(static fn () => self::dispatch($requestId));
    }
}
