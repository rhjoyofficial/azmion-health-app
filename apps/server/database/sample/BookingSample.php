<?php

declare(strict_types=1);

namespace Database\Sample;

use App\Core\Audit\AuditContext;
use App\Core\Database\Casts\PgArray;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Http\ETag;
use App\Core\Sample\SampleTally;
use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\GiveConsultConsent;
use App\Modules\Booking\Actions\Booking\BookConsult;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Actions\Booking\MoveBooking;
use App\Modules\Booking\Actions\Danger\CheckDangerSigns;
use App\Modules\Booking\Actions\Intake\SaveIntake;
use App\Modules\Booking\Jobs\TellPatientsDoctorIsOutJob;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Support\BookingNumber;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Booking\Support\PaidBy;
use App\Modules\Booking\Support\RefundRule;
use App\Modules\Booking\Support\RuleSnapshot;
use App\Modules\Booking\Support\TimeOrder;
use App\Modules\Booking\Support\UpcomingBookings;
use App\Modules\Calls\Actions\MoveConsult;
use App\Modules\Calls\Actions\OpenConsult;
use App\Modules\Doctors\Actions\Schedule\AddScheduleException;
use App\Modules\Doctors\Contracts\SlotOffer;
use App\Modules\Doctors\Enums\ExceptionKind;
use App\Modules\Doctors\Support\FreeSlots;
use App\Modules\Payments\Contracts\FeeLookup;
use App\Modules\Payments\Contracts\FeeQuote;
use App\Modules\Support\Actions\DangerSignsNow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The sample bookings (plan-WP-12, "Sample data", decision 47): they need the logins, the doctors with their free times and the
 * published danger signs, and at a reset they go before all of these. Only VaultSample comes after them, and goes before them.
 *
 * - What is still to come is made by the real Actions, so it is what a patient would have made: PAT, the child and the two people
 *   CG looks after. What is over, and the 26 rows that fill two pages of the office on the seed day, are rows: no Action books
 *   a time that has passed.
 * - A person who has a booking gets no more, so a second seed adds nothing. Fresh days come with a reset and a seed.
 * - No recording: nobody's voice, and no sound that could be taken for one. The answers in the forms say that they are samples.
 * - A reset takes the bookings of every sample PERSON, also those made on the pages since. The history and the consent to a
 *   consult go only while SampleRunner holds their door open.
 */
final class BookingSample extends SamplePart
{
    private const array TABLES = ['bookings', 'booking_status_history', 'booking_moves', 'consults', 'intake_forms', 'danger_sign_checks', 'consent_records', 'schedule_exceptions', 'slots'];

    /** The states with a time in the calendar of the doctor. */
    private const array KEEPS_TIME = ['confirmed', 'completed'];

    /** The doctors of the office rows. DUT, SUP and the colleagues with a duty shift are left out: a shift keeps its hours free. */
    private const array OFFICE_DOCTORS = [1, 8, 9, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20];

    private const int CANCELLED_WITH = 8;

    private const int OFFICE_CANCELS_WITH = 9;

    private const int CANNOT_COME = 17;

    /** So long the unpaid one keeps its time: the ten minutes of a real hold are over before somebody has looked at it. */
    private const int UNPAID_HOURS = 24;

    private const array ANSWERS = [
        'problem' => 'নমুনা উত্তর: কয়েক দিন ধরে বিকেলে মাথা ধরে। এটি পরীক্ষার লেখা, কারও আসল সমস্যা নয়।',
        'since' => 'days',
        'medicines' => 'নমুনা উত্তর: কোনো ওষুধ খাচ্ছি না।',
        'question' => 'নমুনা উত্তর: কতটা পানি খাওয়া ভালো?',
    ];

    protected function write(SampleTally $tally): void
    {
        $before = self::counts();
        [$pat, $cg, $ops] = array_map(fn (string $code): User => User::query()->where('email', LoginsSample::email($code))->where('is_sample', true)->sole(), ['PAT', 'CG', 'OPS']);
        $child = (string) DB::table('persons')->where('display_name', LoginsSample::DEPENDANT)->where('is_sample', true)->value('id');

        $this->ofPatient($pat, $ops);
        $this->ofChild($pat, $child, $ops);
        $this->ofCaregiver($cg);
        $this->ofOffice();

        foreach (self::counts() as $table => $count) {
            if ($count > $before[$table]) {
                $tally->add($table, $count - $before[$table]);
            }
        }
    }

