<?php

declare(strict_types=1);

namespace Database\Sample;

use App\Core\Audit\AuditContext;
use App\Core\Ids\SystemActor;
use App\Core\Sample\SampleTally;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Actions\Roster\SetDoctorDutyRoles;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\ApprovalChecklist;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use App\Modules\Doctors\Support\OnboardingText;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;

/**
 * The sample doctors at work (plan-WP-11 decision 49), after PeopleSample: the 20 doctors get a weekly plan, free times made
 * by the real ReconcileSlots and the onboarding consent; the seed week gets two shifts a day; one doctor has an own price, one
 * a counter-offer to answer, one a renewal and one a profile change that wait. Five more people stand beside the 20: four
 * applications in their different states, and a doctor whose registration has ended.
 *
 * - The open swap requests are PeopleSample's, on its two shifts of the seed week.
 * - What a person changed since stays: a doctor with a plan, an offer or a renewal gets no second one, and an applicant
 *   that exists is left alone.
 */
final class DoctorsSample extends SamplePart
{
    public const string EMAIL_LIKE = 'applicant-%@sample.dorodi.invalid';

    /** [weekdays (1 = Monday), start, end, minutes of one consult], given out in turn. */
    private const array PLANS = [
        [[1, 3, 5], '17:00', '20:00', 15],
        [[2, 4, 6], '10:00', '12:00', 20],
        [[7, 1, 2, 3], '19:00', '21:00', 15],
    ];

    /** Doctor number => the duty role given to it. The evening duty doctor lends the evening shift its speciality. */
    private const array DUTY = ['morning' => [5, 'DUT'], 'morning_lead' => [6, 'SUP'], 'evening' => [7, 'DUT'], 'evening_lead' => [10, 'SUP']];

    private const int RENEWS = 8;

    private const int CHANGES_PROFILE = 12;

    private const int OWN_PRICE = 13;

    private const int TALKS_ABOUT_FEE = 14;

    /** Invented people. The number of the second one is that of doctor 10, written differently. */
    private const array APPLICANTS = [
        1 => ['Tahmina Akter Ruma', 'female', 'SAMPLE-0021', 'applied', 2],
        2 => ['Shafiqul Islam Bhuiyan', 'male', 'SAMPLE-00-10', 'applied', 1],
        3 => ['Farzana Haque Lipi', 'female', 'SAMPLE-0022', 'changes_requested', 4],
        4 => ['Mizanur Rahman Talukder', 'male', 'SAMPLE-0023', 'rejected', 6],
        5 => ['Rokeya Sultana Mukta', 'female', 'SAMPLE-0024', 'expired', 400],
    ];

    /** What a general practitioner sends in. */
    private const array DOCUMENTS = ['bmdc_registration', 'degree_certificate', 'nid', 'background'];

    private const string BIO = 'Sample doctor for testing.';

    public static function email(int $n): string
    {
        return sprintf('applicant-%04d@sample.dorodi.invalid', $n);
    }

    protected function write(SampleTally $tally): void
    {
        $now = $this->clock->now();
        $today = DhakaTime::date($now);
        $doctors = [];
        for ($n = 1; $n <= 20; $n++) {
            $doctors[$n] = DB::table('doctors')->where('bmdc_number', sprintf('SAMPLE-%04d', $n))->first(['id', 'user_id', 'status'])
                ?? throw new RuntimeException('DoctorsSample needs the 20 sample doctors: PeopleSample must run first.');
        }

        foreach ($doctors as $n => $doctor) {
            $this->consent($tally, $doctor->id, $doctor->user_id, $now);
            $this->plan($tally, $doctor->id, $n, $today);
        }
        $this->dutyRoles($tally, $doctors);
        $this->roster($tally, $doctors, $today);
        $this->ownPrice($tally, $doctors[self::OWN_PRICE]->id, $now);
        $this->feeTalk($tally, $doctors[self::TALKS_ABOUT_FEE], $now);
        $this->renewal($tally, $doctors[self::RENEWS], $today, $now);
        $this->profileChange($doctors[self::CHANGES_PROFILE]->id, $now);
        foreach (self::APPLICANTS as $n => $applicant) {
            $this->applicant($tally, $n, $applicant, $today, $now);
        }

        // Last: the shifts of this seed take their hours out of the plans.
        $before = DB::table('slots')->count();
        foreach ($doctors as $doctor) {
            app(ReconcileSlots::class)->handle($doctor->id);
        }
        $tally->add('slots', DB::table('slots')->count() - $before);
    }

