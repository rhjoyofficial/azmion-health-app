<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Consent;

use App\Core\Audit\AuditContext;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Actions\RecordConsentTicks;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The sign-up ticks given again after sign-up (plan-WP-08 decision 50, FR-ACC-08, spec/03 9.2 "Children: guardian
 * consents"): by the person for themself, or by a family manager for a dependant; a caregiver never.
 * - The own person goes through WP-07's RecordConsentTicks (it clears the re-consent flag of the login).
 * - A dependant: the rows are written by RecordConsent with the manager as giver and the context `reconsent`. The
 *   required tick is needed; the versions and the language must be the ones the page showed. No login is flagged or cleared: the gate
 *   follows the manager's own consent only.
 * Giving the required tick back after it was withdrawn takes the deletion request of that withdrawal back, in the same
 * transaction (decision 24).
 */
final class RenewConsent
{
    public function __construct(
        private readonly PersonGuard $guard,
        private readonly ConsentStatus $status,
        private readonly RecordConsent $record,
        private readonly AiListeningStatus $listening,
        private readonly RecordConsentTicks $ownTicks,
        private readonly DeletionOnWithdrawal $deletions,
        private readonly AuditContext $context,
    ) {}

    /**
     * @param  array<string, bool>  $ticks  key => ticked
     * @param  array<string, int>  $versions  key => the version the page showed
     * @param  string  $shownLocale  the language of the texts the page showed
     * @return list<ConsentRecord> the rows written
     *
     * @throws NotFoundHttpException the actor does not manage this person
     * @throws AccountsProblem consent_tick_required (422), consent_text_changed (409): a dependant
     * @throws AuthProblem consent_required (422): the own person
     */
    public function handle(User $actor, string $personId, array $ticks, array $versions, string $shownLocale): array
    {
        if ($this->guard->authorize($actor, $personId, Scope::Manage) === PersonBasis::Own) {
            return $this->ownTicks->handle($actor, $personId, $ticks, $versions, $shownLocale, 'reconsent', $this->context->deviceSessionId());
        }

        return DB::transaction(function () use ($actor, $personId, $ticks, $versions, $shownLocale): array {
            // The person row lock: a renewal and a withdrawal of the same person never both read the old state.
            $this->guard->lock($personId);
            $this->guard->authorize($actor, $personId, Scope::Manage);
            // And the texts: none is published while this answer is written.
            $this->status->hold();

            $current = $this->status->shown($shownLocale);
            if (! ConsentStatus::hasRequired($current)) {
                throw new AccountsProblem('consent_text_changed', 409, 'versions');
            }
            // A text the page did not show (the optional one, answered already in its latest version) is left as it is.
            $asked = $current->filter(fn (ConsentDocument $doc, string $key): bool => $doc->is_required || array_key_exists($key, $versions));
            foreach ($asked as $key => $doc) {
                if ((int) ($versions[$key] ?? 0) !== $doc->version) {
                    throw new AccountsProblem('consent_text_changed', 409, 'versions');
                }
                if ($doc->is_required && ($ticks[$key] ?? false) !== true) {
                    throw new AccountsProblem('consent_tick_required', 422, 'ticks');
                }
            }

            $takesBack = $this->status->stateOf($personId, 'signup_required') === 'withdrawn';
            $written = $this->listening->during($personId, fn (): array => array_values($asked->map(fn (ConsentDocument $doc, string $key): ConsentRecord => $this->record
                ->handle($personId, $doc, ($ticks[$key] ?? false) === true ? 'given' : 'withdrawn', 'in_app_tick', 'reconsent', $actor))->all()));
            if ($takesBack) {
                $this->deletions->cancel($actor, $personId);
            }

            return $written;
        }, 2);
    }
}