    /** PAT: one that is over, one to come, one PAT cancelled, one whose doctor cannot come, one unpaid. */
    private function ofPatient(User $pat, User $ops): void
    {
        $person = $this->withoutBooking(self::personOf($pat));
        if ($person === null) {
            return;
        }
        $this->over($pat, $person, 2, 4, '11:00');
        $this->fillIn($pat, $this->booked($pat, $person, 1, 2));

        $cancelled = $this->booked($pat, $person, self::CANCELLED_WITH, 4);
        $share = RefundRule::patientCancels($cancelled, [], $this->clock->now(), false)->bp;
        app(CancelBooking::class)->handle($cancelled->id, CancelBy::side($pat, $share, null, self::version($cancelled)));

        $this->doctorCannotCome($this->booked($pat, $person, self::CANNOT_COME, 4), $ops);
        $this->unpaid($pat, $person, 3, 3);
    }

    /** The child, booked by its parent: one that is over, one to come, one the office cancelled. */
    private function ofChild(User $parent, string $childId, User $ops): void
    {
        $person = $this->withoutBooking($childId);
        if ($person === null) {
            return;
        }
        $this->over($parent, $person, 3, 6, '18:00');
        $this->fillIn($parent, $this->booked($parent, $person, 2, 2));
        $cancelled = $this->booked($parent, $person, self::OFFICE_CANCELS_WITH, 3);
        app(CancelBooking::class)->handle($cancelled->id, CancelBy::office($ops, true, null, 'Sample: the family asked us on the phone to cancel.', self::version($cancelled)));
    }

    /**
     * CG: an own consult that was moved once, and one booked for the other person CG looks after. The link to that person was agreed
     * to on the older text, so CG sees the booking and hears why the form is closed (LoginsSample).
     */
    private function ofCaregiver(User $cg): void
    {
        $own = $this->withoutBooking(self::personOf($cg));
        if ($own !== null) {
            $booking = $this->booked($cg, $own, 1, 4);
            $this->fillIn($cg, $booking);
            $later = $this->freeTime($own, 1, 6);
            $this->asNewRequest();
            app(MoveBooking::class)->handle($cg, $own, $booking->id, $later->slotId, self::version($booking));
        }
        $fad = $this->withoutBooking((string) DB::table('persons as p')->join('users as u', 'u.id', '=', 'p.user_id')->where('u.email', LoginsSample::email('FAD'))->value('p.id'));
        if ($fad !== null) {
            $this->booked($cg, $fad, 3, 5, mayPay: false);
        }
    }

    /** Two consults of today with each of 13 doctors, for people who cannot sign in: more than one page of the office list. */
    private function ofOffice(): void
    {
        $n = 0;
        foreach (['08:00', '08:30'] as $time) {
            foreach (self::OFFICE_DOCTORS as $doctor) {
                $n++;
                $patient = DB::table('persons as p')->join('users as u', 'u.id', '=', 'p.user_id')->where('u.email', PeopleSample::patientEmail($n))->first(['p.id', 'p.user_id'])
                    ?? throw new RuntimeException('BookingSample needs the sample patients: PeopleSample must run first.');
                if ($this->withoutBooking($patient->id) !== null) {
                    $status = [5 => 'cancelled', 11 => 'expired', 17 => 'cancelled', 23 => 'expired'][$n] ?? 'confirmed';
                    $this->row($patient->user_id, $patient->id, false, $doctor, $this->today($time), $status);
                }
            }
        }
    }

    /**
     * A booked time to come: the danger question, the time and the payment, as on the pages.
     *
     * @param  bool  $mayPay  false: whoever books may not say yes to the consult yet, so this one stands without money
     */
    private function booked(User $booker, string $personId, int $doctor, int $inDays, bool $mayPay = true): Booking
    {
        $booking = $this->held($booker, $personId, $doctor, $inDays);
        $till = app(PracticeTill::class);
        $mayPay && $till->isOpen() ? $till->pay($booker, $booking) : app(ConfirmBooking::class)->handle($booking->id, PaidBy::free(), $booker);

        return $booking->refresh();
    }

