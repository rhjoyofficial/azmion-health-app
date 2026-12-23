<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Models\Department;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorApprovalReview;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorQualification;
use App\Modules\Doctors\Models\DoctorSpeciality;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Models\ScheduleException;
use App\Modules\Doctors\Models\ScheduleTemplate;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Doctors\Models\Speciality;
use Carbon\CarbonImmutable;
use Database\Factories\Doctors\DoctorCredentialFactory;
use Illuminate\Support\Facades\DB;

/*
 * M03 Doctors and schedules (spec/02 section 4, plan-WP-03 step 6): what the database itself refuses.
 */

/** A fixed UTC instant in the future, so slot windows never depend on today. */
function doctorsAt(string $time): CarbonImmutable
{
    return CarbonImmutable::parse('2027-03-01 '.$time, 'UTC');
}

/** A slot of $doctor from $time for $minutes, in $status. */
function doctorsMakeSlot(Doctor $doctor, string $time, int $minutes = 30, string $status = 'open'): Slot
{
    $slot = Slot::factory()->at(doctorsAt($time), $minutes);
    if ($status === 'booked') {
        // A booked slot names its booking (plan-WP-11 decision 34): the factory makes the booking and books the slot.
        return $slot->booked()->create(['doctor_id' => $doctor->id]);
    }

    return $slot->create([
        'doctor_id' => $doctor->id,
        'status' => $status,
        'hold_expires_at' => $status === 'held' ? doctorsAt($time)->addMinutes(10) : null,
    ]);
}

/** A duty shift on 1 March 2027 from $from to $to (UTC). */
function doctorsMakeShift(string $from, string $to): DutyShift
{
    return DutyShift::factory()->create(['starts_at' => doctorsAt($from), 'ends_at' => doctorsAt($to)]);
}

