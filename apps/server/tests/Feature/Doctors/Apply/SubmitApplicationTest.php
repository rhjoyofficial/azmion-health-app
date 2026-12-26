<?php

declare(strict_types=1);

use App\Modules\Doctors\Events\DoctorApplicationSubmitted;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorConsentRecord;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Foundation\SignIn\SignInFlow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;

/*
 * The last step (plan-WP-11 decisions 7, 9, 11, 17, 20): everything is there, the newest text is agreed to, and the
 * application is sent once.
 */

beforeEach(function (): void {
    $this->clock = ApplyFixtures::boot();
    $this->doctor = ApplyFixtures::applicant();
    ApplyFixtures::signIn($this->doctor);
});

/** @return list<string> */
function wp11a_history(Doctor $doctor): array
{
    return DB::table('doctor_status_history')->where('doctor_id', $doctor->id)->orderBy('changed_at')->orderBy('id')->get()
        ->map(fn (object $row): string => "{$row->from_status}>{$row->to_status}")->all();
}

/** A new published text, in both languages. */
function wp11a_newText(int $version): void
{
    foreach (['bn', 'en'] as $locale) {
        // One published text for each language (consent_documents_published_key_unique, WP-08).
        $old = (array) DB::table('consent_documents')->where('key', 'doctor_onboarding')->where('locale', $locale)->where('version', 1)->first();
        DB::table('consent_documents')->where('key', 'doctor_onboarding')->where('locale', $locale)->where('status', 'published')->update(['status' => 'retired']);
        DB::table('consent_documents')->insert([
            ...collect($old)->except(['id'])->all(),
            'id' => (string) Str::uuid7(), 'version' => $version,
        ]);
    }
}

it('sends the application with its consent, tells the doctor, and announces it', function (): void {
    Event::fake([DoctorApplicationSubmitted::class]);
    ApplyFixtures::complete($this->doctor);

    ApplyFixtures::submit()->assertStatus(303);

    $doctor = $this->doctor->refresh();
    $consent = DoctorConsentRecord::query()->sole();
    expect(ApplyFixtures::errors())->toBe([])
        ->and($doctor->status)->toBe('applied')
        ->and($doctor->submitted_at?->toIso8601ZuluString())->toBe('2027-01-15T06:00:00Z')
        ->and(wp11a_history($doctor))->toBe(['draft>applied'])
        ->and($consent->only(['doctor_id', 'action', 'method', 'given_by_user_id', 'device_session_id']))->toBe([
            'doctor_id' => $doctor->id, 'action' => 'given', 'method' => 'in_app_tick', 'given_by_user_id' => $doctor->user_id,
            'device_session_id' => session(SignInFlow::SESSION_DEVICE),
        ])
        ->and(DB::table('consent_documents')->where('id', $consent->consent_document_id)->value('locale'))->toBe(app()->getLocale())
        ->and(AccessFixtures::audits('doctor.application_submitted'))->toHaveCount(1)
        ->and(AccessFixtures::audits('doctor_consent.recorded'))->toHaveCount(1);
    Event::assertDispatchedTimes(DoctorApplicationSubmitted::class, 1);
    ApplyFixtures::props('/console/application', 'console/application/status');
});