    private function held(User $booker, string $personId, int $doctor, int $inDays): Booking
    {
        $this->asNewRequest();
        $signs = app(DangerSignsNow::class)->version();
        $check = $signs === null ? null : app(CheckDangerSigns::class)->handle($booker, $personId, $signs, [])->checkId;
        $time = $this->freeTime($personId, $doctor, $inDays);

        return app(BookConsult::class)->handle($booker, $personId, new TimeOrder($time->slotId, 'video', $this->fee($time->doctorId, $time->specialityId)->feeTaka, $check));
    }

    /**
     * For MoneySample: a time next week, held for a day and still to be paid. Null when this patient has a booking already. A row like
     * those of the office: these patients cannot sign in, so they never agreed to the texts a booking asks for, and a reset keeps such a yes.
     */
    public function toPay(User $patient, int $n): ?Booking
    {
        $person = $this->withoutBooking(self::personOf($patient));
        if ($person === null) {
            return null;
        }
        $id = $this->row($patient->id, $person, false, self::OFFICE_DOCTORS[$n % count(self::OFFICE_DOCTORS)], $this->today('08:00')->addDays(7), 'pending_payment');

        return $this->holdForADay(Booking::query()->findOrFail($id));
    }

    /** Its time is held for a day instead of ten minutes; then the job of every minute lets it go like any other. */
    private function unpaid(User $booker, string $personId, int $doctor, int $inDays): Booking
    {
        return $this->holdForADay($this->held($booker, $personId, $doctor, $inDays));
    }

    private function holdForADay(Booking $booking): Booking
    {
        $until = $this->clock->now()->addHours(self::UNPAID_HOURS);
        DB::table('bookings')->where('id', $booking->id)->update(['pay_by' => $until]);
        DB::table('slots')->where('id', $booking->slot_id)->where('status', 'held')->update(['hold_expires_at' => $until]);

        return $booking->refresh();
    }

    /** Leave over the whole day, written by the office, and the news to the patient, who has not answered yet. */
    private function doctorCannotCome(Booking $booking, User $ops): void
    {
        $day = DhakaTime::date(CarbonImmutable::parse($booking->scheduled_start));
        app(AddScheduleException::class)->handle((string) $booking->doctor_id, [
            'kind' => ExceptionKind::Leave, 'starts_at' => DhakaTime::dayStart($day), 'ends_at' => DhakaTime::dayEnd($day),
            'note' => 'Sample: away for the day', 'slot_minutes' => null, 'modes' => null, 'speciality_id' => null,
        ], $ops);
        app()->call([new TellPatientsDoctorIsOutJob([(string) $booking->slot_id]), 'handle']);
    }

    private function fillIn(User $writer, Booking $booking): void
    {
        $this->asNewRequest();
        app(SaveIntake::class)->handle($writer, $booking->person_id, $booking->id, self::ANSWERS, null);
    }

    /** A consult that took place: consent, form, call and close, days ago. */
    private function over(User $booker, string $personId, int $doctor, int $daysAgo, string $time): void
    {
        $start = $this->today($time)->subDays($daysAgo);
        $id = $this->row($booker->id, $personId, self::personOf($booker) !== $personId, $doctor, $start, 'completed');
        $filled = $start->subDay();
        $template = DB::table('intake_form_templates')->where('status', 'published')->whereNull('speciality_id')->orderByDesc('version')->value('id');
        IntakeForm::query()->create([
            'booking_id' => $id, 'template_id' => $template, 'answers_enc' => self::ANSWERS, 'submitted_by' => $booker->id,
            'submitted_at' => $filled, 'created_at' => $filled, 'updated_at' => $filled,
        ]);

        $consult = DB::table('consults')->where('booking_id', $id);
        $consent = DB::table('consent_records')->insertGetId([
            'person_id' => $personId, 'given_by_user_id' => $booker->id, 'method' => 'in_app_tick', 'action' => 'given', 'context' => 'consult',
            'consent_document_id' => app(GiveConsultConsent::class)->text('bn')?->getKey() ?? throw new RuntimeException('BookingSample needs the consent text: db:seed must run first.'),
            'consult_id' => $consult->value('id'), 'recorded_at' => self::text($start->subMinutes(5)),
        ]);
        // Closed by the doctor, who says why there is no prescription (plan-WP-17 decision 24).
        $closed = [
            'closed_by' => DB::table('doctors')->where('id', $this->doctorId($doctor))->value('user_id'),
            'close_reason_enc' => Crypt::encryptString('Sample: advice was enough.'),
        ];
        // One step at a time: the guard of the table lets a consult go forward only.
        foreach ([
            ['consent_record_id' => $consent],
            ['status' => 'in_progress', 'started_at' => $start],
            ['status' => 'ended', 'ended_at' => $start->addMinutes(12), 'video_seconds' => 720],
            ['status' => 'closed', 'closed_at' => $start->addMinutes(15), 'checklist_done_at' => $start->addMinutes(15), 'close_kind' => 'no_prescription', ...$closed],
        ] as $step) {
            $consult->clone()->update([...$step, 'updated_at' => $start->addMinutes(15)]);
        }
    }

