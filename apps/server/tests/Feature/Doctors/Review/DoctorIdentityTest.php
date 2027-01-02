<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Doctors\Actions\Review\CorrectBmdcNumber;
use App\Modules\Doctors\Actions\Review\DecideProfileChange;
use App\Modules\Doctors\Actions\Review\UpdateDoctorIdentity;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Models\DoctorQualification;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Support\BmdcNumber;
use App\Modules\Foundation\Support\AuthProblem;
use Database\Factories\Doctors\DoctorCredentialFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\ReviewFixtures;

/*
 * Who a doctor is, after the approval: only a reviewer changes it (plan-WP-11 decision 47; group B). The name, the
 * specialities, the BMDC number, and the yes or no to a new bio or photo.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
    ReviewFixtures::templates('doctor.profile_change_decided');
    $this->reviewer = AccessFixtures::actor(['ML']);
});

/** @param  array<string, mixed>  $typed */
function wp11b_identity(Doctor $doctor, array $typed = [], ?User $by = null, ?string $version = null, string $reason = 'as on the certificate'): void
{
    app(UpdateDoctorIdentity::class)->identity($by ?? test()->reviewer, $doctor->id,
        ['name' => 'Dr. New Name', 'title' => 'Prof.', 'sex' => 'female', 'qualifications' => [], ...$typed], $reason, $version ?? ReviewFixtures::version('doctors', $doctor->id));
}

/** @param  list<string>  $ids */
function wp11b_specialities(Doctor $doctor, array $ids, string $primary): void
{
    app(UpdateDoctorIdentity::class)->specialities(test()->reviewer, $doctor->id, $ids, $primary, 'new degree', ReviewFixtures::version('doctors', $doctor->id));
}

function wp11b_bmdc(Doctor $doctor, string $number, ?User $by = null, ?string $version = null): void
{
    app(CorrectBmdcNumber::class)->handle($by ?? test()->reviewer, $doctor->id, $number, 'typed wrong', $version ?? ReviewFixtures::version('doctors', $doctor->id));
}

function wp11b_photo(): StoredFile
{
    return StoredFile::query()->findOrFail(DoctorCredentialFactory::sampleFileId());
}

describe('name and degrees', function (): void {
    it('are written with both sides in the audit', function (): void {
        $doctor = ReviewFixtures::doctor(values: ['full_name' => 'Dr. Old Name']);
        DoctorQualification::factory()->create(['doctor_id' => $doctor->id, 'degree' => 'MBBS', 'institute' => 'DMC', 'year' => 2001, 'sort' => 1]);

        wp11b_identity($doctor, ['qualifications' => [['degree' => 'MBBS', 'institute' => 'Dhaka Medical College', 'year' => 2001], ['degree' => 'FCPS', 'institute' => null, 'year' => null]]]);

        expect($doctor->refresh()->only(['full_name', 'title', 'sex']))->toBe(['full_name' => 'Dr. New Name', 'title' => 'Prof.', 'sex' => 'female'])
            ->and(DoctorQualification::query()->where('doctor_id', $doctor->id)->orderBy('sort')->pluck('degree')->all())->toBe(['MBBS', 'FCPS']);
        $line = AccessFixtures::audits('doctor.profile_updated');
        expect($line)->toHaveCount(1)->and($line[0]->reason)->toBe('as on the certificate');
    });

    it('are not changed on an application: the applicant writes those', function (string $status): void {
        $doctor = ReviewFixtures::application($status);

        expect(ReviewFixtures::refusal(fn () => wp11b_identity($doctor)))->toBe(['doctor_not_approved', 409]);
    })->with(['applied', 'changes_requested', 'rejected']);

    it('need the key, a reason and the version of the page', function (): void {
        $doctor = ReviewFixtures::doctor(values: ['full_name' => 'Dr. Old Name']);

        expect(fn () => wp11b_identity($doctor, version: 'x'))->toThrow(StaleWrite::class)
            ->and(ReviewFixtures::refusal(fn () => wp11b_identity($doctor, reason: '')))->toBe(['reason_missing', 422])
            ->and(fn () => wp11b_identity($doctor, by: AccessFixtures::actor(['OPS'])))->toThrow(AuthorizationException::class)
            ->and($doctor->refresh()->full_name)->toBe('Dr. Old Name');
    });
});

