<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AuditLogger;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use Illuminate\Database\Eloquent\Collection;

/**
 * The number moves of an account that still wait, both kinds. Whatever settles the number of an account (a new move with
 * both codes, a finished one, the owner's freeze link) closes the others: a support request left open holds the one place
 * its account has, so a later honest request would go unheard (review RW8D2, M-7). Call it inside a transaction.
 */
final class OpenMoves
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Row 3 of the lock order ConfirmPhoneChange owns: every open request of the account, and $also whatever its status,
     * in ONE statement and in id order, so two paths that take several of them never wait for each other in a circle.
     *
     * @return Collection<int, PhoneChangeRequest>
     */
    public function lock(string $userId, ?string $also = null): Collection
    {
        return PhoneChangeRequest::query()->where('user_id', $userId)
            ->where(function ($rows) use ($also): void {
                $rows->whereIn('status', ['pending', 'verified']);
                if ($also !== null) {
                    $rows->orWhere('id', $also);
                }
            })->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * Rejects the open ones among rows locked by lock(), each with its own audit row. The new number is cleared, as on
     * every closing.
     *
     * @param  Collection<int, PhoneChangeRequest>  $rows
     */
    public function reject(Collection $rows, string $note): void
    {
        foreach ($rows as $row) {
            if (! in_array($row->status, ['pending', 'verified'], true)) {
                continue;
            }
            $before = $row->status;
            $row->forceFill(['status' => 'rejected', 'check_note' => $note, 'new_phone_enc' => null])->save();
            $this->audit->audit('phone_change.cancelled', $row, ['status' => $before], ['status' => 'rejected']);
        }
    }
}