describe('doctors', function (): void {
    it('belongs to a doctor login only (plan-WP-03 decision 4, trigger)', function (): void {
        $patient = User::factory()->create();
        $staff = User::factory()->kind('staff')->create();

        schemaRefuses(fn () => Doctor::factory()->create(['user_id' => $patient->id]), 'doctor needs a doctor account, user is patient');
        schemaRefuses(fn () => Doctor::factory()->create(['user_id' => $staff->id]), 'doctor needs a doctor account, user is staff');
        schemaAccepts(fn () => Doctor::factory()->create());
    });

    it('refuses moving a doctor row onto another kind of login, and changing the kind of a doctor login', function (): void {
        $doctor = Doctor::factory()->create();
        $doctorLogin = $doctor->user;
        $patient = User::factory()->create();

        schemaRefuses(fn () => $doctor->update(['user_id' => $patient->id]), 'doctor needs a doctor account, user is patient');
        schemaRefuses(fn () => $doctorLogin->update(['account_kind' => 'patient']), 'is a doctor; its account kind cannot change');
    });

    it('allows one doctor row per login and one per BMDC number', function (): void {
        $doctor = Doctor::factory()->create();

        schemaRefuses(fn () => Doctor::factory()->create(['user_id' => $doctor->user_id]), 'doctors_user_id_unique');
        schemaRefuses(fn () => Doctor::factory()->create(['bmdc_number' => $doctor->bmdc_number]), 'doctors_bmdc_number_key_unique');
    });

    // plan-WP-10 T9 (P2): the id is the address of the public profile; a version 7 id would tell the millisecond of the application.
    it('has a random id, which does not tell when the doctor applied, made by the factory and by the model alike', function (): void {
        $user = User::factory()->kind('doctor')->create();
        $made = [
            'factory' => Doctor::factory()->create(),
            'model' => Doctor::query()->create([
                'user_id' => $user->id, 'full_name' => 'Dr. Model', 'bmdc_number' => 'A-2', 'sex' => 'female',
                'languages' => ['bn'], 'status' => 'applied', 'submitted_at' => now(),
            ]),
        ];

        foreach ($made as $how => $doctor) {
            expect($doctor->id)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', "the id of a doctor made by the {$how} tells no time")
                ->and(Doctor::query()->whereKey($doctor->id)->exists())->toBeTrue();
        }
    });

    it('gives every sample doctor a SAMPLE- BMDC number, and real doctors any number', function (): void {
        schemaRefuses(fn () => Doctor::factory()->create(['bmdc_number' => 'A-12345']), 'doctors_sample_bmdc_check');
        // A real doctor starts as a draft (plan-WP-11 decision 7).
        schemaAccepts(fn () => Doctor::factory()->create(['bmdc_number' => 'A-12345', 'is_sample' => false, 'status' => 'draft']));
    });

    it('refuses sex and status values outside the spec lists', function (string $column, string $value, string $constraint): void {
        // Written straight to the row: the model itself refuses a status outside its moves (plan-WP-11 decision 7).
        $doctor = Doctor::factory()->create(['is_bookable' => false]);
        schemaRefuses(fn () => DB::table('doctors')->where('id', $doctor->id)->update([$column => $value]), $constraint);
    })->with([
        ['sex', 'unknown', 'doctors_sex_check'],
        ['status', 'active', 'doctors_status_check'],
    ]);

    it('stores the payout account encrypted, hides it from arrays, and keeps languages as a list', function (): void {
        $doctor = Doctor::factory()->create(['payout_account_enc' => 'bKash 01711000000', 'languages' => ['bn', 'en', 'ar']]);
        $raw = DB::table('doctors')->where('id', $doctor->id)->first();

        expect($raw->payout_account_enc)->not->toContain('01711000000')
            ->and($doctor->fresh()?->payout_account_enc)->toBe('bKash 01711000000')
            ->and($doctor->toArray())->not->toHaveKey('payout_account_enc')
            ->and($doctor->fresh()?->languages)->toBe(['bn', 'en', 'ar'])
            ->and($doctor->fresh()?->is_bookable)->toBeTrue();
    });

    it('is not bookable unless an Action says so', function (): void {
        $user = User::factory()->kind('doctor')->create();
        DB::table('doctors')->insert([
            'user_id' => $user->id, 'full_name' => 'Dr. Raw', 'bmdc_number' => 'A-1', 'sex' => 'female',
            'languages' => '{bn}', 'status' => 'applied', 'submitted_at' => DB::raw('now()'),
        ]);

        expect(DB::table('doctors')->where('user_id', $user->id)->value('is_bookable'))->toBeFalse();
    });

    it('loses its photo reference, not itself, when the photo file goes', function (): void {
        $fileId = DoctorCredentialFactory::sampleFileId();
        $doctor = Doctor::factory()->create(['photo_file_id' => $fileId]);

        DB::table('files')->where('id', $fileId)->delete();

        expect($doctor->fresh()?->photo_file_id)->toBeNull();
    });
});

describe('doctor_qualifications', function (): void {
    it('refuses a year outside 1950 to 2100 and allows no year', function (): void {
        schemaRefuses(fn () => DoctorQualification::factory()->create(['year' => 1949]), 'doctor_qualifications_year_check');
        schemaRefuses(fn () => DoctorQualification::factory()->create(['year' => 2101]), 'doctor_qualifications_year_check');
        schemaAccepts(fn () => DoctorQualification::factory()->create(['year' => null]));
    });

    it('goes with its doctor (CASCADE)', function (): void {
        $qualification = DoctorQualification::factory()->create();

        $qualification->doctor->delete();

        expect(DoctorQualification::query()->whereKey($qualification->id)->exists())->toBeFalse();
    });
});