describe('specialities', function (): void {
    it('get a new primary one, and the free times follow it', function (): void {
        $doctor = ReviewFixtures::doctor();
        $old = CalendarFixtures::primary($doctor->id);
        $new = Speciality::factory()->gp()->create()->id;
        CalendarFixtures::fee($old, 'video');
        CalendarFixtures::fee($new, 'video');
        CalendarFixtures::everyDay($doctor->id, '20:00', '21:00');
        DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($doctor->id));

        wp11b_specialities($doctor, [$old, $new], $new);

        expect(CalendarFixtures::primary($doctor->id))->toBe($new)
            ->and(DB::table('slots')->where('doctor_id', $doctor->id)->where('status', 'open')->distinct()->pluck('speciality_id')->all())->toBe([$new])
            ->and($doctor->refresh()->is_bookable)->toBeTrue()
            ->and(AccessFixtures::audits('doctor.profile_updated'))->toHaveCount(1);
    });

    it('are refused when they cannot stand', function (Closure $choose, string $code, int $status): void {
        ReviewFixtures::setting('doctors.max_specialities', 2);
        $doctor = ReviewFixtures::doctor();
        $held = CalendarFixtures::primary($doctor->id);
        [$ids, $primary] = $choose($held, $doctor);

        expect(ReviewFixtures::refusal(fn () => wp11b_specialities($doctor, $ids, $primary)))->toBe([$code, $status])
            ->and(CalendarFixtures::primary($doctor->id))->toBe($held);
    })->with([
        'none' => [fn (string $held): array => [[], $held], 'primary_speciality_missing', 422],
        'a primary one outside the list' => [fn (string $held): array => [[$held], Speciality::factory()->create()->id], 'primary_speciality_missing', 422],
        'too many' => [fn (string $held): array => [[$held, Speciality::factory()->create()->id, Speciality::factory()->create()->id], $held], 'too_many_specialities', 422],
        'one that is switched off' => [fn (string $held): array => [[$held, Speciality::factory()->create(['is_active' => false])->id], $held], 'speciality_not_offered', 422],
        'one that is not there' => [fn (string $held): array => [[$held, '00000000-0000-7000-8000-000000000001'], $held], 'speciality_not_offered', 422],
        'one the weekly plan still uses' => [function (string $held, Doctor $doctor): array {
            CalendarFixtures::block($doctor->id, 1, '09:00', '10:00', values: ['speciality_id' => $held]);
            $new = Speciality::factory()->create()->id;

            return [[$new], $new];
        }, 'speciality_in_plan', 409],
    ]);

    it('need the certificate that is asked for them, accepted and not over', function (?string $status, ?string $endsOn, bool $isSaved): void {
        $doctor = ReviewFixtures::doctor();
        $held = CalendarFixtures::primary($doctor->id);
        $cardiology = Speciality::factory()->create(['is_gp' => false])->id;
        if ($status !== null) {
            ReviewFixtures::paper($doctor, 'specialist_certificate', $status, ['expires_on' => $endsOn]);
        }

        if ($isSaved) {
            wp11b_specialities($doctor, [$held, $cardiology], $cardiology);
            expect(CalendarFixtures::primary($doctor->id))->toBe($cardiology);

            return;
        }
        // As the primary one and as one beside it: both would put the doctor on sale with it.
        foreach ([$cardiology, $held] as $primary) {
            expect(ReviewFixtures::refusal(fn () => wp11b_specialities($doctor, [$held, $cardiology], $primary)))->toBe(['specialist_certificate_missing', 422]);
        }
        expect(DB::table('doctor_specialities')->where('doctor_id', $doctor->id)->pluck('speciality_id')->all())->toBe([$held])
            ->and(CalendarFixtures::primary($doctor->id))->toBe($held)
            ->and(AccessFixtures::audits('doctor.profile_updated'))->toBe([]);
    })->with([
        'none' => [null, null, false],
        'one that waits' => ['pending', null, false],
        'one that was refused' => ['rejected', null, false],
        'one that ended yesterday' => ['verified', '2027-01-14', false],
        'accepted' => ['verified', null, true],
        'accepted, and not over' => ['verified', '2027-01-16', true],
    ]);

    it('need another document too when the admins ask one of specialists, and keep what the doctor has', function (): void {
        DoctorDocumentType::factory()->required()->create(['code' => 'fellowship', 'required_when' => 'non_gp_speciality', 'is_active' => true]);
        $doctor = ReviewFixtures::doctor();
        $held = CalendarFixtures::primary($doctor->id);
        $skin = Speciality::factory()->create(['is_gp' => false])->id;
        ReviewFixtures::paper($doctor, 'specialist_certificate', 'verified');

        expect(ReviewFixtures::refusal(fn () => wp11b_specialities($doctor, [$held, $skin], $held)))->toBe(['speciality_document_missing', 422]);

        // One the doctor has already is not asked again: the list "documents missing" follows that.
        DB::table('doctor_specialities')->insert(['doctor_id' => $doctor->id, 'speciality_id' => $skin, 'is_primary' => false]);
        wp11b_specialities($doctor, [$held, $skin], $skin);
        expect(CalendarFixtures::primary($doctor->id))->toBe($skin);
    });

    it('of general practice need no certificate', function (): void {
        $doctor = ReviewFixtures::doctor();
        $family = Speciality::factory()->gp()->create()->id;

        wp11b_specialities($doctor, [CalendarFixtures::primary($doctor->id), $family], $family);
        expect(CalendarFixtures::primary($doctor->id))->toBe($family);
    });
});

