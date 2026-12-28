<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Erasure;

use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\Contracts\NotArrived;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\NoticeRules;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Support\DeletionNotices;
use Carbon\CarbonImmutable;

/** What Core asks about a text of a deletion: is it still so, and who hears that it never arrived (plan-WP-15 decisions 7 and 13). */
final class DeletionText implements MayStillHear, NotArrived, StillTrue
{
    public function __construct(private readonly DeletionNotices $notices) {}

    /** Whoever left the family between the writing and the sending hears nothing about the child any more. */
    public function mayStillHear(string $userId, ?string $personId, ?MessageAbout $about): bool
    {
        $request = $about === null ? null : DataRightsRequest::query()->find($about->id);

        return $request !== null && in_array($userId, array_map(fn (User $user): string => $user->id, $this->notices->receivers($request)), true);
    }

    /** What has happened stays true. Else the account waits, and a last notice also only while none counts and nothing stopped the deletion. */
    public function isStillTrue(string $id, string $templateKey, ?CarbonImmutable $validUntil): bool
    {
        if (NoticeRules::tellsWhatHappened($templateKey)) {
            return true;
        }
        $request = DataRightsRequest::query()->find($id);

        return $request !== null && $request->status === 'switched_off'
            && (! str_ends_with($templateKey, 'last_notice') || ($request->stopped_at === null && $request->last_notice_at === null));
    }

    public function follow(MessageLog $row): void
    {
        $this->notices->acceptUntexted();
    }
}
