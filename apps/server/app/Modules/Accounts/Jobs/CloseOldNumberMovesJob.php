<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Audit\AuditLogger;
use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\MoveWait;
use App\Modules\Accounts\Support\PhoneMoveNotices;
use App\Modules\Foundation\Support\SecondStepLock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Hourly (plan-WP-08 decision 37, review RW8D2 M-3): a support number move nobody decided for 14 days closes itself. The
 * owner's link to stop it lives as long as the request, so a request must not wait for ever; and one that does would hold
 * the one place its account has. The decisions ask the time themselves (MoveDecision), so this only tidies up: late, twice
 * or never, nothing moves by it. Rows in the lock order ConfirmPhoneChange owns: the account, then the request.
 */
final class CloseOldNumberMovesJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(Clock $clock, SecondStepLock $lock, AuditLogger $audit, PhoneMoveNotices $notices): void
    {
        $due = PhoneChangeRequest::query()->where('method', 'support_check')->whereIn('status', ['pending', 'verified'])
            ->where('created_at', '<=', $clock->now()->subDays(MoveWait::OPEN_DAYS)->format('Y-m-d H:i:s.uP'));
        (clone $due)->select(['id', 'user_id'])->chunkById(self::AT_ONCE, function ($rows) use ($due, $lock, $audit, $notices): void {
            foreach ($rows as $row) {
                DB::transaction(function () use ($row, $due, $lock, $audit, $notices): void {
                    $lock->lockUser($row->user_id);
                    $move = (clone $due)->lockForUpdate()->find($row->id);
                    if ($move === null) {
                        return;
                    }
                    [$before, $new] = [$move->status, $move->new_phone_enc];
                    $move->forceFill(['status' => 'rejected', 'new_phone_enc' => null])->save();
                    $audit->audit('phone_move.expired', $move, ['status' => $before], ['status' => 'rejected']);
                    if ($new !== null) {
                        $notices->refusedAfterCommit($new);
                    }
                }, 2);
            }
        });
    }
}
