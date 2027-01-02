<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Complaints;

use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\ComplaintEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The history of a complaint, oldest line on top. The newest ones, and always the one with the danger word that nobody has seen. */
final class ComplaintLines
{
    private const int MOST = 200;

    /** @return HasMany<ComplaintEvent, Complaint> */
    public static function of(Complaint $complaint): HasMany
    {
        $from = $complaint->events()->orderByDesc('seq')->skip(self::MOST)->value('seq');

        return $complaint->events()->when($from !== null, fn (Builder $lines) => $lines->where(fn (Builder $any) => $any->where('seq', '>', $from)
            ->when($complaint->urgent_at !== null, fn (Builder $q) => $q->orWhere('at', $complaint->urgent_at?->format('Y-m-d H:i:s.uP')))))->orderBy('seq');
    }

    /** Whoever filed it or the person whom it names, and not one of ours. */
    public static function isFromPerson(Complaint $complaint, ComplaintEvent $line): bool
    {
        // Our people never write a visible line without one of these, and a person writes nothing else (015025).
        return $complaint->contact_message_id === null && ($line->by_user_id === $complaint->raised_by || $line->byUser?->account_kind === 'patient');
    }
}
