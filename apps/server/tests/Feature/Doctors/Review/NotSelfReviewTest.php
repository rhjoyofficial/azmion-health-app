<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Actions\Review\CorrectBmdcNumber;
use App\Modules\Doctors\Actions\Review\CorrectCredentialDates;
use App\Modules\Doctors\Actions\Review\DecideApplication;
use App\Modules\Doctors\Actions\Review\DecideCredential;
use App\Modules\Doctors\Actions\Review\DecideProfileChange;
use App\Modules\Doctors\Actions\Review\SetApplicationRetention;
use App\Modules\Doctors\Actions\Review\SetDoctorStatus;
use App\Modules\Doctors\Actions\Review\StartReview;
use App\Modules\Doctors\Actions\Review\UpdateDoctorIdentity;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Support\CredentialChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\ReviewFixtures;

/*
 * Nobody decides about themselves (plan-WP-11 decision 21; group B's Actions). The reviewer has a doctor login of their own:
 * once with the phone number of the staff login, once only with the BMDC number of the staff profile.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
    AccessFixtures::sampleModeOff();
});

/** @return array<string, array{string, Closure(User, Doctor): mixed}> */
function wp11b_ownActs(): array
{
    $version = fn (Doctor $d): string => ReviewFixtures::version('doctors', $d->id);

    return [
        'start the review' => ['applied', fn (User $u, Doctor $d) => app(StartReview::class)->handle($u, $d->id, $version($d))],
        'approve' => ['applied', fn (User $u, Doctor $d) => app(DecideApplication::class)->handle($u, $d->id, 'approve', ReviewFixtures::ticks(),
            array_map(CredentialChoice::from(...), ReviewFixtures::choices($d)), null, $version($d))],
        'reject' => ['applied', fn (User $u, Doctor $d) => app(DecideApplication::class)->handle($u, $d->id, 'reject', [], [], 'x', $version($d))],
        'ask for changes' => ['under_review', fn (User $u, Doctor $d) => app(DecideApplication::class)->handle($u, $d->id, 'request_changes', [], [], 'x', $version($d))],
        'keep longer' => ['rejected', fn (User $u, Doctor $d) => app(SetApplicationRetention::class)->handle($u, $d->id, null, '2027-06-01', 'x', $version($d))],
        'judge a document' => ['approved', function (User $u, Doctor $d): void {
            $paper = ReviewFixtures::paper($d, 'degree_certificate');
            app(DecideCredential::class)->handle($u, $d->id, $paper->id, CredentialChoice::from(['decision' => 'verified']), ReviewFixtures::version('doctor_credentials', $paper->id));
        }],
        'correct the dates of a document' => ['approved', function (User $u, Doctor $d): void {
            $paper = DoctorCredential::query()->where('doctor_id', $d->id)->where('type', 'bmdc_registration')->sole();
            app(CorrectCredentialDates::class)->handle($u, $d->id, $paper->id, null, '2029-01-01', 'x', ReviewFixtures::version('doctor_credentials', $paper->id));
        }],
        'suspend' => ['approved', fn (User $u, Doctor $d) => app(SetDoctorStatus::class)->handle($u, $d->id, 'suspend', 'x', $version($d))],
        'bring back' => ['suspended', fn (User $u, Doctor $d) => app(SetDoctorStatus::class)->handle($u, $d->id, 'reinstate', 'x', $version($d))],
        'hide' => ['approved', fn (User $u, Doctor $d) => app(SetDoctorStatus::class)->handle($u, $d->id, 'hide', 'x', $version($d))],
        'mark as left' => ['approved', fn (User $u, Doctor $d) => app(SetDoctorStatus::class)->handle($u, $d->id, 'mark_left', 'x', $version($d))],
        'rename' => ['approved', fn (User $u, Doctor $d) => app(UpdateDoctorIdentity::class)->identity($u, $d->id,
            ['name' => 'Dr. X', 'title' => null, 'sex' => 'female', 'qualifications' => []], 'x', $version($d))],
        'change specialities' => ['approved', fn (User $u, Doctor $d) => app(UpdateDoctorIdentity::class)->specialities($u, $d->id,
            [CalendarFixtures::primary($d->id)], CalendarFixtures::primary($d->id), 'x', $version($d))],
        'correct the BMDC number' => ['approved', fn (User $u, Doctor $d) => app(CorrectBmdcNumber::class)->handle($u, $d->id, 'A-55555', 'x', $version($d))],
        'accept a new bio' => ['approved', fn (User $u, Doctor $d) => app(DecideProfileChange::class)->handle($u, $d->id, true, null, $version($d))],
    ];
}

it('is refused for the own record, by phone and by BMDC number, and nothing is written', function (string $act, string $same): void {
    [$status, $work] = wp11b_ownActs()[$act];
    $values = ['bmdc_number' => 'A-11111', 'pending_bio_en' => 'new', 'pending_submitted_at' => '2027-01-14 06:00:00+00'];
    $doctor = in_array($status, ['approved', 'suspended'], true)
        ? ReviewFixtures::doctor(values: [...$values, 'status' => $status])
        : ReviewFixtures::application($status, ['bmdc_number' => 'A-11111']);
    $reviewer = AccessFixtures::actor(['ML']);
    if ($same === 'phone') {
        DB::update('UPDATE users SET phone_enc = d.phone_enc, phone_hash = d.phone_hash FROM users d WHERE users.id = ? AND d.id = ?', [$reviewer->id, $doctor->user_id]);
    } else {
        AccessFixtures::profile($reviewer, 'Reviewer', 'A11111');
    }
    $before = (array) DB::table('doctors')->where('id', $doctor->id)->first();

    expect(ReviewFixtures::refusal(fn () => $work($reviewer, $doctor)))->toBe(['own_record', 403])
        ->and((array) DB::table('doctors')->where('id', $doctor->id)->first())->toBe($before);
})->with(fn (): array => array_keys(wp11b_ownActs()))->with(['phone', 'BMDC number']);
