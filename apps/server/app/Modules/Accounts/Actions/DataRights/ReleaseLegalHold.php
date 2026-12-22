<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\AccountDisplayName;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\LegalHolds;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\SecurityNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * An admin releases a legal hold, once, with a fresh step-up and a written reason (plan-WP-08 decision 34). One admin is
 * enough because a release destroys nothing by itself, and in return it is never quiet (lead decision O7): after the
 * commit every active admin, the releaser too, is told who released which hold, when and why.
 */
final class ReleaseLegalHold
{
    public const string NOTICE = 'accounts.legal_hold_released';

    /** The same, with a sentence that the person is not free yet: another live hold stands on them (review RW8D1, L5). */
    public const string NOTICE_OTHER_REMAINS = 'accounts.legal_hold_released_other_remains';

    public function __construct(
        private readonly StepUpGate $stepUp,
        private readonly LegalHolds $holds,
        private readonly AccountDisplayName $names,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @throws AccountsProblem hold_released (409) when somebody released it before */
    public function handle(User $admin, string $holdId, string $reason): LegalHold
    {
        $hold = Str::isUuid($holdId) ? LegalHold::query()->findOrFail(strtolower($holdId)) : throw new NotFoundHttpException;
        Gate::forUser($admin)->authorize('release', $hold);
        if (! $this->stepUp->isFresh()) {
            throw AuthProblem::stepUpRequired();
        }

        return DB::transaction(function () use ($admin, $hold, $reason): LegalHold {
            $hold = LegalHold::query()->whereKey($hold->id)->lockForUpdate()->firstOrFail();
            if ($hold->released_at !== null) {
                throw new AccountsProblem('hold_released', 409);
            }
            $now = $this->clock->now();
            $hold->forceFill(['released_by' => $admin->id, 'released_at' => $now, 'release_reason' => $reason, 'updated_at' => $now])->save();
            $this->audit->audit('legal_hold.released', $hold, before: ['released_at' => null], after: ['released_at' => $now->toIso8601ZuluString('microsecond')], reason: $reason);

            $personId = (string) ($hold->person_id ?? DB::table('consults')->where('id', $hold->consult_id)->value('person_id'));
            $notice = $this->holds->blocks($personId) ? self::NOTICE_OTHER_REMAINS : self::NOTICE;
            $values = ['name' => $this->names->for($admin), 'time' => DhakaTime::toDhaka($now)->format('d/m/Y H:i'), 'reason' => $reason, 'hold' => $hold->id];
            foreach (SecurityNotices::activeAdmins() as $each) {
                SecurityNotices::sendAfterCommit($each, $notice, $values);
            }

            return $hold->refresh();
        }, 2);
    }
}
