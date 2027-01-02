<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Assist;

use App\Core\Audit\AuditContext;
use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Models\AssistSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * The end of a session of a health worker, whoever brings it (plan-WP-24 decision 22). An end is final: a second one changes nothing and says
 * nothing. PersonAccess reads the session at every request, so the worker sees nothing of the patient from the next click on.
 */
final readonly class EndAssistSession
{
    /** So many at once; the next round of the job takes the rest. */
    private const int AT_ONCE = 500;

    public function __construct(private AuditLogger $audit, private AuditContext $context, private Clock $clock) {}

    /** @throws NotFoundHttpException it is not a session of this worker */
    public function byWorker(User $worker, string $sessionId): void
    {
        $session = AssistSession::query()->where('health_worker_user_id', $worker->id)->find($sessionId) ?? throw new NotFoundHttpException;
        $this->context->setActorRole('HW')->setActingForPersonId($session->person_id);
        $this->end($session, 'worker');
    }

    /**
     * Whoever calls has asked before whether this login decides for the person (`person:manage`).
     *
     * @throws NotFoundHttpException it is not a session about this person
     */
    public function byPatient(string $personId, string $sessionId): void
    {
        $this->end(AssistSession::query()->where('person_id', $personId)->find($sessionId) ?? throw new NotFoundHttpException, 'patient');
    }

    /** Before a new one opens, inside its transaction and under the lock of the person. */
    public function older(string $personId): void
    {
        foreach (AssistSession::query()->where('person_id', $personId)->where('status', 'open')->orderBy('id')->get() as $session) {
            $this->end($session, 'newer');
        }
    }

    /** The consult is over: so is the help with it. */
    public function withConsult(string $consultId): void
    {
        $this->each($this->ofClosedConsults()->where('c.id', $consultId), 'consult');
    }

    /** Whose hour has come, and whose consult closed while nobody could tell it here. */
    public function overdue(): void
    {
        $this->each($this->ofClosedConsults()->whereNotNull('c.closed_at'), 'consult');
        $this->each(AssistSession::query()->where('assist_sessions.status', 'open')->where('expires_at', '<=', $this->clock->now()->format('Y-m-d H:i:s.uP')), 'time');
    }

    /** @return Builder<AssistSession> */
    private function ofClosedConsults(): Builder
    {
        return AssistSession::query()->where('assist_sessions.status', 'open')
            ->join('consults as c', fn ($join) => $join->on('c.id', '=', 'assist_sessions.consult_id')->orOn('c.booking_id', '=', 'assist_sessions.booking_id'));
    }

    /** @param  Builder<AssistSession>  $sessions */
    private function each(Builder $sessions, string $by): void
    {
        foreach ($sessions->orderBy('assist_sessions.id')->limit(self::AT_ONCE)->get(['assist_sessions.*']) as $session) {
            try {
                $this->end($session, $by);
            } catch (Throwable $e) {
                // One that fails does not keep the others.
                report($e);
            }
        }
    }

    private function end(AssistSession $session, string $by): void
    {
        DB::transaction(function () use ($session, $by): void {
            $status = $by === 'time' ? 'expired' : 'closed';
            $now = $this->clock->now();
            $ended = AssistSession::query()->whereKey($session->id)->where('status', 'open')
                ->update(['status' => $status, 'closed_by' => $by, 'closed_at' => $now, 'updated_at' => $now]);
            if ($ended === 1) {
                $this->audit->audit('assist.ended', $session, ['status' => 'open'], ['status' => $status, 'closed_by' => $by]);
            }
        }, 3);
    }
}