describe('the BMDC number', function (): void {
    it('is corrected with both numbers in the audit', function (): void {
        AccessFixtures::sampleModeOff();
        $doctor = ReviewFixtures::doctor(values: ['bmdc_number' => 'A-11111']);

        wp11b_bmdc($doctor, ' a-22222 ');

        expect($doctor->refresh()->bmdc_number)->toBe(BmdcNumber::tryFrom(' a-22222 ')?->value)
            ->and(AccessFixtures::audits('doctor.bmdc_corrected'))->toHaveCount(1);
    });

    it('is corrected once from one page: the second person sees the new one first', function (): void {
        AccessFixtures::sampleModeOff();
        $doctor = ReviewFixtures::doctor(values: ['bmdc_number' => 'A-11111']);
        $page = ReviewFixtures::version('doctors', $doctor->id);
        wp11b_bmdc($doctor, 'A-22222', version: $page);

        expect(fn () => wp11b_bmdc($doctor, 'A-33333', AccessFixtures::actor(['ML']), $page))->toThrow(StaleWrite::class)
            ->and(fn () => app(CorrectBmdcNumber::class)->handle(AccessFixtures::actor(['ML']), $doctor->id, 'A-33333', 'typed wrong', null))->toThrow(StaleWrite::class)
            ->and($doctor->refresh()->bmdc_number)->toBe('A-22222')
            ->and(AccessFixtures::audits('doctor.bmdc_corrected'))->toHaveCount(1);
    });

    it('is refused when another working doctor has it, however it is written', function (): void {
        AccessFixtures::sampleModeOff();
        ReviewFixtures::doctor(values: ['bmdc_number' => 'A-22222']);
        $doctor = ReviewFixtures::doctor(values: ['bmdc_number' => 'A-11111']);

        expect(ReviewFixtures::refusal(fn () => wp11b_bmdc($doctor, 'a22222')))->toBe(['bmdc_number_in_use', 409])
            ->and($doctor->refresh()->bmdc_number)->toBe('A-11111')
            ->and(AccessFixtures::audits('doctor.bmdc_corrected'))->toBe([]);
    });

    it('is refused when it is no number, or the number of the reviewer', function (): void {
        AccessFixtures::sampleModeOff();
        $doctor = ReviewFixtures::doctor(values: ['bmdc_number' => 'A-11111']);
        $self = AccessFixtures::actor(['ML']);
        AccessFixtures::profile($self, 'Reviewer', 'A-33333');

        expect(ReviewFixtures::refusal(fn () => wp11b_bmdc($doctor, '???')))->toBe(['bmdc_number_wrong', 422])
            ->and(ReviewFixtures::refusal(fn () => wp11b_bmdc($doctor, 'A-33333', $self)))->toBe(['own_record', 403])
            ->and(fn () => wp11b_bmdc($doctor, 'A-44444', AccessFixtures::actor(['ML'], stepUp: false)))->toThrow(AuthProblem::class)
            ->and($doctor->refresh()->bmdc_number)->toBe('A-11111');
    });
});

