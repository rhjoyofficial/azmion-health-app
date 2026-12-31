<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Jobs;

use App\Core\Time\Clock;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\DoctorPortal\Support\HelperChats;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Every minute: a chat whose time to pay is over ends (RT-47). Each has a transaction of its own and is read again under its lock, so a
 * payment that came in between wins. Its basket ends by its own time (SweepMoneyJob); money that comes later goes back.
 */
final class EndUnpaidChatsJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 500;

    public int $timeout = 55;

    public function handle(HelperChats $chats, Clock $clock): void
    {
        $due = DoctorChat::query()->where('status', 'awaiting_payment')->where('pay_by', '<=', $clock->now())->orderBy('pay_by')->limit(self::AT_ONCE)->pluck('id');
        foreach ($due as $id) {
            try {
                DB::transaction(static fn (): bool => $chats->endUnpaid($id, 'not_paid'), 3);
            } catch (Throwable $e) {
                // One that fails does not keep the others.
                report($e);
            }
        }
    }
}