    /**
     * A booking as a row, for a time no Action would sell. Booked two days before its start, or two days ago.
     *
     * @param  'pending_payment'|'confirmed'|'completed'|'cancelled'|'expired'  $status
     */
    private function row(string $bookerId, string $personId, bool $actingFor, int $doctor, CarbonImmutable $start, string $status): string
    {
        $now = $this->clock->now();
        $doctorId = $this->doctorId($doctor);
        $specialityId = (string) DB::table('doctor_specialities')->where('doctor_id', $doctorId)->where('is_primary', true)->value('speciality_id');
        $bookedAt = $start->min($now)->subDays(2);
        $payBy = $bookedAt->addMinutes(app(SettingsService::class)->int('booking.hold_minutes'));
        $fee = $this->fee($doctorId, $specialityId);

        $slotId = DB::table('slots')->insertGetId([
            'doctor_id' => $doctorId, 'speciality_id' => $specialityId, 'starts_at' => $start, 'ends_at' => $start->addMinutes(15), 'modes' => self::textArray(['video', 'audio']),
            // No time of the plan: once it is let go, nobody can book it.
            'status' => 'held', 'hold_expires_at' => $payBy, 'release_to' => 'void',
        ]);
        $booking = Booking::query()->create([
            'number' => app(BookingNumber::class)->next(), 'person_id' => $personId, 'booked_by_user_id' => $bookerId, 'acting_for' => $actingFor,
            'kind' => 'scheduled', 'mode' => 'video', 'label' => 'first', 'speciality_id' => $specialityId, 'doctor_id' => $doctorId, 'slot_id' => $slotId,
            'scheduled_start' => $start, 'status' => 'pending_payment', 'pay_by' => $payBy, 'fee_taka' => $fee->feeTaka, 'fee_schedule_id' => $fee->feeScheduleId,
            'platform_fee_bp' => $fee->platformFeeBp, 'rules' => RuleSnapshot::now(app(SettingsService::class), $specialityId)->toArray(),
            'danger_check_id' => $this->clearCheck($bookerId, $personId, $bookedAt), 'upazila_id' => DB::table('persons')->where('id', $personId)->value('upazila_id'),
            'created_at' => $bookedAt, 'updated_at' => $bookedAt,
        ]);
        app(OpenConsult::class)->handle($booking->id, $personId, $doctorId, $specialityId, 'scheduled', 'video', 'first');

        $this->steps($booking, $bookerId, $bookedAt, match ($status) {
            'pending_payment' => [],
            'expired' => [['expired', 'hold_ran_out', $payBy]],
            'cancelled' => [['confirmed', 'practice', $bookedAt->addMinutes(3)], ['cancelled', 'patient_cancel', $bookedAt->addHours(5)]],
            'completed' => [['confirmed', 'practice', $bookedAt->addMinutes(3)], ['completed', 'closed', $start->addMinutes(15)]],
            'confirmed' => [['confirmed', 'practice', $bookedAt->addMinutes(3)]],
        });
        if ($status === 'cancelled') {
            $at = $bookedAt->addHours(5);
            $share = RefundRule::patientCancels($booking, [], $at, false);
            DB::table('bookings')->where('id', $booking->id)->update([
                'cancelled_at' => $at, 'cancelled_by' => $bookerId, 'refund_bp' => $share->bp, 'refund_reason' => $share->reason->value, 'refund_decided_at' => $at,
            ]);
        }

        return $booking->id;
    }

