<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Assist;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditContext;
use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\AccessLock;
use App\Modules\Accounts\Support\HelpedPeople;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Booking\Support\AssistNotices;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Foundation\Actions\HoldUsedCode;
use App\Modules\Foundation\Support\CodePurpose;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Opens the session of a health worker with one patient, from the code that patient read out (plan-WP-24 decision 22). Everything is asked
 * again here, under the lock of the person: whose code it is and how old, who holds the number now, whether the person is the holder or a
 * child of that login. A patient has one open session, so a newer one ends the older one, whoever holds it. The database holds the same
 * rules: one session of one code, one open session of one person.
 *
 * Lock order: the families and the person (AccessLock), the code, the sessions of the person.
 */
final readonly class OpenAssistSession
{
    public function __construct(
        private AccessLock $lock,
        private HoldUsedCode $codes,
        private HelpedPeople $people,
        private EndAssistSession $end,
        private AssistNotices $notices,
        private SettingsService $settings,
        private Clock $clock,
        private AuditLogger $audit,
        private AccessLogger $access,
        private AuditContext $context,
    ) {}

    /**
     * @param  string  $codeId  the code that VerifyCode has used up for this worker
     * @param  bool  $isRegistered  the person was registered with this code a moment ago (decision 27)
     *
     * @throws BookingProblem `look_up_first`: the code is not theirs, was used, or is too old
     * @throws NotFoundHttpException the person is nobody whom this code speaks for
     */
    public function handle(User $worker, string $codeId, string $personId, bool $isRegistered = false): AssistSession
    {
        return DB::transaction(function () use ($worker, $codeId, $personId, $isRegistered): AssistSession {
            $person = $this->lock->person($personId);
            $now = $this->clock->now();
            $code = $this->codes->handle($codeId, $isRegistered ? CodePurpose::SignUp : CodePurpose::AssistSession, $worker);
            if ($code === null) {
                throw new BookingProblem('look_up_first');
            }
            $before = AssistSession::query()->where('code_id', $code->id)->first();
            if ($before !== null) {
                // A second click. Another person needs another code.
                return $before->person_id === $person->id && $before->status === 'open' ? $before : throw new BookingProblem('look_up_first');
            }
            if (! in_array($person->id, array_column($this->people->choices($worker, $code->phoneHash), 'id'), true)) {
                throw new NotFoundHttpException;
            }

            $this->context->setActorRole('HW')->setActingForPersonId($person->id);
            $this->end->older($person->id);
            $openedBy = $isRegistered ? 'registered_here' : 'lookup_code';
            $session = AssistSession::query()->create([
                'health_worker_user_id' => $worker->id,
                'person_id' => $person->id,
                'opened_by' => $openedBy,
                'phone_hash' => $code->phoneHash,
                'code_id' => $code->id,
                'code_verified_at' => $code->provedAt,
                'status' => 'open',
                'expires_at' => $now->addHours($this->settings->int('hw.assist_session_hours')),
                'created_at' => $now,
            ]);
            $this->audit->audit('assist.opened', $session, [], ['opened_by' => $openedBy, 'expires_at' => $session->expires_at->toIso8601ZuluString()]);
            $this->access->log($person->id, $session, AccessBasis::ActingFor);
            $this->notices->started($session, $worker, $code->phoneHash);

            return $session;
        }, 3);
    }
}
