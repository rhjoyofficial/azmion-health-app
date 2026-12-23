<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AuditLogger;
use App\Modules\Accounts\Models\DataRightsRequest;

/**
 * The accept of a deletion is taken back: the request is `in_progress` again without its dates, and the audit row keeps them
 * (plan-WP-08 decision 33). By an admin (UndoDeletionAccept), or by the way back of a number whose family has nobody else
 * left (DeletionsSinceMove). The caller holds the locks and the row, opens the login and tells the person.
 */
final class AcceptTakenBack
{
    /** What an accept, a last notice and a stop leave on a request. */
    private const array CLEARED = [
        'accepted_by' => null, 'switched_off_at' => null, 'erase_after' => null, 'last_notice_at' => null, 'last_notice_to' => null, 'stopped_at' => null, 'stopped_by' => null,
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(DataRightsRequest $request, string $reason): void
    {
        $before = [
            'status' => 'switched_off', 'accepted_by' => $request->accepted_by,
            'switched_off_at' => $request->switched_off_at?->toIso8601ZuluString(), 'erase_after' => $request->erase_after?->toIso8601ZuluString(),
            'last_notice_at' => $request->last_notice_at?->toIso8601ZuluString(), 'stopped_at' => $request->stopped_at?->toIso8601ZuluString(), 'stopped_by' => $request->stopped_by,
        ];
        $request->forceFill(['status' => 'in_progress', ...self::CLEARED])->save();
        $this->audit->audit('deletion.accept_undone', $request, before: $before, after: ['status' => 'in_progress', 'person_id' => $request->person_id], reason: $reason);
    }
}