describe('doctor_credentials', function (): void {
    it('refuses types and statuses outside the spec lists', function (string $column, string $value, string $constraint): void {
        schemaRefuses(fn () => DoctorCredential::factory()->create([$column => $value]), $constraint);
    })->with([
        ['type', 'passport', 'doctor_credentials_type_foreign'],
        ['status', 'approved', 'doctor_credentials_status_check'],
    ]);

    it('chains a renewal to the credential it replaces, and only to a real one', function (): void {
        $old = DoctorCredential::factory()->verified()->create();

        schemaRefuses(fn () => DoctorCredential::factory()->create([
            'doctor_id' => $old->doctor_id, 'replaces_id' => '019b1000-0000-7000-8000-0000000000aa',
        ]), 'doctor_credentials_replaces_id_foreign');
        schemaAccepts(fn () => DoctorCredential::factory()->create(['doctor_id' => $old->doctor_id, 'replaces_id' => $old->id]));
    });

    it('keeps the scanned file while a credential points at it (RESTRICT)', function (): void {
        $credential = DoctorCredential::factory()->create();

        schemaRefuses(fn () => DB::table('files')->where('id', $credential->file_id)->delete(), 'doctor_credentials_file_id_foreign');
    });
});

describe('doctor_approval_reviews', function (): void {
    it('is append-only: UPDATE, DELETE and TRUNCATE are refused by the database', function (): void {
        $review = DoctorApprovalReview::factory()->create();

        schemaRefuses(fn () => DB::table('doctor_approval_reviews')->where('id', $review->id)->update(['decision' => 'reject', 'reason' => 'x']), 'append-only table doctor_approval_reviews');
        schemaRefuses(fn () => DB::table('doctor_approval_reviews')->where('id', $review->id)->delete(), 'append-only table doctor_approval_reviews');
        schemaRefuses(fn () => DB::statement('TRUNCATE doctor_approval_reviews'), 'append-only table doctor_approval_reviews');
    });

    it('needs a reason for every decision except approve', function (): void {
        schemaRefuses(fn () => DoctorApprovalReview::factory()->create(['decision' => 'reject']), 'doctor_approval_reviews_reason_check');
        schemaRefuses(fn () => DoctorApprovalReview::factory()->create(['decision' => 'request_changes']), 'doctor_approval_reviews_reason_check');
        schemaRefuses(fn () => DoctorApprovalReview::factory()->create(['decision' => 'maybe', 'reason' => 'x']), 'doctor_approval_reviews_decision_check');
        schemaAccepts(fn () => DoctorApprovalReview::factory()->create(['decision' => 'reject', 'reason' => 'BMDC number not found']));
        schemaAccepts(fn () => DoctorApprovalReview::factory()->create(['decision' => 'approve', 'reason' => null]));
    });
});

describe('departments, specialities, doctor_specialities', function (): void {
    it('keeps department names and speciality slugs unique', function (): void {
        $department = Department::factory()->create();
        $speciality = Speciality::factory()->create();

        schemaRefuses(fn () => Department::factory()->create(['name_en' => $department->name_en]), 'departments_name_en_unique');
        schemaRefuses(fn () => Speciality::factory()->create(['slug' => $speciality->slug]), 'specialities_slug_unique');
    });

    it('has no id column: the key is (doctor_id, speciality_id)', function (): void {
        $link = DoctorSpeciality::factory()->create();

        schemaRefuses(fn () => DoctorSpeciality::factory()->secondary()->create([
            'doctor_id' => $link->doctor_id, 'speciality_id' => $link->speciality_id,
        ]), 'doctor_specialities_pkey');
        expect(DB::getSchemaBuilder()->hasColumn('doctor_specialities', 'id'))->toBeFalse();
    });

    it('allows one primary speciality per doctor and any number of others', function (): void {
        $doctor = Doctor::factory()->create();
        [$first, $second, $third] = Speciality::factory()->count(3)->create()->all();

        $doctor->specialities()->attach($first->id, ['is_primary' => true]);
        schemaRefuses(fn () => $doctor->specialities()->attach($second->id, ['is_primary' => true]), 'doctor_specialities_one_primary_unique');
        schemaAccepts(fn () => $doctor->specialities()->attach([$second->id => ['is_primary' => false], $third->id => ['is_primary' => false]]));

        $linked = $doctor->specialities()->orderBy('slug')->get();
        expect($linked)->toHaveCount(3)
            ->and($linked->filter(fn (Speciality $s): bool => $s->link->is_primary)->pluck('id')->all())->toBe([$first->id]);
    });

    it('keeps a speciality while doctors practise it (RESTRICT) and drops the links with the doctor (CASCADE)', function (): void {
        $link = DoctorSpeciality::factory()->create();

        schemaRefuses(fn () => Speciality::query()->whereKey($link->speciality_id)->delete(), 'doctor_specialities_speciality_id_foreign');

        Doctor::query()->whereKey($link->doctor_id)->delete();
        expect(DB::table('doctor_specialities')->where('speciality_id', $link->speciality_id)->exists())->toBeFalse();
    });
});

