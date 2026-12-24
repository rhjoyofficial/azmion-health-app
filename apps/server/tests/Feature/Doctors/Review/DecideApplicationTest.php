<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Doctors\Actions\Review\DecideApplication;
use App\Modules\Doctors\Actions\Review\StartReview;
use App\Modules\Doctors\Events\DoctorApproved;
use App\Modules\Doctors\Events\DoctorStatusChanged;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorApprovalReview;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Support\CredentialChoice;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Payments\Models\DoctorFeeOffer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AccessFixtures;
use Tests\Support\ReviewFixtures;

/*
 * The decision about an application (plan-WP-11 decisions 20 to 22; group B). An approval lets a person treat patients: a
 * complete application is approved, and then each test takes ONE thing away and sees it refused with nothing written.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    ReviewFixtures::templates('doctor.application_approved', 'doctor.application_rejected', 'doctor.application_changes_requested', 'security.doctor_approved');
    $this->admin = AccessFixtures::staff(['ADM']);
    $this->reviewer = AccessFixtures::actor(['ML']);
});

/**
 * The decision as the controller calls it.
 *
 * @param  array<string, mixed>  $input  ticks, choices, reason, version, by
 */
function wp11b_decide(Doctor $doctor, string $decision = 'approve', array $input = []): string
{
    $choices = array_map(CredentialChoice::from(...), $input['choices'] ?? ReviewFixtures::choices($doctor));

    return app(DecideApplication::class)->handle($input['by'] ?? test()->reviewer, $doctor->id, $decision, $input['ticks'] ?? ReviewFixtures::ticks(),
        $choices, $input['reason'] ?? null, $input['version'] ?? ReviewFixtures::version('doctors', $doctor->id));
}

/** Nothing of a refused decision is kept. */
function wp11b_untouched(Doctor $doctor, string $status = 'applied'): void
{
    expect($doctor->refresh()->status)->toBe($status)
        ->and($doctor->is_bookable)->toBeFalse()
        ->and($doctor->approved_at)->toBeNull()
        ->and(DoctorApprovalReview::query()->where('doctor_id', $doctor->id)->exists())->toBeFalse()
        ->and(DoctorCredential::query()->where('doctor_id', $doctor->id)->where('status', '<>', 'pending')->exists())->toBeFalse()
        ->and(wp11b_roles($doctor))->toBe([])
        ->and(AccessFixtures::audits('doctor.application_decided'))->toBe([])
        ->and(ReviewFixtures::notices($doctor->user_id))->toBe([]);
}

/** @return list<string> */
function wp11b_roles(Doctor $doctor): array
{
    return array_values(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_id', $doctor->user_id)
        ->whereNull('revoked_at')->orderBy('code')->pluck('code')->all());
}