    /**
     * The way of a booking through its states: the row, its history, its time and its consult.
     *
     * @param  list<array{0: string, 1: string, 2: CarbonImmutable}>  $steps  state, reason, when
     */
    private function steps(Booking $booking, string $bookerId, CarbonImmutable $bookedAt, array $steps): void
    {
        $history = fn (?string $from, string $to, ?string $reason, CarbonImmutable $at, ?string $by) => DB::table('booking_status_history')->insert([
            'booking_id' => $booking->id, 'from_status' => $from, 'to_status' => $to, 'changed_by' => $by, 'reason' => $reason, 'changed_at' => $at,
        ]);
        $history(null, 'pending_payment', null, $bookedAt, $bookerId);
        $from = 'pending_payment';
        $slot = DB::table('slots')->where('id', $booking->slot_id);
        foreach ($steps as [$to, $reason, $at]) {
            DB::table('bookings')->where('id', $booking->id)->update(['status' => $to, 'updated_at' => $at]);
            $history($from, $to, $reason, $at, in_array($to, ['expired', 'completed'], true) ? null : $bookerId);
            if ($to === 'confirmed') {
                $slot->clone()->update(['status' => 'booked', 'booking_id' => $booking->id, 'hold_expires_at' => null]);
                app(MoveConsult::class)->handle($booking->id, 'waiting');
            } elseif (! in_array($to, self::KEEPS_TIME, true)) {
                $slot->clone()->update(['status' => 'open', 'booking_id' => null, 'hold_expires_at' => null]);
            }
            if ($to === 'cancelled') {
                app(MoveConsult::class)->handle($booking->id, 'cancelled');
            }
            $from = $to;
        }
    }

    private function clearCheck(string $userId, string $personId, CarbonImmutable $at): ?string
    {
        $signs = app(DangerSignsNow::class)->version();

        return $signs === null ? null : DangerSignCheck::query()->create([
            'person_id' => $personId, 'checked_by_user_id' => $userId, 'context' => 'booking', 'rule_set_id' => $signs, 'ticked_sign_ids' => [],
            'outcome' => 'clear', 'created_at' => $at->subMinute(), 'updated_at' => $at->subMinute(),
        ])->id;
    }

    /** The first free time of this doctor from so many days on that does not clash with another consult of the person. */
    private function freeTime(string $personId, int $doctor, int $inDays): SlotOffer
    {
        $from = DhakaTime::dayStart(DhakaTime::date($this->clock->now()->addDays($inDays)));
        foreach (app(FreeSlots::class)->of($this->doctorId($doctor), $from, $from->addDays(21), 'video') as $offer) {
            if (! app(UpcomingBookings::class)->clashes($personId, $offer->slotId)) {
                return $offer;
            }
        }

        throw new RuntimeException(sprintf('BookingSample found no free time with sample doctor %d: DoctorsSample must run first.', $doctor));
    }

    private function fee(string $doctorId, string $specialityId): FeeQuote
    {
        return app(FeeLookup::class)->for($doctorId, $specialityId, 'scheduled', 'video', $this->clock->now())
            ?? throw new RuntimeException('BookingSample needs the sample prices: CatalogueSample must run first.');
    }

    private function doctorId(int $n): string
    {
        $id = DB::table('doctors')->where('bmdc_number', sprintf('SAMPLE-%04d', $n))->value('id');

        return is_string($id) ? $id : throw new RuntimeException('BookingSample needs the 20 sample doctors: PeopleSample must run first.');
    }

    private function today(string $time): CarbonImmutable
    {
        return DhakaTime::fromDhaka(DhakaTime::date($this->clock->now())." {$time}");
    }

    private static function personOf(User $user): string
    {
        return (string) DB::table('persons')->where('user_id', $user->id)->value('id');
    }

    private function withoutBooking(string $personId): ?string
    {
        return $personId === '' || DB::table('bookings')->where('person_id', $personId)->exists() ? null : $personId;
    }

    private static function version(Booking $booking): string
    {
        return (string) ETag::of('bookings', $booking->id);
    }

    private static function text(CarbonImmutable $moment): string
    {
        return $moment->format('Y-m-d H:i:s.uP');
    }

    /** One request acts for one person; a seed is one process that acts for several, one after the other. */
    private function asNewRequest(): void
    {
        app(AuditContext::class)->setActingForPersonId(null);
    }

    /** @return array<string, int> */
    private static function counts(): array
    {
        return array_combine(self::TABLES, array_map(fn (string $table): int => DB::table($table)->count(), self::TABLES));
    }