    protected function remove(SampleTally $tally): void
    {
        // An erased application has lost its e-mail address and is found by its doctor row.
        $users = DB::table('users')->where('is_sample', true)->where(fn (Builder $q) => $q->where('email', 'like', self::EMAIL_LIKE)
            ->orWhereIn('id', fn (Builder $d) => $d->from('doctors')->select('user_id')->where('is_sample', true)->whereNotNull('erased_at')))
            ->pluck('id')->all();

        $this->removeDoctors($tally, $users);
        $this->delete($tally, 'user_roles', fn (Builder $q) => $q->whereIn('user_id', $users));
        $this->delete($tally, 'users', fn (Builder $q) => $q->whereIn('id', $users));
    }

    private function consent(SampleTally $tally, string $doctorId, string $userId, CarbonImmutable $at): void
    {
        $version = app(DoctorConsentStatus::class)->currentVersion()
            ?? throw new RuntimeException('DoctorsSample needs the onboarding text: db:seed must run first.');
        if (DB::table('doctor_consent_records')->where('doctor_id', $doctorId)->doesntExist()) {
            $this->ensure($tally, 'doctor_consent_records', ['doctor_id' => $doctorId], [
                'consent_document_id' => app(OnboardingText::class)->idOf($version, 'bn'), 'action' => 'given', 'method' => 'in_app_tick',
                'given_by_user_id' => $userId, 'recorded_at' => $at,
            ]);
        }
    }

    private function plan(SampleTally $tally, string $doctorId, int $n, string $today): void
    {
        if (DB::table('schedule_templates')->where('doctor_id', $doctorId)->exists()) {
            return;
        }
        [$days, $start, $end, $minutes] = self::PLANS[$n % count(self::PLANS)];
        foreach ($days as $day) {
            $this->ensure($tally, 'schedule_templates', ['doctor_id' => $doctorId, 'weekday' => $day, 'start_time' => $start, 'valid_from' => $today], [
                'end_time' => $end, 'slot_minutes' => $minutes, 'modes' => self::textArray(['video', 'audio']),
            ]);
        }
    }

    /** @param  array<int, stdClass>  $doctors */
    private function dutyRoles(SampleTally $tally, array $doctors): void
    {
        $adm = User::query()->where('email', LoginsSample::email('ADM'))->sole();
        $this->withFreshStepUp($adm, function () use ($tally, $doctors, $adm): void {
            foreach (self::DUTY as [$n, $role]) {
                $doctor = $doctors[$n];
                $held = array_values(SetDoctorDutyRoles::held($doctor->user_id));
                if (in_array($role, $held, true) || $doctor->status !== 'approved') {
                    continue;
                }
                app(SetDoctorDutyRoles::class)->handle($adm, Doctor::query()->whereKey($doctor->id)->sole(), [...$held, $role],
                    SetDoctorDutyRoles::version($doctor->user_id), 'Sample: for the roster of the seed week');
                $tally->add('user_roles', 1);
            }
        });
    }

