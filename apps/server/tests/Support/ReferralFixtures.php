<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Actions\Referrals\AnswerReferral;
use App\Modules\Booking\Models\Referral;
use App\Modules\Calls\Models\Consult;
use Illuminate\Support\Facades\DB;

/** Referrals for the tests of plan-WP-12c: a consult that is over, and what its doctor asked for. */
final class ReferralFixtures
{
    public const string REASON = 'Pain in the chest on the stairs. Please look at the heart.';

    /** A consult of this person with this doctor that is over, past the call. Its id. */
    public static function over(User $user, Person $person, string $doctorId, string $start = '2027-01-14 09:00', string $status = 'closed'): string
    {
        $at = DhakaTime::fromDhaka($start);
        $booking = OfficeFixtures::row($person->id, $user->id, $doctorId, 'completed', $start);
        $consent = ConsentRecord::factory()->create(['person_id' => $person->id, 'given_by_user_id' => $user->id]);

        return Consult::factory()->create([
            'booking_id' => $booking->id, 'status' => $status, 'consent_record_id' => $consent->id, 'started_at' => $at, 'ended_at' => $at->addMinutes(20), 'service_outcome' => 'enough',
            ...($status === 'closed' ? ['closed_at' => $at->addMinutes(30), 'close_kind' => 'no_prescription', 'close_reason_enc' => 'Advice only', 'checklist_done_at' => $at->addMinutes(25),
                'closed_by' => DB::table('doctors')->where('id', $doctorId)->value('user_id')] : []),
        ])->id;
    }

    /** What the doctor of this consult asked for and nobody has answered yet, to this doctor. @param  array<string, mixed>  $values */
    public static function waits(string $consultId, ?string $toDoctorId, array $values = []): Referral
    {
        return Referral::factory()->create([
            'from_consult_id' => $consultId, 'from_doctor_id' => DB::table('consults')->where('id', $consultId)->value('doctor_id'),
            'to_doctor_id' => $toDoctorId, 'reason_enc' => self::REASON, 'expires_at' => now()->addDays(30), ...($toDoctorId === null ? [] : ['to_speciality_id' => null]), ...$values,
        ])->refresh();
    }

    /** The patient's side says yes, as the page sends it. */
    public static function yes(User $giver, string $personId, Referral $referral): Referral
    {
        app()->forgetScopedInstances();
        $answered = app(AnswerReferral::class)->yes($giver, $personId, $referral->id, 1, 'en');
        app()->forgetScopedInstances();

        return $answered->refresh();
    }

    /** @return array{0: string, 1: bool, 2: bool, 3: string|null} [status, names a consent, has a day of the answer, booking] */
    public static function state(Referral $referral): array
    {
        $row = DB::table('referrals')->where('id', $referral->id)->first(['status', 'consent_record_id', 'decided_at', 'booking_id']);

        return [$row->status, $row->consent_record_id !== null, $row->decided_at !== null, $row->booking_id];
    }

    /** The consents to referrals, oldest first. @return list<string> given or withdrawn */
    public static function consents(): array
    {
        return DB::table('consent_records')->where('context', 'referral')->orderBy('recorded_at')->orderBy('id')->pluck('action')->all();
    }
}