    protected function remove(SampleTally $tally): void
    {
        $persons = DB::table('persons')->where('is_sample', true)->pluck('id')->all();
        $this->assertNoRealPatient($persons);

        $ids = array_values(DB::table('bookings')->whereIn('person_id', $persons)->pluck('id')->map(strval(...))->all());
        $ofBookings = fn (Builder $q): Builder => $q->whereIn('booking_id', $ids);
        $this->letTimesGo($ids);
        $this->delete($tally, 'booking_moves', $ofBookings);
        $this->delete($tally, 'booking_status_history', $ofBookings);
        $files = DB::table('voice_notes')->whereIn('booking_id', $ids)->pluck('file_id')->all();
        $this->delete($tally, 'voice_notes', $ofBookings);
        // The sound before its row, so that nothing stays in the storage without a name.
        foreach (StoredFile::query()->whereIn('id', $files)->orderBy('id')->get() as $file) {
            app(FileStore::class)->delete($file, 'sample data removed');
        }
        $this->delete($tally, 'files', fn (Builder $q) => $q->whereIn('id', $files));
        $this->delete($tally, 'intake_forms', $ofBookings);
        $this->deleteConsults($tally, $ids);
        $this->delete($tally, 'bookings', fn (Builder $q) => $q->whereIn('id', $ids));
        $this->delete($tally, 'danger_sign_checks', fn (Builder $q) => $q->whereIn('person_id', $persons));
    }

    /**
     * What a real person booked is never sample data, and it keeps its doctor.
     *
     * @param  array<array-key, mixed>  $samplePersons
     */
    private function assertNoRealPatient(array $samplePersons): void
    {
        $count = DB::table('bookings as b')->join('doctors as d', 'd.id', '=', 'b.doctor_id')->where('d.is_sample', true)->whereNotIn('b.person_id', $samplePersons)->count();
        if ($count > 0) {
            throw new RuntimeException(sprintf('Nothing was removed: %d %s of people who are not sample data %s with a sample doctor, and a reset never touches those people. '
                .'On a local machine, start with an empty database instead (migrate:fresh, db:seed, sample:seed).', $count, $count === 1 ? 'booking' : 'bookings', $count === 1 ? 'is' : 'are'));
        }
    }

    /**
     * A taken time names its booking, so it is let go first, and for that the booking has to leave the live states.
     *
     * @param  list<string>  $bookingIds
     */
    private function letTimesGo(array $bookingIds): void
    {
        $slots = DB::table('bookings')->whereIn('id', $bookingIds)->whereNotNull('slot_id')->pluck('slot_id')->all();
        DB::table('bookings')->whereIn('id', $bookingIds)->update(['status' => 'cancelled']);
        DB::table('slots')->whereIn('status', ['held', 'booked'])
            ->where(fn (Builder $q) => $q->whereIn('booking_id', $bookingIds)->orWhere(fn (Builder $held) => $held->whereNull('booking_id')->whereIn('id', $slots)
                // Held again by somebody else since this booking let it go.
                ->whereNotExists(fn (Builder $other) => $other->from('bookings as b')->whereColumn('b.slot_id', 'slots.id')->whereNotIn('b.id', $bookingIds)->where('b.status', 'pending_payment'))))
            ->update(['status' => 'open', 'booking_id' => null, 'hold_expires_at' => null]);
    }

    /**
     * A consult and the consent to it name each other, so both go in one statement (migration 2026_12_24_012030).
     *
     * @param  list<string>  $bookingIds
     */
    private function deleteConsults(SampleTally $tally, array $bookingIds): void
    {
        $consults = array_values(DB::table('consults')->whereIn('booking_id', $bookingIds)->pluck('id')->map(strval(...))->all());
        // What the AI made of a sample visit goes first (the lines go with their draft): a consult that has it cannot be deleted.
        $this->delete($tally, 'ai_drafts', fn (Builder $q) => $q->whereIn('consult_id', $consults));
        $this->delete($tally, 'ai_jobs', fn (Builder $q) => $q->whereIn('consult_id', $consults));
        $removed = DB::selectOne(<<<'SQL'
            WITH consult AS (DELETE FROM consults WHERE id = ANY (?::uuid[]) RETURNING id),
                 yes AS (DELETE FROM consent_records WHERE consult_id = ANY (?::uuid[]) RETURNING id)
            SELECT (SELECT count(*) FROM consult) AS consults, (SELECT count(*) FROM yes) AS yes
            SQL, [PgArray::literal($consults), PgArray::literal($consults)]);
        foreach (['consults' => (int) $removed->consults, 'consent_records' => (int) $removed->yes] as $table => $count) {
            if ($count > 0) {
                $tally->add($table, $count);
            }
        }
    }
}