describe('an approval', function (): void {
    it('makes the applicant a doctor who can be booked, in one step, and tells the doctor and every admin', function (string $status): void {
        Event::fake([DoctorApproved::class, DoctorStatusChanged::class]);
        $doctor = ReviewFixtures::application($status);

        expect(wp11b_decide($doctor, input: ['choices' => ReviewFixtures::choices($doctor, ['bmdc_registration' => ['expires_on' => '2029-06-30', 'note' => 'register seen']])]))->toBe('approved');

        $doctor->refresh();
        $registration = DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', 'bmdc_registration')->sole();
        expect($doctor->status)->toBe('approved')
            ->and($doctor->is_bookable)->toBeTrue()
            ->and($doctor->credentials_valid_until?->format('Y-m-d'))->toBe('2029-06-30')
            ->and($doctor->approved_by)->toBe($this->reviewer->id)
            ->and($doctor->approved_at?->format('Y-m-d H:i:s'))->toBe('2027-01-15 06:00:00')
            ->and(wp11b_roles($doctor))->toBe(['DOC'])
            ->and($registration->only(['status', 'verified_by', 'check_note']))->toBe(['status' => 'verified', 'verified_by' => $this->reviewer->id, 'check_note' => 'register seen'])
            ->and(DoctorCredential::query()->where('doctor_id', $doctor->id)->where('status', 'verified')->count())->toBe(4)
            ->and(DB::table('doctor_calendars')->where('doctor_id', $doctor->id)->exists())->toBeTrue()
            ->and(DB::table('user_roles')->where('user_id', $doctor->user_id)->value('granted_by'))->toBe($this->reviewer->id)
            ->and(ReviewFixtures::notices($doctor->user_id))->toBe(['doctor.application_approved'])
            ->and(ReviewFixtures::notices($this->admin->id))->toBe(['security.doctor_approved']);
        $history = DB::table('doctor_status_history')->where('doctor_id', $doctor->id)->sole();
        expect([$history->from_status, $history->to_status, $history->changed_by])->toBe([$status, 'approved', $this->reviewer->id]);
        Event::assertDispatched(DoctorApproved::class, fn (DoctorApproved $e): bool => $e->doctorId === $doctor->id && $e->approvedBy === $this->reviewer->id);
        Event::assertDispatched(DoctorStatusChanged::class, fn (DoctorStatusChanged $e): bool => [$e->from, $e->to] === [$status, 'approved']);
    })->with(['applied', 'under_review']);

    it('keeps the checklist with the words of that day', function (): void {
        $doctor = ReviewFixtures::application();
        ReviewFixtures::setting('doctors.approval_checklist', ['register opened', 'face compared']);
        wp11b_decide($doctor);
        ReviewFixtures::setting('doctors.approval_checklist', ['something else']);

        $items = DoctorApprovalReview::query()->where('doctor_id', $doctor->id)->sole()->checklist['items'];
        expect(array_column($items, 'text'))->toBe(['register opened', 'face compared'])
            ->and(array_column($items, 'is_ticked'))->toBe([true, true]);
    });

    it('is refused, with nothing written, when one thing is missing', function (Closure $break, string $code): void {
        $doctor = ReviewFixtures::application();
        $input = $break($doctor) ?? [];

        expect(ReviewFixtures::refusal(fn () => wp11b_decide($doctor, input: $input)))->toBe([$code, 422]);
        wp11b_untouched($doctor);
    })->with([
        'an item that is not ticked' => [fn (): array => ['ticks' => array_slice(ReviewFixtures::ticks(), 1)], 'checklist_not_complete'],
        'a tick for words that changed meanwhile' => [function (): array {
            $ticks = ReviewFixtures::ticks();
            ReviewFixtures::setting('doctors.approval_checklist', ['a new question']);

            return ['ticks' => $ticks];
        }, 'checklist_not_complete'],
        'a document nobody judged' => [fn (Doctor $d): array => ['choices' => array_slice(ReviewFixtures::choices($d), 1)], 'documents_missing'],
        'a required document that is refused' => [fn (Doctor $d): array => ['choices' => ReviewFixtures::choices($d, ['nid' => ['decision' => 'rejected', 'reason' => 'Not readable']])], 'documents_missing'],
        'a document that was never sent' => [function (Doctor $d): void {
            DoctorCredential::query()->where('doctor_id', $d->id)->where('type', 'background')->delete();
        }, 'documents_missing'],
        'the certificate of a specialist' => [function (Doctor $d): void {
            DB::table('specialities')->update(['is_gp' => false]);
        }, 'documents_missing'],
        'a registration that ends today' => [fn (Doctor $d): array => ['choices' => ReviewFixtures::choices($d, ['bmdc_registration' => ['expires_on' => '2027-01-15']])], 'credential_ended'],
        'a registration with no end' => [function (Doctor $d): array {
            DoctorCredential::query()->where('doctor_id', $d->id)->where('type', 'bmdc_registration')->update(['expires_on' => null]);

            return ['choices' => ReviewFixtures::choices($d)];
        }, 'credential_end_missing'],
        'a registration that ends in 45 years' => [fn (Doctor $d): array => ['choices' => ReviewFixtures::choices($d, ['bmdc_registration' => ['expires_on' => '2072-12-31']])], 'credential_too_long'],
        'a date that is no day' => [fn (Doctor $d): array => ['choices' => ReviewFixtures::choices($d, ['bmdc_registration' => ['expires_on' => '2029-02-30']])], 'credential_date_wrong'],
        'issued tomorrow' => [fn (Doctor $d): array => ['choices' => ReviewFixtures::choices($d, ['bmdc_registration' => ['issued_on' => '2027-01-16']])], 'credential_issued_later'],
        'no primary speciality' => [function (Doctor $d): void {
            DB::table('doctor_specialities')->where('doctor_id', $d->id)->delete();
        }, 'primary_speciality_missing'],
        'a primary speciality that is switched off' => [function (Doctor $d): void {
            DB::table('specialities')->update(['is_active' => false]);
        }, 'primary_speciality_missing'],
        'a consent that was never given' => [function (Doctor $d): void {
            DB::unprepared('ALTER TABLE doctor_consent_records DISABLE TRIGGER USER');
            DB::table('doctor_consent_records')->where('doctor_id', $d->id)->delete();
            DB::unprepared('ALTER TABLE doctor_consent_records ENABLE TRIGGER USER');
        }, 'doctor_consent_required'],
        'a consent to an older text' => [function (Doctor $d): void {
            $row = (array) DB::table('consent_documents')->where('key', 'doctor_onboarding')->where('status', 'published')->first();
            unset($row['id']);
            // One published text of a kind at a time (WP-08).
            DB::table('consent_documents')->where('key', 'doctor_onboarding')->where('locale', $row['locale'])->where('status', 'published')->update(['status' => 'retired']);
            DB::table('consent_documents')->insert([...$row, 'version' => $row['version'] + 1]);
        }, 'doctor_consent_required'],
    ]);

    it('counts a document that was accepted in an earlier round', function (): void {
        $doctor = ReviewFixtures::application();
        DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', 'nid')->sole()
            ->update(['status' => 'verified', 'verified_by' => $this->admin->id, 'verified_at' => '2027-01-10 00:00:00+00']);

        expect(wp11b_decide($doctor))->toBe('approved');
    });

    it('does not count one that was accepted and has ended since, whatever its kind', function (string $endsOn, bool $isApproved): void {
        $doctor = ReviewFixtures::application();
        DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', 'background')->sole()
            ->update(['status' => 'verified', 'verified_by' => $this->admin->id, 'verified_at' => '2027-01-10 00:00:00+00', 'expires_on' => $endsOn]);

        if ($isApproved) {
            expect(wp11b_decide($doctor))->toBe('approved');

            return;
        }
        expect(ReviewFixtures::refusal(fn () => wp11b_decide($doctor)))->toBe(['documents_missing', 422])
            ->and($doctor->refresh()->status)->toBe('applied');
    })->with([
        'ended yesterday, and the job has not run' => ['2027-01-14', false],
        'ends today' => ['2027-01-15', false],
        'ends tomorrow' => ['2027-01-16', true],
    ]);

    it('takes one accepted document of a kind of which only one may stand', function (string $type): void {
        $doctor = ReviewFixtures::application();
        ReviewFixtures::paper($doctor, $type, values: $type === 'bmdc_registration' ? ['expires_on' => '2028-12-31'] : []);

        expect(ReviewFixtures::refusal(fn () => wp11b_decide($doctor)))->toBe(['one_document_only', 422]);
        wp11b_untouched($doctor);
    })->with(['bmdc_registration', 'nid']);

    it('takes two of a kind of which more may stand', function (): void {
        $doctor = ReviewFixtures::application();
        ReviewFixtures::paper($doctor, 'degree_certificate');

        expect(wp11b_decide($doctor))->toBe('approved')
            ->and(DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', 'degree_certificate')->where('status', 'verified')->count())->toBe(2);
    });

    it('leaves an optional document that waits for later', function (): void {
        $doctor = ReviewFixtures::application();
        $choices = ReviewFixtures::choices($doctor);
        $other = ReviewFixtures::paper($doctor, 'other');

        expect(wp11b_decide($doctor, input: ['choices' => $choices]))->toBe('approved')
            ->and($other->refresh()->status)->toBe('pending');
    });

    it('is refused when a working doctor has the number, however it is written, and nothing of it is kept', function (): void {
        ReviewFixtures::doctor(values: ['bmdc_number' => 'SAMPLE-90-01']);
        $doctor = ReviewFixtures::application(values: ['bmdc_number' => 'SAMPLE-9001']);

        expect(ReviewFixtures::refusal(fn () => wp11b_decide($doctor)))->toBe(['bmdc_number_in_use', 409]);
        wp11b_untouched($doctor);
    });

    it('cannot judge the document of another doctor', function (): void {
        $doctor = ReviewFixtures::application();
        $foreign = ReviewFixtures::paper(ReviewFixtures::application(), 'other');

        expect(fn () => wp11b_decide($doctor, input: ['choices' => [...ReviewFixtures::choices($doctor), $foreign->id => ['decision' => 'verified']]]))
            ->toThrow(ModelNotFoundException::class);
        wp11b_untouched($doctor);
        expect($foreign->refresh()->status)->toBe('pending');
    });
});

describe('who decides', function (): void {
    it('needs the key, a staff login and a fresh confirmation', function (Closure $who, string $refusal): void {
        $doctor = ReviewFixtures::application();
        $user = $who();

        expect(fn () => wp11b_decide($doctor, input: ['by' => $user]))->toThrow($refusal);
        wp11b_untouched($doctor);
    })->with([
        'operations without the key' => [fn (): User => AccessFixtures::actor(['OPS']), AuthorizationException::class],
        'finance' => [fn (): User => AccessFixtures::actor(['FIN']), AuthorizationException::class],
        'an old confirmation' => [fn (): User => AccessFixtures::actor(['ML'], stepUp: false), AuthProblem::class],
    ]);

    it('works on the page it saw: a second decision and an old page are refused', function (): void {
        $doctor = ReviewFixtures::application();
        $version = ReviewFixtures::version('doctors', $doctor->id);
        $choices = ReviewFixtures::choices($doctor);
        $this->clock->advance('1 second');
        wp11b_decide($doctor, 'request_changes', ['reason' => 'A better scan, please.', 'version' => $version]);

        expect(fn () => wp11b_decide($doctor, input: ['version' => $version, 'choices' => $choices]))->toThrow(StaleWrite::class)
            ->and(ReviewFixtures::refusal(fn () => wp11b_decide($doctor, input: ['choices' => $choices])))->toBe(['application_already_decided', 409])
            ->and($doctor->refresh()->status)->toBe('changes_requested');
    });

    it('knows no application that was never sent, and none that is erased', function (): void {
        $draft = ReviewFixtures::application('draft');
        $erased = ReviewFixtures::application('changes_requested');
        DB::table('doctors')->where('id', $erased->id)->update(['erased_at' => '2027-01-14 00:00:00+00']);

        foreach ([$draft, $erased] as $doctor) {
            expect(fn () => wp11b_decide($doctor))->toThrow(ModelNotFoundException::class);
        }
    });
});

describe('a no and a "more information"', function (): void {
    it('needs a reason, keeps what was judged, and tells the doctor', function (string $decision, string $status, string $notice): void {
        $doctor = ReviewFixtures::application();
        $choices = ReviewFixtures::choices($doctor, ['nid' => ['decision' => 'rejected', 'reason' => 'The back side is missing']]);

        expect(ReviewFixtures::refusal(fn () => wp11b_decide($doctor, $decision, ['choices' => $choices, 'reason' => '  '])))->toBe(['reason_missing', 422]);
        wp11b_untouched($doctor);

        expect(wp11b_decide($doctor, $decision, ['choices' => $choices, 'ticks' => [], 'reason' => 'The back of the ID card is missing.']))->toBe($status)
            ->and($doctor->refresh()->is_bookable)->toBeFalse()
            ->and(wp11b_roles($doctor))->toBe([])
            ->and(DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', 'nid')->sole()->only(['status', 'check_note', 'verified_by']))
            ->toBe(['status' => 'rejected', 'check_note' => 'The back side is missing', 'verified_by' => null])
            ->and(DoctorCredential::query()->where('doctor_id', $doctor->id)->where('status', 'verified')->count())->toBe(3)
            ->and(ReviewFixtures::notices($doctor->user_id))->toBe([$notice])
            ->and(ReviewFixtures::notices($this->admin->id))->toBe([])
            ->and(AccessFixtures::audits('doctor.application_decided')[0]->reason)->toBe('The back of the ID card is missing.');
        $review = DoctorApprovalReview::query()->where('doctor_id', $doctor->id)->sole();
        expect([$review->decision, $review->reason, $review->reviewer_id])->toBe([$decision, 'The back of the ID card is missing.', $this->reviewer->id]);
    })->with([
        ['reject', 'rejected', 'doctor.application_rejected'],
        ['request_changes', 'changes_requested', 'doctor.application_changes_requested'],
    ]);

    it('ends the open fee offer of a rejected application, and of no other decision', function (string $decision, string $offerStatus): void {
        $doctor = ReviewFixtures::application();
        $offer = DoctorFeeOffer::factory()->create(['doctor_id' => $doctor->id, 'status' => 'open']);
        wp11b_decide($doctor, $decision, ['choices' => [], 'reason' => 'Because.']);

        expect($offer->refresh()->status)->toBe($offerStatus);
    })->with([['reject', 'withdrawn'], ['request_changes', 'open']]);

    it('refuses a text that would reach the wrong reader', function (array $choice): void {
        $doctor = ReviewFixtures::application();

        expect(ReviewFixtures::refusal(fn () => wp11b_decide($doctor, 'request_changes', ['choices' => ReviewFixtures::choices($doctor, ['nid' => $choice]), 'reason' => 'x'])))
            ->toBe(['credential_text_misplaced', 422]);
        wp11b_untouched($doctor);
    })->with([
        'a note for colleagues on a refusal' => [['decision' => 'rejected', 'reason' => 'a', 'note' => 'same scan as Dr X']],
        'a reason on an accepted document' => [['decision' => 'verified', 'reason' => 'a']],
    ]);
});

describe('start review', function (): void {
    it('moves a waiting application once and says who began', function (): void {
        $doctor = ReviewFixtures::application();
        $start = fn (User $by) => app(StartReview::class)->handle($by, $doctor->id, ReviewFixtures::version('doctors', $doctor->id));
        $start($this->reviewer);

        $row = DB::table('doctor_status_history')->where('doctor_id', $doctor->id)->sole();
        expect([$row->from_status, $row->to_status, $row->changed_by])->toBe(['applied', 'under_review', $this->reviewer->id])
            ->and(AccessFixtures::audits('doctor.status_changed'))->toHaveCount(1)
            ->and(ReviewFixtures::refusal(fn () => $start($this->reviewer)))->toBe(['application_not_waiting', 409])
            ->and(fn () => app(StartReview::class)->handle($this->reviewer, $doctor->id, 'W/"00000000000000000000000000000000"'))->toThrow(StaleWrite::class)
            // It is no lock: another reviewer decides.
            ->and(wp11b_decide($doctor, input: ['by' => AccessFixtures::actor(['ML'])]))->toBe('approved');
    });

    it('is not for a draft and not without the key', function (): void {
        $draft = ReviewFixtures::application('draft');
        expect(fn () => app(StartReview::class)->handle($this->reviewer, $draft->id, ReviewFixtures::version('doctors', $draft->id)))->toThrow(ModelNotFoundException::class);

        $doctor = ReviewFixtures::application();
        expect(fn () => app(StartReview::class)->handle(AccessFixtures::actor(['OPS']), $doctor->id, ReviewFixtures::version('doctors', $doctor->id)))->toThrow(AuthorizationException::class);
    });
});

it('writes no number and no note in clear into the log', function (): void {
    $doctor = ReviewFixtures::application(values: ['bmdc_number' => 'SAMPLE-12345']);
    wp11b_decide($doctor, input: ['choices' => ReviewFixtures::choices($doctor, ['bmdc_registration' => ['note' => 'MARKER-NOTE']])]);

    $log = json_encode(array_map(fn (object $row): array => array_filter((array) $row, is_string(...)), AccessFixtures::audits('doctor_credential.decided')), JSON_THROW_ON_ERROR);
    expect($log)->not->toContain('12345')->not->toContain('MARKER-NOTE')->toContain('...345');
});

it('throws the refusal as an answer a page can show', function (): void {
    expect((new DoctorProblem('documents_missing', 422, 'credentials', 'doctors_admin'))->words())->not->toBe('documents_missing');
});