describe('schedule_templates and schedule_exceptions', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => ScheduleTemplate::factory()->create($values), $constraint);
    })->with([
        'weekday 0' => [['weekday' => 0], 'schedule_templates_weekday_check'],
        'weekday 8' => [['weekday' => 8], 'schedule_templates_weekday_check'],
        'end before start' => [['start_time' => '13:00', 'end_time' => '09:00'], 'schedule_templates_times_check'],
        'end equals start' => [['start_time' => '09:00', 'end_time' => '09:00'], 'schedule_templates_times_check'],
        'slot of 4 minutes' => [['slot_minutes' => 4], 'schedule_templates_slot_minutes_check'],
        'slot of 121 minutes' => [['slot_minutes' => 121], 'schedule_templates_slot_minutes_check'],
        'no modes' => [['modes' => []], 'schedule_templates_modes_check'],
        'unknown mode' => [['modes' => ['chat']], 'schedule_templates_modes_check'],
        'one unknown mode' => [['modes' => ['video', 'chat']], 'schedule_templates_modes_check'],
        'valid_to before valid_from' => [['valid_from' => '2027-02-01', 'valid_to' => '2027-01-31'], 'schedule_templates_valid_to_check'],
    ]);

    it('accepts the edges of the rules', function (): void {
        schemaAccepts(fn () => ScheduleTemplate::factory()->create([
            'weekday' => 7, 'slot_minutes' => 120, 'modes' => ['audio'], 'valid_from' => '2027-02-01', 'valid_to' => '2027-02-01',
        ]));
        schemaAccepts(fn () => ScheduleTemplate::factory()->create(['weekday' => 1, 'slot_minutes' => 5, 'modes' => ['video']]));
    });

    it('refuses exception kinds outside the list and an end not after the start', function (): void {
        schemaRefuses(fn () => ScheduleException::factory()->create(['kind' => 'holiday']), 'schedule_exceptions_kind_check');
        schemaRefuses(fn () => ScheduleException::factory()->create([
            'starts_at' => doctorsAt('10:00'), 'ends_at' => doctorsAt('10:00'),
        ]), 'schedule_exceptions_times_check');
    });
});