it('names every part that is missing and sends nothing', function (): void {
    ApplyFixtures::paper($this->doctor, 'nid');
    ApplyFixtures::paper($this->doctor, 'degree_certificate', 'rejected');

    ApplyFixtures::submit()->assertStatus(303);
    expect(array_keys(ApplyFixtures::errors()))->toBe(['specialities', 'documents.bmdc_registration', 'documents.degree_certificate', 'documents.background']);

    $this->withHeaders(['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()])
        ->post('/console/application/submit', ['consent' => true, 'consent_version' => 1])
        ->assertStatus(422)->assertJsonPath('code', 'application_incomplete')->assertJsonCount(4, 'errors');
    expect($this->doctor->refresh()->status)->toBe('draft')->and(DoctorConsentRecord::query()->count())->toBe(0);
});

it('asks a specialist for the certificate, and does not count a speciality that was switched off', function (): void {
    ApplyFixtures::complete($this->doctor);
    $other = ApplyFixtures::applicant();
    $speciality = ApplyFixtures::speciality($other, isGp: false);
    foreach (['bmdc_registration', 'degree_certificate', 'nid', 'background'] as $code) {
        ApplyFixtures::paper($other, $code);
    }
    ApplyFixtures::signIn($other);
    ApplyFixtures::submit();
    expect(array_keys(ApplyFixtures::errors()))->toBe(['documents.specialist_certificate']);

    ApplyFixtures::paper($other, 'specialist_certificate');
    $speciality->update(['is_active' => false]);
    ApplyFixtures::submit();
    expect(array_keys(ApplyFixtures::errors()))->toContain('specialities');
});

it('sends nothing without the newest text agreed to', function (Closure $send): void {
    ApplyFixtures::complete($this->doctor);

    $send()->assertStatus(303);

    expect(array_unique(array_values(ApplyFixtures::errors())))->toBe([ApplyFixtures::words('doctor_consent_required')])
        ->and($this->doctor->refresh()->status)->toBe('draft')
        ->and(DoctorConsentRecord::query()->count())->toBe(0)
        ->and(wp11a_history($this->doctor))->toBe([]);
})->with([
    'no tick' => [fn () => ApplyFixtures::submit(consent: false)],
    'an older text than the newest' => [function () {
        wp11a_newText(2);

        return ApplyFixtures::submit(version: 1);
    }],
    'a version that does not exist' => [fn () => ApplyFixtures::submit(version: 9)],
]);

// The line broke after the refusal, so the page never read it and sends the same key again (review of wp/18a-failed, H1).
it('is sent when the parts that were missing are there now, also with the key of the refused press', function (): void {
    $key = (string) Str::uuid();
    ApplyFixtures::submit(key: $key)->assertStatus(303);
    expect(ApplyFixtures::errors())->not->toBe([]);

    ApplyFixtures::complete($this->doctor);
    ApplyFixtures::submit(key: $key)->assertStatus(303)->assertHeaderMissing('Idempotent-Replayed');

    expect($this->doctor->refresh()->status)->toBe('applied')->and(DoctorConsentRecord::query()->count())->toBe(1);
});

it('is sent once: a second press changes nothing', function (): void {
    ApplyFixtures::complete($this->doctor);
    $key = (string) Str::uuid();
    ApplyFixtures::submit(key: $key)->assertStatus(303);

    ApplyFixtures::submit(key: $key)->assertStatus(303)->assertHeader('Idempotent-Replayed');
    ApplyFixtures::submit()->assertStatus(303);
    expect(ApplyFixtures::errors())->toBe(['form' => ApplyFixtures::words('application_not_open')]);

    expect(wp11a_history($this->doctor))->toBe(['draft>applied'])->and(DoctorConsentRecord::query()->count())->toBe(1);
});

it('needs the key that makes a retry safe', function (): void {
    ApplyFixtures::complete($this->doctor);

    $this->withHeaders(['Accept' => 'application/json'])->post('/console/application/submit', ['consent' => true, 'consent_version' => 1])->assertStatus(400);
    expect($this->doctor->refresh()->status)->toBe('draft');
});

it('goes again after "more information", with a new consent and a new day', function (): void {
    $doctor = ApplyFixtures::applicant('changes_requested', ['submitted_at' => '2027-01-02 06:00:00+00']);
    ApplyFixtures::complete($doctor);
    ApplyFixtures::reviewed($doctor, 'request_changes', '2027-01-05 06:00:00+00', 'Please send the back of the certificate.');
    ApplyFixtures::signIn($doctor);
    expect(ApplyFixtures::props('/console/application', 'console/application/form')['reviewerMessage'])->toBe('Please send the back of the certificate.');

    ApplyFixtures::submit()->assertStatus(303);

    expect($doctor->refresh()->status)->toBe('applied')
        ->and($doctor->submitted_at?->toDateString())->toBe('2027-01-15')
        ->and(wp11a_history($doctor))->toBe(['changes_requested>applied']);
});

it('opens to a rejected doctor on the day, and spends the exception a reviewer made', function (): void {
    $doctor = ApplyFixtures::applicant('rejected', ['submitted_at' => '2027-01-02 06:00:00+00']);
    ApplyFixtures::complete($doctor);
    ApplyFixtures::reviewed($doctor, 'reject', '2027-01-10 06:00:00+00', 'Not readable.');
    ApplyFixtures::signIn($doctor);
    ApplyFixtures::submit()->assertStatus(303);
    expect(ApplyFixtures::errors())->toBe(['form' => ApplyFixtures::words('application_not_open')])
        ->and($doctor->refresh()->status)->toBe('rejected');

    $reviewer = AccessFixtures::staff(['ML']);
    Doctor::query()->whereKey($doctor->id)->update([
        'reapply_allowed_from' => '2027-01-15 06:00:00+00', 'erase_after' => '2028-01-15 06:00:00+00',
        'retention_override_by' => $reviewer->id, 'retention_override_reason' => 'Wrong scan',
    ]);
    ApplyFixtures::submit()->assertStatus(303);

    expect($doctor->refresh()->only(['status', 'reapply_allowed_from', 'erase_after', 'retention_override_by', 'retention_override_reason']))
        ->toBe(['status' => 'applied', 'reapply_allowed_from' => null, 'erase_after' => null, 'retention_override_by' => null, 'retention_override_reason' => null]);
});

it('tells the reviewers and the doctor when the texts are there', function (): void {
    ApplyFixtures::templates('doctor.application_received', 'staff.doctor_application_waiting');
    [$admin, $lead, $finance, $gone] = array_map(fn (string $role) => AccessFixtures::staff([$role]), ['ADM', 'ML', 'FIN', 'ML']);
    DB::table('user_roles')->where('user_id', $gone->id)->update(['revoked_at' => '2027-01-14 06:00:00+00']);
    ApplyFixtures::complete($this->doctor);

    ApplyFixtures::submit()->assertStatus(303);

    expect(AccessFixtures::notices($this->doctor->user, 'doctor.application_received'))->toBe(1)
        ->and(AccessFixtures::notices($admin, 'staff.doctor_application_waiting'))->toBe(1)
        ->and(AccessFixtures::notices($lead, 'staff.doctor_application_waiting'))->toBe(1)
        ->and(AccessFixtures::notices($finance, 'staff.doctor_application_waiting'))->toBe(0)
        ->and(AccessFixtures::notices($gone, 'staff.doctor_application_waiting'))->toBe(0)
        ->and(DB::table('notifications')->get()->toJson())->not->toContain($this->doctor->full_name);
});

it('is not stopped by a document that ended meanwhile: the reviewer decides that', function (): void {
    ApplyFixtures::complete($this->doctor);
    $this->clock->advance('1 minute');
    DoctorCredential::query()->where('type', 'bmdc_registration')->update(['expires_on' => '2026-01-01']);

    ApplyFixtures::submit()->assertStatus(303);
    expect($this->doctor->refresh()->status)->toBe('applied');
});
