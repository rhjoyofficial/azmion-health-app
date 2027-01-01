<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Models\AssistSession;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A health worker who helps a patient (FR-BKG-14, plan-WP-12 decision 4, plan-WP-24 decision 24). Whoever holds this value holds a proof:
 * proven() is its only maker, and it believes the database, not the model it is given.
 */
final readonly class Assist
{
    private function __construct(public string $sessionId, public string $healthWorkerUserId, public string $personId) {}

    /** @throws NotFoundHttpException the session is not there, has ended, or opens nothing any more: the answer of an unknown id */
    public static function proven(AssistSession $session): self
    {
        $row = AssistSession::query()->whereKey($session->getKey())->where('status', 'open')->first() ?? throw new NotFoundHttpException;
        $assist = new self($row->id, $row->health_worker_user_id, $row->person_id);
        $assist->assertOpen();

        return $assist;
    }

    /**
     * Asks once more, in the transaction that writes, and holds the session until it ends: whoever ends the session comes before us, and
     * then nothing is written, or after us. The row is written without a change, because a row that is only locked does not stop the later
     * one at REPEATABLE READ. In the lock order it stands after the login and before the slots.
     *
     * @throws NotFoundHttpException
     */
    public function hold(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('a session is held in a transaction');
        }
        if (DB::update("UPDATE assist_sessions SET updated_at = updated_at WHERE id = ? AND status = 'open'", [$this->sessionId]) === 0) {
            throw new NotFoundHttpException;
        }
        $this->assertOpen();
    }

    /** The hour, the login and its right, the patient: PersonAccess decides, asked anew. */
    private function assertOpen(): void
    {
        $people = Container::getInstance()->make(PersonAccess::class);
        $people->forget();
        $worker = User::query()->find($this->healthWorkerUserId);
        if ($worker === null) {
            throw new NotFoundHttpException;
        }
        Container::getInstance()->make(PersonGuard::class)->authorizeHelper($worker, $this->personId, Scope::Bookings);
    }
}
