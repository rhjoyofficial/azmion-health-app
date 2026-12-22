<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Consent;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Accounts\Support\SensitiveAction;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Withdrawing a sign-up tick (plan-WP-08 decision 24, spec/03 9.3, FL-60), by the person or a family manager of a
 * dependant; a caregiver never.
 * - Tick 2 (`signup_optional`): one tap, any time. `ConsentStatus::allows($person, 'offers')` is false from then on.
 * - Tick 1 (`signup_required`) asks to close and delete the account: a fresh step-up, never during the cool-off after a
 *   PIN reset, and ONE transaction that writes the row, sets the re-consent flag of the person's own login (a dependant
 *   has none) and opens the deletion request through DeletionOnWithdrawal.
 * A tick that is not given now has nothing to withdraw: no row, null.
 */
final class WithdrawConsent
{
    /** The texts withdrawn here. A link is ended and a family is left by their own Actions (decisions 16 and 22). */
    public const array KEYS = ['signup_optional', 'signup_required'];

    public function __construct(
        private readonly PersonGuard $guard,
        private readonly SensitiveAction $sensitive,
        private readonly ConsentStatus $status,
        private readonly RecordConsent $record,
        private readonly AiListeningStatus $listening,
        private readonly DeletionOnWithdrawal $deletions,
        private readonly Clock $clock,
    ) {}

    /**
     * @throws NotFoundHttpException the actor does not manage this person, or the key is not a sign-up tick
     * @throws AuthProblem step_up_required (403) or cooloff_active (409), for tick 1 only
     */
    public function handle(User $actor, string $personId, string $key): ?ConsentRecord
    {
        if (! in_array($key, self::KEYS, true)) {
            throw new NotFoundHttpException;
        }
        $this->guard->authorize($actor, $personId, Scope::Manage);
        $required = $key === 'signup_required';
        if ($required) {
            $this->sensitive->check($actor);
        }

        return DB::transaction(function () use ($actor, $personId, $key, $required): ?ConsentRecord {
            // The person row lock: two taps, or a tap and a renewal, never both read "given".
            $person = $this->guard->lock($personId);
            $this->guard->authorize($actor, $personId, Scope::Manage);
            $this->status->hold();
            $document = $this->status->current(app()->getLocale())->get($key);
            if ($document === null || $this->status->stateOf($personId, $key) !== 'given') {
                return null;
            }

            // Without the whole text there is no AI listening either: a consult that runs is told (FL-60 step 3).
            $record = $this->listening->during($personId, fn (): ConsentRecord => $this->record->handle($personId, $document, 'withdrawn', 'in_app_tick', 'settings', $actor));
            if ($required) {
                if ($person->user_id !== null) {
                    DB::table('users')->where('id', $person->user_id)
                        ->update(['consent_check_due' => true, 'updated_at' => $this->clock->now()->format('Y-m-d H:i:s.uP')]);
                }
                $this->deletions->open($actor, $personId);
            }

            return $record;
        }, 2);
    }
}