describe('slots', function (): void {
    it('refuses two overlapping live slots of one doctor (double-booking guard 1, EXCLUDE)', function (): void {
        $doctor = Doctor::factory()->create();
        doctorsMakeSlot($doctor, '09:00', 30);

        schemaRefuses(fn () => doctorsMakeSlot($doctor, '09:15', 30), 'slots_doctor_overlap_excl');
        schemaRefuses(fn () => doctorsMakeSlot($doctor, '09:00', 30, 'blocked'), 'slots_doctor_overlap_excl');
        schemaRefuses(fn () => doctorsMakeSlot($doctor, '08:45', 60, 'booked'), 'slots_doctor_overlap_excl');
    });

    it('allows a slot that starts exactly when the last one ends ([) range)', function (): void {
        $doctor = Doctor::factory()->create();
        doctorsMakeSlot($doctor, '09:00', 30);

        schemaAccepts(fn () => doctorsMakeSlot($doctor, '09:30', 30));
        schemaAccepts(fn () => doctorsMakeSlot($doctor, '08:30', 30));
    });

    it('ignores void slots, and refuses bringing a void slot back over a live one', function (): void {
        $doctor = Doctor::factory()->create();
        $void = doctorsMakeSlot($doctor, '09:00', 30, 'void');

        schemaAccepts(fn () => doctorsMakeSlot($doctor, '09:00', 30));
        schemaRefuses(fn () => $void->update(['status' => 'open']), 'slots_doctor_overlap_excl');
    });

    it('allows the same time for another doctor', function (): void {
        doctorsMakeSlot(Doctor::factory()->create(), '09:00', 30);

        schemaAccepts(fn () => doctorsMakeSlot(Doctor::factory()->create(), '09:00', 30));
    });

    it('needs an expiry on a held slot', function (): void {
        schemaRefuses(fn () => Slot::factory()->create(['status' => 'held', 'hold_expires_at' => null]), 'slots_hold_expiry_check');
        schemaAccepts(fn () => Slot::factory()->held()->create());
    });

    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => Slot::factory()->create($values), $constraint);
    })->with([
        'status' => [['status' => 'free'], 'slots_status_check'],
        'end equals start' => [['starts_at' => doctorsAt('09:00'), 'ends_at' => doctorsAt('09:00')], 'slots_times_check'],
        // The generated `during` range refuses a reversed window even before the CHECK runs.
        'end before start' => [['starts_at' => doctorsAt('09:30'), 'ends_at' => doctorsAt('09:00')], 'range lower bound must be less than or equal to range upper bound'],
        'no modes' => [['modes' => []], 'slots_modes_check'],
        'unknown mode' => [['modes' => ['audio', 'chat']], 'slots_modes_check'],
    ]);

    it('computes during from starts_at and ends_at and refuses any write to it', function (): void {
        $slot = doctorsMakeSlot(Doctor::factory()->create(), '09:00', 15);
        $raw = DB::table('slots')->where('id', $slot->id)->first();

        expect($raw->during)->toBe('["2027-03-01 09:00:00+00","2027-03-01 09:15:00+00")')
            ->and($slot->isFillable('during'))->toBeFalse();

        schemaRefuses(fn () => DB::table('slots')->where('id', $slot->id)
            ->update(['during' => DB::raw("tstzrange(now(), now() + interval '1 hour')")]), 'column "during" can only be updated to DEFAULT');
        schemaRefuses(fn () => DB::table('slots')->insert([
            'doctor_id' => $slot->doctor_id, 'starts_at' => doctorsAt('11:00'), 'ends_at' => doctorsAt('11:15'),
            'during' => DB::raw("tstzrange('2027-03-01 11:00+00', '2027-03-01 11:15+00')"), 'modes' => '{video}', 'status' => 'open',
        ]), 'cannot insert a non-DEFAULT value into column "during"');

        $slot->update(['ends_at' => doctorsAt('09:30')]);
        expect(DB::table('slots')->where('id', $slot->id)->value('during'))->toBe('["2027-03-01 09:00:00+00","2027-03-01 09:30:00+00")');
    });

    it('keeps a doctor while they have slots (RESTRICT)', function (): void {
        $slot = Slot::factory()->create();

        schemaRefuses(fn () => Doctor::query()->whereKey($slot->doctor_id)->delete(), 'slots_doctor_id_foreign');
    });
});

