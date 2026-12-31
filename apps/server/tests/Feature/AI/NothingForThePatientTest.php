<?php

declare(strict_types=1);

use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\RxFixtures;
use Tests\Support\TalkFixtures;
use Tests\Support\VisitAiFixtures;

uses(RefreshDatabase::class);

/* The patient gets no draft, no text of the call and no hint of either (plan-WP-20 decision 22): the bytes of every page are searched. */

afterEach(fn () => ApplyFixtures::forgetObjects());

it('shows the patient nothing of what the AI heard or wrote', function (): void {
    FlowsFixtures::boot();
    BookingFixtures::shop();
    RxFixtures::rules(['paracetamol']);
    TalkFixtures::writes(VisitAiFixtures::service());
    [$user, $person] = BookingFixtures::signedUp();
    $booking = VisitAiFixtures::visit($user, $person->id, RosterFixtures::doctor(['DUT'])->id);
    $talk = TalkFixtures::on($booking);
    $talk->piece('patient');
    $talk->over();
    OfficeFixtures::signIn($user, Surface::PatientWeb);
    $this->withoutVite();
    $opened = 0;
    foreach (['/app', '/app/bookings', "/app/bookings/{$booking->id}", "/app/consults/{$talk->consultId}/recording", "/app/people/{$person->id}/recordings",
        "/console/consults/{$talk->consultId}/work/ai", "/console/consults/{$talk->consultId}/work/ai/transcript"] as $url) {
        app()->forgetScopedInstances();
        $page = $this->get($url);
        $opened += (int) $page->isOk();
        expect((string) $page->getContent())->not->toContain(TalkFixtures::SAID)->not->toContain(TalkFixtures::NOTE)->not->toContain('ai_draft');
    }

    expect($opened)->toBeGreaterThanOrEqual(3);
});