    /** The sample admin at work with the PIN given a moment ago, through a session of its own that is gone afterwards. */
    private function withFreshStepUp(User $admin, Closure $work): void
    {
        $context = app(AuditContext::class);
        [$user, $session] = [Auth::guard()->user(), $context->deviceSessionId()];
        $now = $this->clock->now();
        $id = (string) DB::table('device_sessions')->insertGetId([
            'user_id' => $admin->id, 'app' => 'web', 'platform' => 'web', 'device_name' => 'Sample seed', 'last_seen_at' => $now, 'step_up_at' => $now,
        ]);
        Auth::guard()->setUser($admin);
        $context->setDeviceSessionId($id);
        try {
            $work();
        } finally {
            $context->setDeviceSessionId($session);
            $user === null ? Auth::guard()->forgetUser() : Auth::guard()->setUser($user);
        }
        DB::table('device_sessions')->where('id', $id)->delete();
    }

    /**
     * Two shifts on each day of the seed week. LoginsSample has the whole seed day with DUT and SUP, PeopleSample two of the
     * mornings (from nine); the other mornings, from eight, and all evenings are made here.
     *
     * @param  array<int, stdClass>  $doctors
     */
    private function roster(SampleTally $tally, array $doctors, string $today): void
    {
        $seat = fn (string $name): string => $doctors[self::DUTY[$name][0]]->id;
        $speciality = DB::table('doctor_specialities')->where('doctor_id', $seat('evening'))->where('is_primary', true)->value('speciality_id');
        for ($day = 0; $day < 7; $day++) {
            $start = DhakaTime::dayStart($today)->addDays($day);
            $hasMorning = DB::table('duty_shifts')->where('kind', ShiftKind::InstantGp->value)->where('status', '<>', 'cancelled')
                ->where('starts_at', '>=', $start)->where('starts_at', '<', $start->addDay())->exists();
            if (! $hasMorning) {
                $this->shift($tally, ShiftKind::InstantGp, null, $start->addHours(8), $seat('morning'), $seat('morning_lead'));
            }
            $this->shift($tally, ShiftKind::Speciality, (string) $speciality, $start->addHours(16), $seat('evening'), $seat('evening_lead'));
        }
    }

    /** Six hours, published. Nothing is made in the past, twice, or over another shift or a consult of the two. */
    private function shift(SampleTally $tally, ShiftKind $kind, ?string $specialityId, CarbonImmutable $start, string $duty, string $supervisor): void
    {
        $now = $this->clock->now();
        $end = $start->addHours(6);
        $key = ['kind' => $kind->value, 'speciality_id' => $specialityId, 'starts_at' => $start, 'ends_at' => $end, 'created_by' => SystemActor::ID];
        $isBusy = DB::table('duty_shift_members as m')->join('duty_shifts as s', 's.id', '=', 'm.duty_shift_id')->whereIn('m.doctor_id', [$duty, $supervisor])
            ->where('s.status', '<>', 'cancelled')->where('s.starts_at', '<', $end)->where('s.ends_at', '>', $start)->exists();
        if ($start <= $now || $isBusy || DB::table('duty_shifts')->where($key)->exists() || $this->hasTakenTime([$duty, $supervisor], $start, $end)) {
            return;
        }
        $shift = $this->ensure($tally, 'duty_shifts', $key, [
            'rate_setting_key' => $kind->rateSettingKey(), 'status' => 'planned', 'published_at' => $now, 'published_by' => SystemActor::ID,
        ]);
        foreach ([[$supervisor, 'supervisor'], [$duty, 'duty_doctor']] as [$doctorId, $role]) {
            $this->ensure($tally, 'duty_shift_members', ['duty_shift_id' => $shift, 'doctor_id' => $doctorId], ['role' => $role, 'availability' => 'off']);
        }
    }

    private function ownPrice(SampleTally $tally, string $doctorId, CarbonImmutable $now): void
    {
        if (DB::table('fee_schedules')->where('doctor_id', $doctorId)->doesntExist()) {
            $this->ensure($tally, 'fee_schedules', ['doctor_id' => $doctorId, 'speciality_id' => $this->primary($doctorId), 'booking_kind' => 'scheduled', 'mode' => 'video'], [
                'fee_taka' => 650, 'valid_from' => $now, 'created_by' => SystemActor::ID,
            ]);
        }
    }

