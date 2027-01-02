<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Consent;

use App\Models\User;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Calls\Actions\NameConsent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The yes of a patient to one consult (FR-ACC-07, plan-WP-12 decision 25). How it was given comes from who gives it, never from
 * the browser: the person or a manager of the family ticks for themselves (`in_app_tick`); a caregiver may only with the scope
 * `consult_on_behalf`, and then the row says `caregiver_on_behalf`. A caregiver without it gets 404 and the page shows them no
 * tick: the patient says yes at the start of the call.
 *
 * Order of the locks: the person, the text, the consult.
 */
final class GiveConsultConsent
{
    public const string KEY = 'consult_consent';

    public function __construct(
        private readonly PersonGuard $guard,
        private readonly PersonAccess $access,
        private readonly RecordConsent $record,
        private readonly NameConsent $nameConsent,
    ) {}

    /** How this login would say yes for the person, or null when it may not: what the page asks before it shows the tick. */
    public function methodFor(User $viewer, string $personId): ?string
    {
        return match (true) {
            in_array($this->access->basis($viewer, $personId, Scope::Manage), [PersonBasis::Own, PersonBasis::FamilyManager], true) => 'in_app_tick',
            $this->access->basis($viewer, $personId, Scope::ConsultOnBehalf) === PersonBasis::Caregiver => 'caregiver_on_behalf',
            default => null,
        };
    }

    /** The published text in this language, or null: a language without one never falls back to words nobody read. */
    public function text(string $locale): ?ConsentDocument
    {
        return ConsentDocument::query()->where('key', self::KEY)->where('locale', $locale)->where('status', 'published')->first();
    }

    /**
     * @param  string  $shownLocale  the language of the text the page showed
     * @return string the id of the row of evidence
     *
     * @throws AccountsProblem consent_text_changed, consult_already_begun (409)
     * @throws NotFoundHttpException this login may not say yes for the person, or the consult is not theirs
     */
    public function handle(User $giver, string $personId, string $consultId, int $version, string $shownLocale): string
    {
        return $this->write($giver, $personId, $consultId, $version, $shownLocale, null);
    }

    /**
     * The same yes, read out as a code beside a health worker (plan-WP-24 decision 25): from the person or a manager of the family alone, by the
     * login whose phone got the code. The caller holds the code (HoldUsedCode) and has seen that it stands for this consult and this text.
     *
     * @throws AccountsProblem consent_text_changed, consult_already_begun (409)
     * @throws NotFoundHttpException this login may not say yes for the person, or the consult is not theirs
     */
    public function byCode(User $giver, string $personId, string $consultId, int $version, string $shownLocale, string $codeId): string
    {
        return $this->write($giver, $personId, $consultId, $version, $shownLocale, $codeId);
    }

    private function write(User $giver, string $personId, string $consultId, int $version, string $shownLocale, ?string $codeId): string
    {
        return DB::transaction(function () use ($giver, $personId, $consultId, $version, $shownLocale, $codeId): string {
            $this->guard->lock($personId);
            $method = $this->methodFor($giver, $personId);
            if ($method === null || ! Str::isUuid($consultId) || ($codeId !== null && $method !== 'in_app_tick')) {
                throw new NotFoundHttpException;
            }
            if (! $this->nameConsent->canStill($consultId, $personId)) {
                throw new AccountsProblem('consult_already_begun', 409);
            }
            // The text cannot be retired between this reading and the commit.
            $text = ConsentDocument::query()->where('key', self::KEY)->where('locale', $shownLocale)->where('status', 'published')->sharedLock()->first();
            if ($text === null || $text->version !== $version) {
                throw new AccountsProblem('consent_text_changed', 409, 'version');
            }
            $recordId = $this->record->handle($personId, $text, 'given', $codeId === null ? $method : 'patient_otp', 'consult', $giver, consultId: $consultId, proofRef: $codeId)->id;
            if (! $this->nameConsent->handle($consultId, $personId, $recordId)) {
                throw new AccountsProblem('consult_already_begun', 409);
            }

            return $recordId;
        }, 3);
    }
}
