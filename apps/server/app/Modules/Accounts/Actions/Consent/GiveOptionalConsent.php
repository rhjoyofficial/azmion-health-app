<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Consent;

use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The optional sign-up tick given (back) from the consent page (review of group C, L2; plan-WP-08 decision 24): by the
 * person or a family manager of a dependant, a caregiver never. The way back of WithdrawConsent for tick 2, which the
 * re-consent page does not offer: it asks only what is due. A yes needs the text on the page: the tick, its version and
 * its language. Only for a person whose required consent is current; that one is asked first. Given already: no row, null.
 */
final class GiveOptionalConsent
{
    public const string KEY = 'signup_optional';

    public function __construct(
        private readonly PersonGuard $guard,
        private readonly ConsentStatus $status,
        private readonly RecordConsent $record,
    ) {}

    /**
     * @param  array<string, bool>  $ticks  key => ticked
     * @param  array<string, int>  $versions  key => the version the page showed
     * @param  string  $shownLocale  the language of the text the page showed
     *
     * @throws NotFoundHttpException the actor does not manage this person
     * @throws AccountsProblem consent_tick_required (422), consent_required_for_person (409), consent_text_changed (409)
     */
    public function handle(User $actor, string $personId, array $ticks, array $versions, string $shownLocale): ?ConsentRecord
    {
        $this->guard->authorize($actor, $personId, Scope::Manage);

        return DB::transaction(function () use ($actor, $personId, $ticks, $versions, $shownLocale): ?ConsentRecord {
            $this->guard->lock($personId);
            $this->guard->authorize($actor, $personId, Scope::Manage);
            $this->status->hold();
            if (($ticks[self::KEY] ?? false) !== true) {
                throw new AccountsProblem('consent_tick_required', 422, 'ticks');
            }
            if (! $this->status->isCurrentFor($personId)) {
                throw new AccountsProblem('consent_required_for_person', 409, 'ticks');
            }
            $document = $this->status->shown($shownLocale)->get(self::KEY);
            if ($document === null || ($versions[self::KEY] ?? 0) !== $document->version) {
                throw new AccountsProblem('consent_text_changed', 409, 'versions');
            }
            if ($this->status->stateOf($personId, self::KEY) === 'given') {
                return null;
            }

            return $this->record->handle($personId, $document, 'given', 'in_app_tick', 'settings', $actor);
        }, 2);
    }
}