    /** The doctor asked for 900 taka, the office answered with 750, and the doctor has not answered yet. */
    private function feeTalk(SampleTally $tally, stdClass $doctor, CarbonImmutable $now): void
    {
        if (DB::table('doctor_fee_offers')->where('doctor_id', $doctor->id)->exists()) {
            return;
        }
        $adm = DB::table('users')->where('email', LoginsSample::email('ADM'))->value('id');
        $of = ['doctor_id' => $doctor->id, 'speciality_id' => $this->primary($doctor->id), 'mode' => 'video'];
        [$asked, $answered] = [$now->subDays(2), $now->subDay()];
        $first = (string) Str::uuid7();
        $this->ensure($tally, 'doctor_fee_offers', ['id' => $first], [
            ...$of, 'thread_id' => $first, 'made_by_side' => 'doctor', 'made_by' => $doctor->user_id, 'fee_taka' => 900, 'note' => 'Sample: I also see patients on Friday.',
            'status' => 'countered', 'answered_by' => $adm, 'answered_at' => $answered, 'answer_reason' => 'Sample: inside the budget.', 'created_at' => $asked,
        ]);
        $this->ensure($tally, 'doctor_fee_offers', ['id' => (string) Str::uuid7()], [
            ...$of, 'thread_id' => $first, 'made_by_side' => 'admin', 'made_by' => $adm, 'fee_taka' => 750, 'applies_from' => DhakaTime::toDhaka($now)->addDays(14)->toDateString(),
            'note' => 'Sample: can we meet at 750?', 'status' => 'open', 'created_at' => $answered,
        ]);
    }

    /** The registration of this doctor ends soon; the new one waits for a reviewer. */
    private function renewal(SampleTally $tally, stdClass $doctor, string $today, CarbonImmutable $now): void
    {
        $papers = fn (): Builder => DB::table('doctor_credentials')->where('doctor_id', $doctor->id)->where('type', 'bmdc_registration');
        $current = $papers()->where('status', 'verified')->first(['id', 'number']);
        if ($current === null || $papers()->whereNotNull('replaces_id')->exists()) {
            return;
        }
        $this->paper($tally, $doctor->id, $doctor->user_id, 'bmdc_registration', [
            'number' => $current->number, 'issued_on' => $today, 'expires_on' => CarbonImmutable::parse($today)->addYears(5)->toDateString(),
            'status' => 'pending', 'replaces_id' => $current->id, 'created_at' => $now,
        ]);
    }

    private function profileChange(string $doctorId, CarbonImmutable $now): void
    {
        DB::table('doctors')->where('id', $doctorId)->whereNull('pending_submitted_at')->where('bio_en', self::BIO)->update([
            'pending_bio_en' => 'Sample doctor for testing, now also on Friday evenings.',
            'pending_bio_bn' => 'পরীক্ষার জন্য নমুনা ডাক্তার, এখন শুক্রবার সন্ধ্যায়ও।', 'pending_submitted_at' => $now,
        ]);
    }

