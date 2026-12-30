<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Booking\Actions\Referrals\ProposeReferral;
use App\Modules\Booking\Models\Referral;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\ReferralWish;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PeopleFixtures;
use Tests\Support\ReferralFixtures as R;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/*
 * The doctor sends the patient on (plan-WP-12 decision 43, FL-42 step 1): only who serves the consult, only when it is over, never to
 * themselves and never to somebody of the patient's own side. The form DC-28 is WP-19's; it calls this Action.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    (new NotificationTemplateSeeder)->run();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = RosterFixtures::doctor(['DUT'], 'Farhana Haque');
    $this->login = RosterFixtures::login($this->doctor);
    $this->to = CalendarFixtures::doctor();
    $this->consult = R::over($this->user, $this->person, $this->doctor->id);
    $this->ask = function (array $wish = [], ?User $as = null): Referral {
        app()->forgetScopedInstances();

        return app(ProposeReferral::class)->handle($as ?? $this->login, new ReferralWish(...['consultId' => $this->consult, 'kind' => 'referral', 'toDoctorId' => $this->to, 'toSpecialityId' => null, 'reason' => R::REASON, ...$wish]));
    };
});

/** This login cares for the patient. */
function w12c_caresFor(string $userId): void
{
    $link = CaregiverLink::factory()->active()->create(['person_id' => test()->person->id, 'caregiver_user_id' => $userId, 'invited_by' => test()->user->id]);
    AccessGrant::factory()->create(['person_id' => test()->person->id, 'grantee_type' => 'user', 'grantee_id' => $userId, 'scope' => 'prescriptions', 'source' => 'caregiver_link',
        'caregiver_link_id' => $link->id, 'valid_from' => now()->subMinute(), 'granted_by' => test()->user->id]);
    app()->forgetScopedInstances();
}

it('waits for the patient, for as many days as the setting says, with the reason sealed', function (): void {
    MessageFixtures::setting('referral.valid_days', 14);
    $referral = ($this->ask)();
    $row = DB::table('audit_logs')->where('action', 'referral.proposed')->sole();

    expect([$referral->status, $referral->from_doctor_id, $referral->to_doctor_id, $referral->consent_record_id, $referral->booking_id])
        ->toBe(['proposed', $this->doctor->id, $this->to, null, null])
        ->and($referral->expires_at->toIso8601ZuluString())->toBe('2027-01-29T06:00:00Z')
        ->and($referral->reason_enc)->toBe(R::REASON)
        ->and(DB::table('referrals')->value('reason_enc'))->not->toContain('chest')
        ->and($row->subject_id)->toBe($referral->id)
        ->and($row->before.$row->after.$row->reason)->not->toContain('chest');
});

it('tells the person and the family manager in the app, without a name and without the reason, and no caregiver', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'consult_on_behalf']);
    $referral = ($this->ask)();

    $notice = PeopleFixtures::notice('referral.waits');
    expect([$notice->user_id, $notice->person_id, $notice->data])->toBe([$this->user->id, $this->person->id, ['id' => $referral->id, 'type' => 'referral']])
        ->and($notice->title.$notice->body)->not->toContain('Farhana')->not->toContain('chest')
        ->and(DB::table('notifications')->where('user_id', $caregiver->id)->where('template_key', 'referral.waits')->count())->toBe(0)
        ->and(DB::table('message_logs')->where('template_key', 'referral.waits')->count())->toBe(0);

    PeopleFixtures::web($this->user);
    [, $props] = PeopleFixtures::page('/app/notices');
    expect(json_encode($props, JSON_UNESCAPED_SLASHES))->toContain("/app/people/{$this->person->id}/referrals/{$referral->id}");
});

it('is not there for whoever does not serve this consult', function (): void {
    $other = RosterFixtures::login(RosterFixtures::doctor(['DUT'], 'Nasrin Jahan'));

    expect(fn () => ($this->ask)(as: $other))->toThrow(NotFoundHttpException::class)
        ->and(fn () => ($this->ask)(as: $this->user))->toThrow(NotFoundHttpException::class)
        ->and(fn () => ($this->ask)(['consultId' => (string) Str::uuid7()]))->toThrow(NotFoundHttpException::class);
    // The days in which the doctor still reads the record are over.
    $this->clock->advance('2 years');
    expect(fn () => ($this->ask)())->toThrow(NotFoundHttpException::class)->and(Referral::query()->count())->toBe(0);
});

it('comes after the consult, also before it is closed', function (): void {
    $coming = MyBookingFixtures::paid($this->user, $this->person->id, BookingFixtures::slot($this->doctor->id, '2027-01-17 09:00'));
    $ended = R::over($this->user, $this->person, $this->doctor->id, '2027-01-14 11:00', 'ended');

    expect(fn () => ($this->ask)(['consultId' => DB::table('consults')->where('booking_id', $coming->id)->value('id')]))->toThrow(BookingProblem::class, 'referral_too_early')
        ->and(($this->ask)(['consultId' => $ended])->status)->toBe('proposed');
});

