<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Consent;

use App\Models\User;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Calls\Actions\NameConsent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The yes of a patient to a consult that a doctor heard in the call (RL-16 d, plan-WP-16 decision 24), and the word of taking it back
 * while the call runs. Only the Calls module asks here; it holds the locks of the person, the booking and the consult, and it has seen
 * that the recording runs.
 *
 * The giver is the login of the patient, or a manager of the family: whoever has neither cannot say yes by voice.
 */
final class HearConsultConsent
{
    public function __construct(private readonly PersonAccess $access, private readonly RecordConsent $record, private readonly NameConsent $nameConsent) {}

    /**
     * Whose yes the doctor hears. A manager must be there; the patient themself may sit beside whoever holds the phone, so without a
     * manager in the room it is the patient's own login.
     *
     * @param  Collection<int, User>  $there  who is in the room on the patient's side
     * @param  bool  $needsAdult  a child never says yes for itself
     */
    public function giver(string $personId, Collection $there, bool $needsAdult): ?User
    {
        $manages = fn (User $one): bool => $this->access->basis($one, $personId, Scope::Manage) === PersonBasis::FamilyManager;
        $isOwn = fn (User $one): bool => $this->access->basis($one, $personId, Scope::Manage) === PersonBasis::Own;
        if ($needsAdult) {
            return $there->first($manages);
        }

        return $there->first($isOwn) ?? $there->first($manages) ?? $this->ownLogin($personId, $isOwn);
    }

    /**
     * Writes the evidence and names it on the consult.
     *
     * @param  int  $offsetMs  from where on the question and the yes are to be heard in the recording
     *
     * @throws AccountsProblem consent_text_missing, consult_already_begun (409)
     */
    public function given(User $giver, string $personId, string $consultId, string $doctorId, int $offsetMs): ConsentRecord
    {
        $this->assertInside();
        $text = $this->text((string) $giver->locale) ?? throw new AccountsProblem('consent_text_missing', 409);
        $record = $this->record->handle($personId, $text, 'given', 'doctor_verbal', 'consult', $giver, consultId: $consultId, recordingOffsetMs: $offsetMs, heardByDoctorId: $doctorId);
        if (! $this->nameConsent->handle($consultId, $personId, $record->id)) {
            throw new AccountsProblem('consult_already_begun', 409);
        }

        return $record;
    }

    /**
     * Taken back by somebody who may say yes for the person, with the button of the page.
     *
     * @return ConsentRecord|null null: this login may not speak for the person, or there is no text to name; the call ends all the same
     */
    public function takenBack(User $by, string $personId, string $consultId): ?ConsentRecord
    {
        $this->assertInside();
        $method = match (true) {
            in_array($this->access->basis($by, $personId, Scope::Manage), [PersonBasis::Own, PersonBasis::FamilyManager], true) => 'in_app_tick',
            $this->access->basis($by, $personId, Scope::ConsultOnBehalf) === PersonBasis::Caregiver => 'caregiver_on_behalf',
            default => null,
        };
        $text = $method === null ? null : $this->text((string) $by->locale);

        return $method === null || $text === null ? null : $this->record->handle($personId, $text, 'withdrawn', $method, 'consult', $by, consultId: $consultId);
    }

    /**
     * Taken back by voice: the doctor heard it, and it is on the recording.
     *
     * @return ConsentRecord|null null: there is no text to name
     */
    public function heardBack(User $giver, string $personId, string $consultId, string $doctorId, int $offsetMs): ?ConsentRecord
    {
        $this->assertInside();
        $text = $this->text((string) $giver->locale);

        return $text === null ? null : $this->record->handle($personId, $text, 'withdrawn', 'doctor_verbal', 'consult', $giver, consultId: $consultId, recordingOffsetMs: $offsetMs, heardByDoctorId: $doctorId);
    }

    /** The published text in the language of the giver, or in Bangla: the words were spoken, not read. It cannot be retired before the commit. */
    private function text(string $locale): ?ConsentDocument
    {
        $texts = ConsentDocument::query()->where('key', GiveConsultConsent::KEY)->where('status', 'published')->orderBy('locale')->sharedLock()->get();

        return $texts->firstWhere('locale', $locale) ?? $texts->first();
    }

    /** @param  callable(User): bool  $isOwn */
    private function ownLogin(string $personId, callable $isOwn): ?User
    {
        $login = DB::table('persons')->where('id', $personId)->value('user_id');
        $user = is_string($login) ? User::query()->where('status', 'active')->find($login) : null;

        return $user !== null && $isOwn($user) ? $user : null;
    }

    private function assertInside(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('a consent by voice is written inside the transaction of the call');
        }
    }
}
