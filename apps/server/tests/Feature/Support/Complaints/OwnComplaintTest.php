<?php

declare(strict_types=1);

use App\Core\Notify\SmsByNotice;
use App\Models\User;
use App\Modules\Calls\Models\Consult;
use App\Modules\Support\Actions\Complaints\OwnComplaints;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Support\ComplaintNews;
use App\Modules\Support\Support\OpenComplaints;
use App\Modules\Support\Support\StaffAlarm;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\ComplaintFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\SupportFixtures;

/*
 * Whose complaint it is on the side of the people who write to us (plan-WP-15 decisions 21, 22, 26 and 28; T1, T10, T15).
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->patient = SupportFixtures::patient();
    $this->office = SupportFixtures::staff();
});

it('is a 404 for everybody whom it does not name', function (): void {
    $case = ComplaintFixtures::filed($this->patient);
    $stranger = SupportFixtures::patient('Karim Ali');
    SupportFixtures::get($stranger, "/app/complaints/{$case->id}")->assertNotFound();
    foreach (['messages', 'accept', 'reopen'] as $step) {
        SupportFixtures::post($stranger, "/app/complaints/{$case->id}/{$step}", ['body' => 'x'])->assertNotFound();
    }
    expect(SupportFixtures::page($stranger, '/app/complaints')['list']['data'])->toBe([]);
    SupportFixtures::get($this->patient, '/app/complaints/01944444-0000-7000-8000-00000000dead')->assertNotFound();
});

it('keeps for a caregiver whose access has ended the own words, and no answer of ours', function (): void {
    $person = ComplaintFixtures::person($this->patient);
    $caregiver = BookingFixtures::caregiver($person, ['profile', 'bookings']);
    [$booking] = ComplaintFixtures::visit($this->patient);
    $case = ComplaintFixtures::answered($this->office, ComplaintFixtures::filed($caregiver, 'no_show', visit: $booking->id), 'The doctor was ill.');
    $page = fn (User $user): array => SupportFixtures::page($user, "/app/complaints/{$case->id}")['complaint'];
    expect($page($caregiver)['words'])->toBe(ComplaintFixtures::WORDS)->and(json_encode($page($caregiver)))->toContain('The doctor was ill.');

    DB::table('caregiver_links')->where('caregiver_user_id', $caregiver->id)->update(['status' => 'revoked', 'revoked_at' => $this->clock->now()]);
    expect($page($caregiver))->toMatchArray(['words' => ComplaintFixtures::WORDS, 'readsAnswers' => false, 'canAccept' => false, 'reopenUntil' => null])
        ->and(json_encode($page($caregiver)))->not->toContain('The doctor was ill.');
    SupportFixtures::post($caregiver, "/app/complaints/{$case->id}/reopen", ['body' => 'Not solved'])->assertNotFound();

    // The person themself reads all but the words of the other one, and goes on with it.
    expect($page($this->patient)['words'])->toBeNull()->and(json_encode($page($this->patient)))->toContain('The doctor was ill.')->not->toContain('laughed');
    SupportFixtures::post($this->patient, "/app/complaints/{$case->id}/reopen", ['body' => 'Not solved for me'])->assertSessionHasNoErrors();
    ComplaintFixtures::settle();
    expect($case->refresh()->status)->toBe('investigating')->and(json_encode($page($caregiver)))->not->toContain('for me');
});

it('lets a doctor file for themself, and the patient of the visit finds nothing', function (): void {
    [$booking, $doctor] = ComplaintFixtures::visit($this->patient);
    SupportFixtures::post($doctor, '/console/complaints', ['topic' => 'technical', 'body' => 'The sound was gone', 'clinical' => false, 'visit' => $booking->id])->assertSessionHasNoErrors();
    ComplaintFixtures::settle();
    $case = SupportFixtures::page($doctor, '/console/complaints')['list']['data'];

    expect($case)->toHaveCount(1)
        ->and(SupportFixtures::page($this->patient, '/app/complaints')['list']['data'])->toBe([])
        ->and(DB::table('complaints')->value('about_doctor_id'))->toBeNull()
        ->and(app(OpenComplaints::class)->holdsShareOf($booking->id))->toBeFalse();
});

it('offers the own visits, not one that was never agreed', function (): void {
    [$booking] = ComplaintFixtures::visit($this->patient);
    [$expired] = ComplaintFixtures::visit($this->patient, '2027-01-13 11:00');
    DB::table('bookings')->where('id', $expired->id)->update(['status' => 'expired']);

    expect(array_column(SupportFixtures::page($this->patient, '/app/complaints')['visits'], 'id'))->toBe([$booking->id]);
});

it('shows the red block for a danger word, tells those who may read it, and never says so', function (): void {
    $lead = SupportFixtures::staff(['ML'], 'Dr. Lead');
    $case = ComplaintFixtures::filed($this->patient, 'prescription', true, words: SupportFixtures::DANGER);
    expect(SupportFixtures::page($this->patient, "/app/complaints/{$case->id}")['complaint']['isDanger'])->toBeTrue()
        ->and(ComplaintFixtures::told(StaffAlarm::TEXT))->toBe([$lead->id]);

    ComplaintFixtures::taken($lead, $case);
    $shown = SupportFixtures::page($lead, "/admin/complaints/{$case->id}")['complaint']['urgentAt'];
    $this->clock->advance('1 minute');
    SupportFixtures::post($this->patient, "/app/complaints/{$case->id}/messages", ['body' => 'now short of breath'])->assertSessionHasNoErrors();
    // Whoever answers has not read the newer one.
    SupportFixtures::post($lead, "/admin/complaints/{$case->id}/reply", ['body' => 'Take a rest', 'urgent_at' => $shown])->assertSessionHasErrors('form');
    SupportFixtures::post($lead, "/admin/complaints/{$case->id}/seen", ['urgent_at' => $shown])->assertSessionHasErrors('form');
    $now = SupportFixtures::page($lead, "/admin/complaints/{$case->id}")['complaint']['urgentAt'];
    SupportFixtures::post($lead, "/admin/complaints/{$case->id}/reply", ['body' => 'Call 999', 'urgent_at' => $now])->assertSessionHasNoErrors();
    expect($case->refresh()->urgent_seen_by)->toBe($lead->id);
});

it('says in the SMS nothing of a complaint', function (): void {
    MessageFixtures::setting(SmsByNotice::KEY, ['complaint_answer' => true]);
    ComplaintFixtures::answered($this->office, ComplaintFixtures::filed($this->patient));
    $texts = array_map(fn (string $sealed): string => (string) decrypt($sealed, false), DB::table('message_logs')->where('template_key', ComplaintNews::ANSWERED)->pluck('body_enc')->filter()->all());

    expect($texts)->toHaveCount(1)->and(mb_strtolower($texts[0]))->not->toContain('complain')->not->toContain('অভিযোগ');
});

it('holds the share of the doctor until our answer is out, and the recording until the end', function (): void {
    [$booking] = ComplaintFixtures::visit($this->patient);
    $holds = app(OpenComplaints::class);
    expect($holds->holdsShareOf($booking->id))->toBeFalse();
    $case = ComplaintFixtures::filed($this->patient, 'payment', visit: $booking->id);
    expect($holds->holdsShareOf($booking->id))->toBeTrue();
    ComplaintFixtures::answered($this->office, $case);
    expect($holds->holdsShareOf($booking->id))->toBeFalse();
});

it('opens a recording for every open case of the one who handles it, or for the named one alone', function (): void {
    [$booking] = ComplaintFixtures::visit($this->patient);
    $consult = Consult::factory()->create(['booking_id' => $booking->id, 'person_id' => $booking->person_id, 'doctor_id' => $booking->doctor_id])->id;
    $lead = SupportFixtures::staff(['ADM'], 'Ada Admin');
    [$one, $two, $money, $foreign] = array_map(fn (string $topic): Complaint => ComplaintFixtures::filed($this->patient, $topic, visit: $booking->id), ['doctor_conduct', 'privacy', 'payment', 'other']);
    foreach ([$one, $two, $money] as $case) {
        ComplaintFixtures::taken($lead, $case);
    }
    $holds = app(OpenComplaints::class);

    expect($holds->recordingBasis($lead->id, $consult))->toBe($one->id)
        ->and($holds->recordingBasis($lead->id, $consult, $one->id))->toBe($one->id)
        ->and($holds->recordingBasis($lead->id, $consult, $two->id))->toBe($two->id)
        ->and($holds->recordingBasis($lead->id, $consult, $money->id))->toBeNull()
        ->and($holds->recordingBasis($lead->id, $consult, $foreign->id))->toBeNull()
        ->and($holds->recordingBasis($this->office->id, $consult))->toBeNull();
});

it('is not found by the Action either', function (): void {
    $case = ComplaintFixtures::fromContactPage(SupportFixtures::staff(['ADM'], 'Ada Admin'));
    app(OwnComplaints::class)->show(User::query()->findOrFail($case->raised_by), $case->id);
})->throws(NotFoundHttpException::class);
