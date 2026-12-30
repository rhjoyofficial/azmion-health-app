<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiJob;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Doctors\Models\DoctorConsentRecord;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorOutFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PassMoneyStandIn;
use Tests\Support\VisitAiFixtures;

uses(RefreshDatabase::class);

/*
 * A doctor who cannot come passes the consult on (plan-WP-19), and the AI has written a brief for that doctor (plan-WP-20 decision 11). It is
 * thrown away with the pass and never shown to the second doctor. An offer that still waits changes nothing. The queue runs at once here.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    PassMoneyStandIn::bind();
    $this->ai = VisitAiFixtures::service();
    [$this->user, $person] = BookingFixtures::signedUp();
    if (app(DoctorConsentStatus::class)->currentVersion() === null) {
        ConsentDocument::factory()->published()->create(['key' => DoctorConsentStatus::DOCUMENT_KEY, 'audience' => 'doctor']);
    }
    $this->first = CalendarFixtures::doctor();
    // Without the yes of the doctor the AI writes nothing for them (plan-WP-20 decision 9).
    DoctorConsentRecord::factory()->create(['doctor_id' => $this->first]);
    $this->login = DoctorOutFixtures::login($this->first);
    DoctorOutFixtures::works($this->first);
    $this->booking = MyBookingFixtures::paid($this->user, $person->id, BookingFixtures::slot($this->first, DoctorOutFixtures::AT));
    $this->pass = function (int $taka): string {
        $second = DoctorOutFixtures::colleague($this->first, $taka);
        DoctorConsentRecord::factory()->create(['doctor_id' => $second]);
        DoctorOutFixtures::pass($this->login, $this->booking, $second, $taka);

        return $second;
    };
    $this->page = function (string $doctorId): array {
        app()->forgetScopedInstances();
        OfficeFixtures::signIn(DoctorOutFixtures::login($doctorId), Surface::Console);

        return OfficeFixtures::props("/console/bookings/{$this->booking->id}")['ai'];
    };
    // 08:15 in Dhaka: the consult begins in 45 minutes.
    $this->clock->set('2027-01-18 02:15:00');
    VisitAiFixtures::writes($this->booking);
    $this->brief = VisitAiFixtures::brief($this->booking);
});

afterEach(fn () => ApplyFixtures::forgetObjects());

it('never shows the second doctor the brief that was made for the first one', function (): void {
    expect($this->brief->for_doctor_id)->toBe($this->first)
        ->and(json_encode(($this->page)($this->first)))->toContain(VisitAiFixtures::LINE);
    // What the AI writes from now on can be told apart from what it wrote for the first one.
    $this->ai->results['pre_visit_brief'] = ['lines' => [VisitAiFixtures::line('complaint', 'Written for the second doctor', ['s1'])]];

    $second = ($this->pass)(500);

    expect(DB::table('bookings')->where('id', $this->booking->id)->value('doctor_id'))->toBe($second)
        ->and([$this->brief->refresh()->status, $this->brief->content_enc, $this->brief->items()->count()])->toBe(['discarded', null, 0])
        ->and(AiDraft::query()->where('status', 'ready')->where('for_doctor_id', '<>', $second)->exists())->toBeFalse();
    // Before the patient says yes to them the page is not there at all.
    app()->forgetScopedInstances();
    OfficeFixtures::signIn(DoctorOutFixtures::login($second), Surface::Console);
    OfficeFixtures::visit("/console/bookings/{$this->booking->id}")->assertNotFound();

    $this->clock->advance('1 minute');
    app()->forgetScopedInstances();
    app(GiveBookingConsent::class)->handle($this->user, $this->booking->person_id, $this->booking->id, 1, 'en');
    expect(json_encode(($this->page)($second)))->not->toContain(VisitAiFixtures::LINE);
});

it('leaves the brief with the first doctor while the patient is only asked', function (): void {
    $jobs = AiJob::query()->count();
    $before = ($this->page)($this->first);

    ($this->pass)(800);

    expect(DB::table('bookings')->where('id', $this->booking->id)->value('doctor_id'))->toBe($this->first)
        ->and($this->brief->refresh()->status)->toBe('ready')->and(AiJob::query()->count())->toBe($jobs)
        ->and(($this->page)($this->first))->toBe($before)->and(json_encode($before))->toContain(VisitAiFixtures::LINE);
});