describe('a new bio or photo', function (): void {
    /** @param array<string, mixed> $values */
    $given = fn (array $values = []): Doctor => ReviewFixtures::doctor(values: ['bio_en' => 'old', 'bio_bn' => 'পুরোনো', 'photo_file_id' => wp11b_photo()->id,
        'pending_bio_en' => 'new', 'pending_bio_bn' => null, 'pending_photo_file_id' => wp11b_photo()->id, 'pending_submitted_at' => '2027-01-14 06:00:00+00', ...$values]);
    $decide = fn (Doctor $doctor, bool $accept, ?string $reason = null, ?string $version = null) => app(DecideProfileChange::class)
        ->handle(test()->reviewer, $doctor->id, $accept, $reason, $version ?? ReviewFixtures::version('doctors', $doctor->id));

    it('is shown after a yes, as it stands, and the old photo goes', function () use ($given, $decide): void {
        $doctor = $given();
        [$old, $new] = [$doctor->photo_file_id, $doctor->pending_photo_file_id];

        $decide($doctor, true);

        expect($doctor->refresh()->only(['bio_en', 'bio_bn', 'photo_file_id', 'pending_bio_en', 'pending_photo_file_id', 'pending_submitted_at']))
            ->toBe(['bio_en' => 'new', 'bio_bn' => null, 'photo_file_id' => $new, 'pending_bio_en' => null, 'pending_photo_file_id' => null, 'pending_submitted_at' => null])
            ->and(StoredFile::query()->whereKey($old)->whereNull('deleted_at')->exists())->toBeFalse()
            ->and(StoredFile::query()->whereKey($new)->whereNull('deleted_at')->exists())->toBeTrue()
            ->and(ReviewFixtures::notices($doctor->user_id))->toBe(['doctor.profile_change_decided']);
    });

    it('is thrown away after a no, and the public sees what it saw', function () use ($given, $decide): void {
        $doctor = $given();
        [$old, $new] = [$doctor->photo_file_id, $doctor->pending_photo_file_id];

        $decide($doctor, false, 'the photo shows another person');

        expect($doctor->refresh()->only(['bio_en', 'bio_bn', 'photo_file_id', 'pending_bio_en', 'pending_submitted_at']))
            ->toBe(['bio_en' => 'old', 'bio_bn' => 'পুরোনো', 'photo_file_id' => $old, 'pending_bio_en' => null, 'pending_submitted_at' => null])
            ->and(StoredFile::query()->whereKey($new)->whereNull('deleted_at')->exists())->toBeFalse()
            ->and(StoredFile::query()->whereKey($old)->whereNull('deleted_at')->exists())->toBeTrue();
    });

    it('keeps the photo when only the words change', function () use ($given, $decide): void {
        $doctor = $given(['pending_photo_file_id' => null]);
        $photo = $doctor->photo_file_id;

        $decide($doctor, true);

        expect($doctor->refresh()->photo_file_id)->toBe($photo)
            ->and(StoredFile::query()->whereKey($photo)->exists())->toBeTrue();
    });

    it('is decided once, with a reason for a no, and never from an old page', function () use ($given, $decide): void {
        $doctor = $given();
        $version = ReviewFixtures::version('doctors', $doctor->id);
        expect(ReviewFixtures::refusal(fn () => $decide($doctor, false)))->toBe(['reason_missing', 422]);
        $decide($doctor, true);

        expect(fn () => $decide($doctor, false, 'x', $version))->toThrow(StaleWrite::class)
            ->and(ReviewFixtures::refusal(fn () => $decide($doctor, true)))->toBe(['no_profile_change', 409])
            ->and($doctor->refresh()->bio_en)->toBe('new');
    });

    it('leaves the photo alone when the decision is rolled back', function () use ($given, $decide): void {
        $doctor = $given();
        $photo = $doctor->photo_file_id;
        try {
            DB::transaction(function () use ($doctor, $decide): void {
                $decide($doctor, true);
                throw new RuntimeException('later in the same work');
            });
        } catch (RuntimeException) {
        }

        expect(StoredFile::query()->whereKey($photo)->exists())->toBeTrue()
            ->and($doctor->refresh()->photo_file_id)->toBe($photo);
    });
});
