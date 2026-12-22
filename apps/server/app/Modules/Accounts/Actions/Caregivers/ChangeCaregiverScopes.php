<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Caregivers;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\CaregiverLinks;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Accounts\Support\SensitiveAction;
use Illuminate\Support\Facades\DB;

/**
 * The managing side changes what a caregiver may do, or until when (plan-WP-08 decision 22). A scope more or a later end
 * is widening and needs a step-up and no cool-off, asked on the row as it is locked; less is taken away at once. A grant
 * is never updated: a scope gone is revoked, a scope new is granted, and a new end date renews every row of the link.
 */
final class ChangeCaregiverScopes
{
    public function __construct(
        private readonly PersonGuard $guard,
        private readonly SensitiveAction $sensitive,
        private readonly CaregiverLinks $links,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  list<string>  $scopes  as CaregiverLinks::ordered() gives them
     * @param  bool  $keepEnd  the form named no end date: it stays as it is, and $endPresetDays says nothing
     */
    public function handle(User $actor, string $linkId, array $scopes, bool $keepEnd, ?int $endPresetDays): CaregiverLink
    {
        $personId = (string) $this->links->find($linkId)->person_id;
        $this->guard->authorize($actor, $personId, Scope::Manage);

        return DB::transaction(function () use ($actor, $linkId, $personId, $scopes, $keepEnd, $endPresetDays): CaregiverLink {
            $this->guard->lock($personId);
            $this->guard->authorize($actor, $personId, Scope::Manage);
            $link = $this->links->find($linkId, lock: true);
            $had = $this->links->scopesOf($link);
            $oldEnd = $link->valid_until;
            $newEnd = $keepEnd ? $oldEnd : $this->links->endOf($endPresetDays);
            $added = array_values(array_diff($scopes, $had));
            $gone = array_values(array_diff($had, $scopes));
            $sameEnd = $oldEnd === null ? $newEnd === null : ($newEnd !== null && $newEnd->equalTo($oldEnd));
            $later = ! $sameEnd && $oldEnd !== null && ($newEnd === null || $newEnd->greaterThan($oldEnd));
            if ($added !== [] || $later) {
                $this->sensitive->check($actor);
            }
            if ($added === [] && $gone === [] && $sameEnd) {
                return $link;
            }

            if ($sameEnd) {
                $this->links->close($actor, $link, 'scopes_changed', $gone);
            } else {
                $link->forceFill(['valid_until' => $newEnd, 'updated_at' => $this->clock->now()])->save();
                $this->links->close($actor, $link, 'end_changed');
            }
            $this->links->open($actor, $link, $scopes);
            $this->audit->audit('caregiver_link.changed', $link,
                before: ['scopes' => $had, 'valid_until' => $oldEnd?->toIso8601ZuluString()],
                after: ['scopes' => $scopes, 'valid_until' => $newEnd?->toIso8601ZuluString()]);
            AccountNotices::sendAfterCommit(User::query()->findOrFail($link->caregiver_user_id), 'accounts.caregiver_link_changed',
                ['name' => Person::query()->findOrFail($link->person_id)->display_name], personId: (string) $link->person_id);

            return $link;
        }, 2);
    }
}