it('refuses the doctor who asks, a doctor nobody can book, and a field that is switched off', function (): void {
    $hidden = CalendarFixtures::doctor();
    DB::table('doctors')->where('id', $hidden)->update(['is_bookable' => false, 'status' => 'suspended']);
    $field = CalendarFixtures::primary($hidden);
    DB::table('specialities')->where('id', $field)->update(['is_active' => false]);

    expect(fn () => ($this->ask)(['toDoctorId' => $this->doctor->id]))->toThrow(BookingProblem::class, 'referral_to_self')
        ->and(fn () => ($this->ask)(['toDoctorId' => $hidden]))->toThrow(BookingProblem::class, 'referral_doctor_unknown')
        ->and(fn () => ($this->ask)(['toDoctorId' => (string) Str::uuid7()]))->toThrow(BookingProblem::class, 'referral_doctor_unknown')
        ->and(fn () => ($this->ask)(['toDoctorId' => null, 'toSpecialityId' => $field]))->toThrow(BookingProblem::class, 'referral_speciality_unknown')
        ->and(Referral::query()->count())->toBe(0);
});

it('keeps both doctors off the side of the patient, and tells the one who asks no reason', function (): void {
    w12c_caresFor((string) DB::table('doctors')->where('id', $this->to)->value('user_id'));
    try {
        ($this->ask)();
        $words = null;
    } catch (BookingProblem $problem) {
        $words = $problem->words();
    }
    expect($words)->toBe(__('booking_errors.own_doctor_other'));

    w12c_caresFor($this->login->id);
    expect(fn () => ($this->ask)(['toDoctorId' => CalendarFixtures::doctor()]))->toThrow(BookingProblem::class, 'referral_own_side')
        ->and(Referral::query()->count())->toBe(0);
});

it('keeps one open referral of a kind, and takes a new one after a no', function (): void {
    $first = ($this->ask)();
    expect(fn () => ($this->ask)())->toThrow(BookingProblem::class, 'referral_open_already')
        ->and(($this->ask)(['kind' => 'second_opinion', 'toDoctorId' => null, 'toSpecialityId' => CalendarFixtures::primary($this->to)])->kind)->toBe('second_opinion');

    DB::table('referrals')->where('id', $first->id)->update(['status' => 'declined', 'decided_at' => now()]);
    expect(($this->ask)()->status)->toBe('proposed');
});

it('takes the place of one whose days are over but that no job has closed yet', function (): void {
    $first = ($this->ask)();
    DB::table('referrals')->where('id', $first->id)->update(['expires_at' => now()]);

    expect(($this->ask)()->status)->toBe('proposed')->and(R::state($first)[0])->toBe('expired');
});

describe('in the app of the doctor', function (): void {
    beforeEach(function (): void {
        $this->post = fn (array $data, ?array $app = null) => PeopleFixtures::api('POST', '/api/v1/referrals', ['consult_id' => $this->consult, 'kind' => 'referral', 'to_doctor_id' => $this->to, 'reason' => R::REASON, ...$data],
            [...($app ?? MyBookingFixtures::doctorApp($this->login)), 'Idempotency-Key' => (string) Str::uuid()]);
    });

    it('answers in the shape of openapi.yaml', function (): void {
        $answer = ($this->post)([])->assertCreated();
        OpenApiAnswer::assertMatches('/referrals', 'post', $answer);
        expect($answer->json('data.status'))->toBe('proposed')->and((string) $answer->getContent())->not->toContain('chest');
        OpenApiAnswer::assertMatches('/referrals', 'post', ($this->post)([])->assertStatus(409));
        OpenApiAnswer::assertMatches('/referrals', 'post', ($this->post)(['consult_id' => (string) Str::uuid7()])->assertNotFound());
    });

    it('checks what is sent', function (array $wrong, string $field): void {
        ($this->post)($wrong)->assertStatus(422)->assertJsonPath("errors.{$field}.0", fn (?string $words): bool => is_string($words) && $words !== '');
        expect(Referral::query()->count())->toBe(0);
    })->with([
        'no reason' => [['reason' => ''], 'reason'],
        'a reason of one word' => [['reason' => 'heart'], 'reason'],
        'a reason without an end' => [['reason' => str_repeat('a', 2001)], 'reason'],
        'another kind' => [['kind' => 'transfer'], 'kind'],
        'nobody to go to' => [['to_doctor_id' => null], 'to_doctor_id'],
        'two to go to' => [['to_speciality_id' => '0194d2a0-0000-7000-8000-000000000001'], 'to_speciality_id'],
        'no consult' => [['consult_id' => 'x'], 'consult_id'],
    ]);

    it('is closed to the app of a patient', function (): void {
        ($this->post)([], PeopleFixtures::app($this->user))->assertForbidden();
    });
});
