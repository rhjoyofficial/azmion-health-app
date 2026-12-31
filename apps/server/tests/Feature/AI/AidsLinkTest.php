<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Support\Models\Complaint;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\SupportFixtures;
use Tests\Support\TalkFixtures;
use Tests\Support\VisitAiFixtures;

/*
 * The page of a case leads to what the AI wrote about its consult (plan-WP-20 decision 24), with the case in the address. Whether there is a
 * link is asked at the server with the rule of that page itself: a link that ends at a refusal is not shown.
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    TalkFixtures::writes(VisitAiFixtures::service());
    [$user, $this->person] = BookingFixtures::signedUp();
    $this->booking = VisitAiFixtures::visit($user, $this->person->id, ($this->doctor = RosterFixtures::doctor(['DUT'], 'Farhana Haque'))->id);
    $this->talk = TalkFixtures::on($this->booking);
    $this->talk->piece('doctor');
    $this->talk->over();
    $this->lead = AccessFixtures::staff(['ML']);
    // About a treatment: of such a case a medical lead reads the page.
    $this->filed = fn (array $with = []): Complaint => Complaint::factory()->create([
        'consult_id' => $this->talk->consultId, 'category' => 'doctor_conduct', 'clinical' => true, 'assigned_to' => $this->lead->id, ...$with,
    ]);
    $this->given = fn (array $with = []): QualityReview => QualityReview::factory()->create(['consult_id' => $this->talk->consultId, 'reviewer_id' => $this->lead->id, ...$with]);
});

afterEach(fn () => ApplyFixtures::forgetObjects());

function aidslink20_complaint(User $reader, Complaint $case): ?string
{
    app()->forgetScopedInstances();

    return SupportFixtures::page($reader, "/admin/complaints/{$case->id}")['aidsUrl'];
}

function aidslink20_review(User $reader, QualityReview $review): ?string
{
    app()->forgetScopedInstances();

    return SupportFixtures::page($reader, "/admin/quality-reviews/{$review->id}")['urls']['aids'];
}

/** The link is walked to its end: the page names the case of the address, and with it the talk opens. */
function aidslink20_opens(User $reader, ?string $link, string $kind, string $caseId): void
{
    $consultId = test()->talk->consultId;
    expect($link)->toBe("/admin/consults/{$consultId}/ai?case={$kind}&case_id={$caseId}");
    $page = SupportFixtures::page($reader, (string) $link);
    app()->forgetScopedInstances();
    test()->postJson($page['openUrl'], ['reason' => 'It is needed for this case', 'case' => $page['case']['kind'], 'case_id' => $page['case']['id']])
        ->assertOk()->assertJsonPath('talk.data.0.text', TalkFixtures::SAID);
}

it('leads from a complaint to what the AI wrote, for the one who handles it', function (): void {
    $case = ($this->filed)();

    aidslink20_opens($this->lead, aidslink20_complaint($this->lead, $case), 'complaint', $case->id);
});

it('counts a complaint that names only the visit', function (): void {
    $case = ($this->filed)(['consult_id' => null, 'booking_id' => $this->booking->id]);

    aidslink20_opens($this->lead, aidslink20_complaint($this->lead, $case), 'complaint', $case->id);
});

it('leads from a quality review to what the AI wrote, for its reviewer', function (): void {
    $review = ($this->given)();

    aidslink20_opens($this->lead, aidslink20_review($this->lead, $review), 'quality_sample', $review->id);
});

it('shows no link on a complaint of somebody else, one that opens no talk, one that is answered, or one without a consult', function (string $why): void {
    // A new case is always an open one.
    $case = ($this->filed)($why === 'answered' ? [] : match ($why) {
        'another handler' => ['assigned_to' => AccessFixtures::staff(['ML'])->id],
        'nobody yet' => ['assigned_to' => null],
        'about money' => ['category' => 'payment'],
        'no consult' => ['consult_id' => null],
    });
    $why !== 'answered' || $case->update(['status' => 'resolved', 'resolution_enc' => 'We have spoken with everybody.', 'resolved_at' => $this->clock->now()]);

    expect(aidslink20_complaint($this->lead, $case))->toBeNull();
})->with(['another handler', 'nobody yet', 'about money', 'answered', 'no consult']);

it('shows no link to an admin, who handles the case and hears its recording but may not read what the AI wrote', function (): void {
    $admin = AccessFixtures::staff(['ADM']);
    $case = ($this->filed)(['assigned_to' => $admin->id]);

    expect(aidslink20_complaint($admin, $case))->toBeNull();
    SupportFixtures::get($admin, "/admin/consults/{$this->talk->consultId}/ai")->assertForbidden();
});

it('shows no link on a review that is done, and none once the reader has come to a side of the consult', function (): void {
    $review = ($this->given)();
    expect(aidslink20_review($this->lead, $review))->not->toBeNull();
    $doctor = User::query()->findOrFail($this->doctor->user_id);
    // The same human with another login: what counts is the number of the phone.
    $doctor->forceFill(['phone_enc' => '+8801712000998', 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801712000998')])->save();
    $this->lead->forceFill(['phone_enc' => $doctor->phone_enc, 'phone_hash' => $doctor->phone_hash])->save();
    expect(aidslink20_review($this->lead, $review))->toBeNull();

    $other = AccessFixtures::staff(['ML']);
    expect(aidslink20_review($other, QualityReview::factory()->done()->create(['consult_id' => $this->talk->consultId, 'reviewer_id' => $other->id])))->toBeNull();
});

it('shows no link after the patient took the consent back in the call', function (): void {
    $review = ($this->given)();
    DB::table('call_sessions')->where('id', $this->talk->session->id)->update(['end_reason' => 'consent_withdrawn']);

    expect(aidslink20_review($this->lead, $review))->toBeNull()->and(aidslink20_complaint($this->lead, ($this->filed)()))->toBeNull();
});
