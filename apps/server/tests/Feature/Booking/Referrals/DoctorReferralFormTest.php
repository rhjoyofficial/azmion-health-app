<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Booking\Support\ReferralWish;
use App\Modules\Booking\Support\RuleSnapshot;
use App\Modules\Foundation\SignIn\Surface;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\ReferralFixtures as R;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/* The form DC-28 in the workspace (plan-WP-19 decision 28). Who may ask and what is refused is ProposeReferralTest's; here is what the page gets and sends. */

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    (new NotificationTemplateSeeder)->run();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = RosterFixtures::doctor(['DUT'], 'Farhana Haque');
    $this->to = CalendarFixtures::doctor();
    DB::table('doctors')->where('id', $this->to)->update(['full_name' => 'Kamal Uddin']);
    $this->consult = R::over($this->user, $this->person, $this->doctor->id, status: 'ended');
    $this->at = "/console/consults/{$this->consult}";
    OfficeFixtures::signIn(RosterFixtures::login($this->doctor), Surface::Console);
});

/** @param  array<string, mixed>  $wish */
function dc28_send(array $wish = []): TestResponse
{
    app()->forgetScopedInstances();

    return test()->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
        ->postJson(test()->at.'/referral', ['kind' => 'referral', 'to_doctor_id' => test()->to, 'to_speciality_id' => null, 'reason' => R::REASON, ...$wish]);
}

/** @return array<string, mixed>|null what the workspace knows of it */
function dc28_offer(): ?array
{
    app()->forgetScopedInstances();
    // As it was sold: the page of the call names what comes back.
    foreach (DB::table('bookings')->whereNull('rules->fullRefundHours')->get(['id', 'speciality_id']) as $sold) {
        DB::table('bookings')->where('id', $sold->id)->update(['rules' => json_encode(RuleSnapshot::now(app(SettingsService::class), (string) $sold->speciality_id)->toArray())]);
    }

    return test()->get(test()->at.'/work')->assertOk()->viewData('page')['props']['consult']['referral'];
}

it('is offered in the workspace when the call is over, with the kinds that are not open yet', function (): void {
    expect(dc28_offer())->toBe([
        'url' => "{$this->at}/referral", 'kinds' => ['referral', 'second_opinion'], 'validDays' => 30,
        'reasonMin' => ReferralWish::REASON_MIN, 'reasonMax' => ReferralWish::REASON_MAX,
    ]);
    dc28_send()->assertCreated();
    expect(dc28_offer()['kinds'])->toBe(['second_opinion']);
    // Its days are over: the patient can be asked again.
    DB::table('referrals')->update(['created_at' => now()->subDays(40), 'expires_at' => now()->subDay()]);
    expect(dc28_offer()['kinds'])->toBe(['referral', 'second_opinion']);
});

it('is not offered before the end of the call, and not to somebody of the patient\'s own side', function (): void {
    $coming = MyBookingFixtures::paid($this->user, $this->person->id, BookingFixtures::slot($this->doctor->id, '2027-01-17 09:00'));
    $over = $this->at;
    $this->at = '/console/consults/'.DB::table('consults')->where('booking_id', $coming->id)->value('id');
    expect(dc28_offer())->toBeNull();
    $this->getJson("{$this->at}/referral")->assertNotFound();

    $this->at = $over;
    CaregiverLink::factory()->active()->create(['person_id' => $this->person->id, 'caregiver_user_id' => $this->doctor->user_id, 'invited_by' => $this->user->id]);
    expect(dc28_offer())->toBeNull();
});

it('finds doctors by name and page by page, and never the doctor who asks', function (): void {
    $all = $this->getJson("{$this->at}/referral")->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
    expect(collect($all['doctors']['data'])->pluck('id'))->toContain($this->to)->not->toContain($this->doctor->id)
        ->and(collect($all['specialities'])->pluck('id'))->toContain(CalendarFixtures::primary($this->to))
        ->and($all['doctors']['nextCursor'])->toBeNull();
    $found = $this->getJson("{$this->at}/referral?q=kamal")->assertOk()->json('doctors.data');
    expect($found)->toHaveCount(1)->and($found[0])->toHaveKeys(['id', 'name', 'line', 'specialities'])->and($found[0]['name'])->toContain('Kamal Uddin');

    foreach (range(1, 10) as $n) {
        CalendarFixtures::doctor();
    }
    $first = $this->getJson("{$this->at}/referral")->json('doctors');
    $next = $this->getJson("{$this->at}/referral?cursor=".$first['nextCursor'])->assertOk()->json('doctors');
    expect(collect([...$first['data'], ...$next['data']])->pluck('id')->unique())->toHaveCount(11)->and($next['nextCursor'])->toBeNull();
    $this->getJson("{$this->at}/referral?cursor=%25%25")->assertUnprocessable();
});

it('asks the patient, and says nothing of the reason in its answer', function (): void {
    $answer = dc28_send(['kind' => 'second_opinion', 'to_doctor_id' => null, 'to_speciality_id' => CalendarFixtures::primary($this->to)])->assertCreated();

    expect($answer->json())->toHaveKeys(['data.id', 'data.status', 'data.expires_at'])->and((string) $answer->getContent())->not->toContain('chest')
        ->and(DB::table('referrals')->sole())->from_consult_id->toBe($this->consult)->kind->toBe('second_opinion')->status->toBe('proposed');
});

it('counts the consult of the address, whatever is sent', function (): void {
    $other = R::over($this->user, $this->person, $this->doctor->id, '2027-01-14 11:00', 'ended');
    dc28_send(['consult_id' => $other])->assertCreated();

    expect(DB::table('referrals')->sole()->from_consult_id)->toBe($this->consult);
});

it('names the field that is wrong, and the words of a refusal', function (): void {
    dc28_send(['reason' => 'short'])->assertUnprocessable()->assertJsonValidationErrors('reason');
    dc28_send(['to_doctor_id' => null])->assertUnprocessable()->assertJsonValidationErrors('to_doctor_id');
    dc28_send(['to_doctor_id' => $this->doctor->id])->assertUnprocessable()->assertJsonPath('errors.to_doctor_id.0', __('booking_errors.referral_to_self'));
    dc28_send()->assertCreated();
    dc28_send()->assertConflict()->assertJsonPath('code', 'referral_open_already');
});

it('is a 404 for everybody else', function (): void {
    OfficeFixtures::signIn(RosterFixtures::login(RosterFixtures::doctor(['DUT'], 'Nasrin Jahan')), Surface::Console);

    $this->getJson("{$this->at}/referral")->assertNotFound();
    dc28_send()->assertNotFound();
    expect(DB::table('referrals')->count())->toBe(0);
});