describe('duty_shifts and duty_shift_members', function (): void {
    it('refuses shift values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => DutyShift::factory()->create($values), $constraint);
    })->with([
        'kind' => [['kind' => 'night'], 'duty_shifts_kind_check'],
        'status' => [['status' => 'open'], 'duty_shifts_status_check'],
        'end equals start' => [['starts_at' => doctorsAt('09:00'), 'ends_at' => doctorsAt('09:00')], 'duty_shifts_times_check'],
    ]);

    it('refuses member roles and availability outside the spec lists', function (): void {
        schemaRefuses(fn () => DutyShiftMember::factory()->create(['role' => 'lead']), 'duty_shift_members_role_check');
        // Written straight to the row: the model itself refuses a move outside its list (plan-WP-11 decision 43).
        $member = DutyShiftMember::factory()->create();
        schemaRefuses(fn () => DB::table('duty_shift_members')->where('id', $member->id)->update(['availability' => 'sleeping']), 'duty_shift_members_availability_check');
    });

    it('allows a doctor once per shift and one supervisor per shift', function (): void {
        $member = DutyShiftMember::factory()->supervisor()->create();

        schemaRefuses(fn () => DutyShiftMember::factory()->create([
            'duty_shift_id' => $member->duty_shift_id, 'doctor_id' => $member->doctor_id,
        ]), 'duty_shift_members_duty_shift_id_doctor_id_unique');
        schemaRefuses(fn () => DutyShiftMember::factory()->supervisor()->create(['duty_shift_id' => $member->duty_shift_id]), 'duty_shift_members_one_supervisor_unique');
        schemaAccepts(fn () => DutyShiftMember::factory()->count(2)->create(['duty_shift_id' => $member->duty_shift_id]));
        schemaAccepts(fn () => DutyShiftMember::factory()->supervisor()->create());
    });

    it('refuses a doctor on a shift that overlaps their booked or held slot (RT-27)', function (string $status): void {
        $doctor = Doctor::factory()->create();
        doctorsMakeSlot($doctor, '10:00', 30, $status);
        $shift = doctorsMakeShift('09:00', '13:00');

        schemaRefuses(fn () => DutyShiftMember::factory()->create([
            'duty_shift_id' => $shift->id, 'doctor_id' => $doctor->id,
        ]), 'duty shift overlaps held or booked slot');
    })->with(['booked', 'held']);

    it('allows a doctor on a shift over their open, blocked or void slots, and next to a booked one', function (): void {
        $doctor = Doctor::factory()->create();
        doctorsMakeSlot($doctor, '09:00', 30, 'open');
        doctorsMakeSlot($doctor, '10:00', 30, 'blocked');
        doctorsMakeSlot($doctor, '11:00', 30, 'void');
        doctorsMakeSlot($doctor, '08:30', 30, 'booked'); // ends exactly when the shift starts
        doctorsMakeSlot($doctor, '13:00', 30, 'booked'); // starts exactly when the shift ends
        $shift = doctorsMakeShift('09:00', '13:00');

        schemaAccepts(fn () => DutyShiftMember::factory()->create(['duty_shift_id' => $shift->id, 'doctor_id' => $doctor->id]));
    });

    it('refuses moving a member onto a doctor with a booked slot in the shift', function (): void {
        $busy = Doctor::factory()->create();
        doctorsMakeSlot($busy, '10:00', 30, 'booked');
        $shift = doctorsMakeShift('09:00', '13:00');
        $member = DutyShiftMember::factory()->create(['duty_shift_id' => $shift->id]);

        schemaRefuses(fn () => $member->update(['doctor_id' => $busy->id]), 'duty shift overlaps held or booked slot');
    });

    it('refuses moving a shift over a member doctor\'s booked slot', function (): void {
        $doctor = Doctor::factory()->create();
        doctorsMakeSlot($doctor, '14:00', 30, 'booked');
        $shift = doctorsMakeShift('09:00', '13:00');
        DutyShiftMember::factory()->create(['duty_shift_id' => $shift->id, 'doctor_id' => $doctor->id]);

        schemaRefuses(fn () => $shift->update(['ends_at' => doctorsAt('15:00')]), 'duty shift overlaps held or booked slot');
        schemaAccepts(fn () => $shift->update(['ends_at' => doctorsAt('14:00')]));
    });

    it('does not rerun the check when only availability or check-in times change', function (): void {
        $doctor = Doctor::factory()->create();
        $shift = doctorsMakeShift('09:00', '13:00');
        $member = DutyShiftMember::factory()->create(['duty_shift_id' => $shift->id, 'doctor_id' => $doctor->id]);
        // Spec/02: the slot side is kept clean by GenerateSlotsJob and roster publish, not by this trigger.
        doctorsMakeSlot($doctor, '10:00', 30, 'booked');

        // The move writes both in one UPDATE (plan-WP-11 decision 43).
        schemaAccepts(fn () => $member->fill(['checked_in_at' => doctorsAt('09:00')])->transitionTo('available'));
    });
});
