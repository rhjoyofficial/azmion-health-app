<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Policies\DoctorAdminPolicy;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Payments\Actions\Fees\AnswerFeeOffer;
use App\Modules\Payments\Actions\Fees\ProposeFee;
use App\Modules\Payments\Actions\Fees\WithdrawFeeOffer;
use App\Modules\Payments\Support\DoctorFeesTab;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FeeFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfferTemplates;
use Tests\Support\SettingsFixtures;
use Tests\Support\TextFixtures;

/*
 * The privacy of the pages about fees (plan-WP-11 R9), with marked values: what staff typed for the audit log is never told to
 * the doctor, what is private of a doctor is never on a page about fees, and each key opens its own block and no other.
 */

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
    OfferTemplates::add();
    Queue::fake();
    $this->speciality = Speciality::factory()->create();
    $this->login = FactorsFixtures::user(['DOC'], kind: 'doctor');
    $this->doctor = FeeFixtures::doctor(speciality: $this->speciality, login: $this->login);
    DB::table('doctors')->where('id', $this->doctor->id)->update(['contact_phone' => '+8801700999888', 'pending_bio_en' => 'MARKER-BIO', 'pending_submitted_at' => '2027-01-14 00:00:00+00']);
    $this->admin = AccessFixtures::staff(['ADM'], 'Marker Staffname');
    AccessFixtures::signIn($this->admin);
});

/** What notices say, title and opened body, and what they point to. The body lies sealed in the row itself. @param  Collection<int, Notification>  $notices */
function feec_notices_say(Collection $notices): string
{
    return $notices->map(fn (Notification $one): string => $one->title.' '.$one->body_enc.' '.json_encode($one->data))->implode(' ');
}

/** A talk that uses every way staff can type a reason. */
function feec_whole_talk(User $admin, Doctor $doctor): void
{
    $offer = app(ProposeFee::class)->byAdmin($admin, $doctor->id, 'video', 600, '2027-02-01', 'Note for the doctor', 'MARKER-REASON-OFFER');
    app(WithdrawFeeOffer::class)->byAdmin($admin, $offer->id, 'MARKER-REASON-WITHDRAW');
    foreach (['counter' => [700, '2027-02-01'], 'decline' => [null, null], 'accept' => [null, null]] as $answer => [$taka, $day]) {
        test()->clock->advance('1 second');
        $offer = app(ProposeFee::class)->byDoctor($doctor->user, 'video', 800, null);
        app(AnswerFeeOffer::class)->byAdmin($admin, $offer->id, $answer, $answer === 'decline' ? 'Too high for now' : "MARKER-REASON-{$answer}", $taka, $day);
        if ($answer === 'counter') {
            test()->clock->advance('1 second');
            app(AnswerFeeOffer::class)->byDoctor($doctor->user, DB::table('doctor_fee_offers')->where('status', 'open')->value('id'), 'decline', words: 'My own words');
        }
    }
}

it('tells the doctor a reason only with a no, and never who decided', function (): void {
    feec_whole_talk($this->admin, $this->doctor);
    $this->actingAs($this->login)->withSession(FlowsFixtures::webSession($this->login, Surface::Console));
    $sent = (string) $this->withHeaders(SettingsFixtures::inertia())->get('/console/fee-offers')->assertOk()->getContent();
    $notices = feec_notices_say(Notification::query()->where('user_id', $this->login->id)->get());

    foreach ([$sent, $notices] as $text) {
        expect($text)->not->toContain('MARKER')->not->toContain('Marker Staffname')->not->toContain($this->admin->id)->not->toContain('999888');
    }
    expect($sent)->toContain('Note for the doctor')->toContain('Too high for now')->toContain('My own words')
        ->and($notices)->not->toContain('Note for the doctor')->not->toContain('Too high for now');
});

it('tells staff nothing in the notice but that there is news', function (): void {
    app(ProposeFee::class)->byDoctor($this->login, 'video', 777, 'Private words of the doctor');
    $notice = Notification::query()->where('user_id', $this->admin->id)->where('template_key', 'staff.fee_offer_waiting')->get();

    expect($notice)->toHaveCount(1)
        ->and(TextFixtures::withoutIds(feec_notices_say($notice)))->not->toContain('777')
        ->and(feec_notices_say($notice))->not->toContain('Private words')->not->toContain($this->doctor->full_name)->not->toContain($this->doctor->id);
});

it('keeps everything that is not about fees off the fees tab, also for an applicant', function (string $status): void {
    $login = FactorsFixtures::user([], kind: 'doctor');
    $doctor = $status === 'approved' ? $this->doctor : FeeFixtures::doctor($status, $this->speciality, $login);
    DB::table('doctors')->where('id', $doctor->id)->update(['contact_phone' => '+8801700999888']);
    $sent = (string) json_encode(app(DoctorFeesTab::class)->props($this->admin, $doctor->id));

    expect($sent)->not->toContain('999888')->not->toContain('MARKER')->not->toContain($doctor->full_name)->not->toContain($doctor->bmdc_number)->not->toContain($doctor->user_id)->not->toContain('Marker Staffname');
})->with(['approved', 'draft', 'applied']);

it('opens an applicant for whoever sets fees with the fees tab alone', function (): void {
    FactorsFixtures::permissions([PermissionKeys::PAYMENT_SETTINGS_CHANGE]);
    $applicant = FeeFixtures::doctor('applied', $this->speciality);
    expect(app(DoctorAdminPolicy::class)->tabsFor($this->admin, $applicant))->toBe(['fees']);
});

it('sends each block of the page of specialities to its own key, also when only one part is asked', function (string $key, string $given, string $kept): void {
    FeeFixtures::price($this->speciality->id, 4321);
    SettingsFixtures::adminLogin(['OPS']);
    FactorsFixtures::permissions([$key]);
    $whole = $this->withHeaders(SettingsFixtures::inertia())->get('/admin/specialities')->assertOk();
    $part = $this->withHeaders([...SettingsFixtures::inertia(), 'X-Inertia-Partial-Component' => 'admin/specialities/index', 'X-Inertia-Partial-Data' => $kept])->get('/admin/specialities')->assertOk();

    expect($whole->json("props.{$given}"))->not->toBeNull()
        ->and($whole->json("props.{$kept}"))->toBeNull()
        ->and($part->json("props.{$kept}"))->toBeNull()
        ->and(str_contains((string) $whole->getContent(), '4321'))->toBe($given === 'fees');
})->with([[PermissionKeys::SPECIALITIES_MANAGE, 'catalogue', 'fees'], [PermissionKeys::PAYMENT_SETTINGS_CHANGE, 'fees', 'catalogue']]);
