<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\AiListeningStatus;
use App\Modules\Accounts\Actions\Consent\DeletionOnWithdrawal;
use App\Modules\Accounts\Actions\Consent\RecordConsent;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Writes the sign-up and re-consent ticks (FR-ACC-06, 08, plan-WP-07 decisions 33, 36): one append-only
 * `consent_records` row per sign-up document, `given` or `withdrawn`, pinned to the exact
 * document the page showed (key, version and language: the version the browser sends must be the current one, and the
 * language is the one it showed, so a person never agrees to a text they did not see). The required tick refused = 422 `consent_required`. Clears `users.consent_check_due`.
 * Every row goes through the one writer, `Consent\RecordConsent` (plan-WP-08 decision 23).
 */
final class RecordConsentTicks
{
    public function __construct(
        private readonly ConsentStatus $status,
        private readonly Clock $clock,
        private readonly RecordConsent $record,
        private readonly AiListeningStatus $listening,
        private readonly DeletionOnWithdrawal $deletions,
        private readonly PersonGuard $guard,
    ) {}

    /**
     * @param  array<string, mixed>  $ticks  document key => bool
     * @param  array<string, mixed>  $versions  document key => the version the page showed
     * @param  string  $shownLocale  the language of the texts the page showed
     * @param  'signup'|'reconsent'  $context
     * @param  string|null  $codeId  the code that the person read out to a health worker (plan-WP-24 decision 27); null: they ticked on a page of their own
     * @return list<ConsentRecord> the rows written
     *
     * @throws AuthProblem consent_required
     */
    public function handle(User $user, string $personId, array $ticks, array $versions, string $shownLocale, string $context, ?string $deviceSessionId, ?string $codeId = null): array
    {
        return DB::transaction(function () use ($user, $personId, $ticks, $versions, $shownLocale, $context, $deviceSessionId, $codeId): array {
            // The person row first, as WithdrawConsent does: a withdrawal at the same moment is before or after this answer,
            // never in between, so the consent, the flag and the deletion request always agree. Then the texts: a version
            // published at the same moment is before this answer (refused below) or after it (its job sets the flag again).
            $this->guard->lock($personId);
            $this->status->hold();
            $current = $this->asked($ticks, $versions, $shownLocale);
            $now = $this->clock->now();
            // Accepting the required tick again after withdrawing it takes the deletion request of that withdrawal back
            // (plan-WP-08 decision 24), in this transaction.
            $takesBack = ($ticks['signup_required'] ?? false) === true && $current->has('signup_required')
                && $this->status->stateOf($personId, 'signup_required') === 'withdrawn';
            $written = $this->listening->during($personId, fn (): array => array_values($current->map(fn (ConsentDocument $doc, string $key): ConsentRecord => $this->record
                ->handle($personId, $doc, ($ticks[$key] ?? false) === true ? 'given' : 'withdrawn', $codeId === null ? 'in_app_tick' : 'patient_otp', $context, $user, proofRef: $codeId, deviceSessionId: $deviceSessionId))->all()));
            if ($takesBack) {
                $this->deletions->cancel($user, $personId);
            }
            DB::table('users')->where('id', $user->id)->update(['consent_check_due' => false, 'updated_at' => $now->format('Y-m-d H:i:s.uP')]);

            return $written;
        }, 2);
    }

    /**
     * The texts the page asked about, each in the version it showed and the required one ticked.
     *
     * @param  array<string, mixed>  $ticks
     * @param  array<string, mixed>  $versions
     * @return Collection<string, ConsentDocument>
     *
     * @throws AuthProblem consent_required
     */
    private function asked(array $ticks, array $versions, string $shownLocale): Collection
    {
        $current = $this->status->shown($shownLocale);
        if (! ConsentStatus::hasRequired($current)) {
            throw new AuthProblem('consent_required', 422);
        }
        // A document the page did not show (an optional one already accepted at its latest version) is left as it is.
        $asked = $current->filter(fn (ConsentDocument $doc, string $key): bool => $doc->is_required || array_key_exists($key, $versions));
        foreach ($asked as $key => $doc) {
            if ((int) ($versions[$key] ?? 0) !== $doc->version || ($doc->is_required && ($ticks[$key] ?? false) !== true)) {
                throw new AuthProblem('consent_required', 422);
            }
        }

        return $asked;
    }
}