    /** @param  array{string, string, string, string, int}  $applicant  name, sex, number, state, days since it was sent */
    private function applicant(SampleTally $tally, int $n, array $applicant, string $today, CarbonImmutable $now): void
    {
        [$name, $sex, $number, $state, $days] = $applicant;
        if (DB::table('users')->where('email', self::email($n))->exists()) {
            return;
        }
        $isDoctor = $state === 'expired';
        $sent = $now->subDays($days);
        $decided = $sent->addDay();
        $reviewer = DB::table('users')->where('email', LoginsSample::email('ML'))->value('id');
        $userId = $this->ensure($tally, 'users', ['email' => self::email($n), 'account_kind' => 'doctor'], ['locale' => 'bn', 'status' => 'active', 'is_sample' => true]);
        $doctorId = $this->ensure($tally, 'doctors', ['bmdc_number' => $number], [
            'user_id' => $userId, 'full_name' => $name, 'title' => 'Dr.', 'sex' => $sex, 'languages' => self::textArray(['bn', 'en']),
            'bio_en' => self::BIO, 'bio_bn' => 'পরীক্ষার জন্য নমুনা ডাক্তার।', 'status' => $isDoctor ? 'approved' : $state, 'is_bookable' => false,
            'submitted_at' => $sent, 'approved_at' => $isDoctor ? $decided : null, 'approved_by' => $isDoctor ? $reviewer : null, 'is_sample' => true,
        ]);
        $gp = DB::table('specialities')->where('slug', 'general-practice')->value('id');
        $this->ensureKeyed($tally, 'doctor_specialities', ['doctor_id' => $doctorId, 'speciality_id' => $gp], ['is_primary' => true]);
        $this->ensureKeyed($tally, 'doctor_calendars', ['doctor_id' => $doctorId]);
        $this->ensure($tally, 'doctor_qualifications', ['doctor_id' => $doctorId, 'sort' => 1], ['degree' => 'MBBS', 'institute' => 'Sample Medical College', 'year' => 2016]);
        $this->consent($tally, $doctorId, $userId, $sent);

        $day = CarbonImmutable::parse($today);
        foreach (self::DOCUMENTS as $type) {
            $isRegistration = $type === 'bmdc_registration';
            $isRefused = $type === 'nid' && in_array($state, ['changes_requested', 'rejected'], true);
            $this->paper($tally, $doctorId, $userId, $type, [
                ...($isRegistration ? ['number' => $number, 'issued_on' => $day->subYears(5)->toDateString(), 'expires_on' => ($isDoctor ? $day->subDays(10) : $day->addYear())->toDateString()] : []),
                ...match (true) {
                    $isDoctor => ['status' => $isRegistration ? 'expired' : 'verified', 'verified_by' => $reviewer, 'verified_at' => $decided],
                    $isRefused => ['status' => 'rejected', 'check_note' => 'Sample: the picture is too dark to read.'],
                    default => ['status' => 'pending'],
                },
                'created_at' => $sent,
            ]);
        }

        $this->step($tally, $doctorId, 'draft', 'applied', $userId, $sent);
        [$decision, $to, $reason] = match ($state) {
            'changes_requested' => ['request_changes', 'changes_requested', 'Sample: please send a sharper picture of the ID card.'],
            'rejected' => ['reject', 'rejected', 'Sample: the registration could not be confirmed.'],
            'expired' => ['approve', 'approved', null],
            default => [null, null, null],
        };
        if ($decision !== null) {
            $this->ensure($tally, 'doctor_approval_reviews', ['doctor_id' => $doctorId], [
                'reviewer_id' => $reviewer, 'decision' => $decision, 'reason' => $reason, 'decided_at' => $decided,
                'checklist' => json_encode(['items' => app(ApprovalChecklist::class)->ticked([]), 'credentials' => []], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
            $this->step($tally, $doctorId, 'applied', $to, $reviewer, $decided, $reason);
        }
        if ($isDoctor) {
            $this->ensure($tally, 'user_roles', [
                'user_id' => $userId, 'role_id' => DB::table('roles')->where('code', 'DOC')->value('id'), 'scope_type' => null, 'scope_id' => null, 'revoked_at' => null,
            ], ['granted_by' => SystemActor::ID]);
        }
    }

    private function step(SampleTally $tally, string $doctorId, string $from, string $to, string $by, CarbonImmutable $at, ?string $reason = null): void
    {
        $this->ensure($tally, 'doctor_status_history', ['doctor_id' => $doctorId, 'to_status' => $to], [
            'from_status' => $from, 'changed_by' => $by, 'reason' => $reason, 'changed_at' => $at,
        ]);
    }

    private function primary(string $doctorId): string
    {
        return (string) DB::table('doctor_specialities')->where('doctor_id', $doctorId)->where('is_primary', true)->value('speciality_id');
    }
}
