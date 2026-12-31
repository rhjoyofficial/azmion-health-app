<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Support\Actions\Complaints\ReopenComplaint;
use App\Modules\Support\Events\ComplaintBecameIncident;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Support\ComplaintNews;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Support\ComplaintFixtures;
use Tests\Support\SupportFixtures;

/*
 * A complaint from its first line to its end (plan-WP-15 decisions 26 and 27), over the pages themselves: filed, taken, answered, reopened.
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->patient = SupportFixtures::patient();
    $this->office = SupportFixtures::staff();
    $this->admin = SupportFixtures::staff(['ADM'], 'Ada Admin');
});

/** @param  array<string, mixed>  $data */
function wp15bFile(array $data = []): Complaint
{
    SupportFixtures::post(test()->patient, '/app/complaints', $data + ['topic' => 'technical', 'body' => ComplaintFixtures::WORDS, 'clinical' => false, 'visit' => null])->assertSessionHasNoErrors();
    ComplaintFixtures::settle();

    return Complaint::query()->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();
}

/** @param  array<string, mixed>  $data */
function wp15bStep(User $staff, Complaint $case, string $step, array $data = []): TestResponse
{
    $answer = SupportFixtures::post($staff, "/admin/complaints/{$case->id}/{$step}", $data);
    ComplaintFixtures::settle();

    return $answer;
}

it('gets a number, a date at the end of the day, and tells the desk', function (): void {
    $case = wp15bFile();

    expect($case->number)->toMatch('/\ACMP-2027-\d{6}\z/')
        ->and($case->due_at->toIso8601ZuluString())->toBe('2027-01-22T17:59:59Z')
        ->and([$case->status, $case->person_id])->toBe(['open', ComplaintFixtures::person($this->patient)->id])
        ->and(ComplaintFixtures::told(ComplaintNews::WAITING))->toBe([$this->office->id])
        ->and(DB::table('complaints')->value('description_enc'))->not->toContain('laughed');
});

it('writes the doctor of the visit into it at once, and takes no visit of somebody else', function (): void {
    [$booking] = ComplaintFixtures::visit($this->patient);
    expect(wp15bFile(['topic' => 'doctor_conduct', 'visit' => $booking->id])->about_doctor_id)->toBe($booking->doctor_id);

    [$foreign] = ComplaintFixtures::visit(SupportFixtures::patient('Karim Ali'));
    SupportFixtures::post($this->patient, '/app/complaints', ['topic' => 'no_show', 'body' => 'x', 'clinical' => false, 'visit' => $foreign->id])->assertSessionHasErrors('visit');
    expect(Complaint::query()->count())->toBe(1);
});

it('lets five a day through', function (): void {
    foreach (range(1, 5) as $n) {
        wp15bFile(['body' => "Number {$n}"]);
    }
    SupportFixtures::post($this->patient, '/app/complaints', ['topic' => 'other', 'body' => 'One more', 'clinical' => false])->assertSessionHasErrors('form');
    $this->clock->advance('1 day');
    expect(wp15bFile()->number)->not->toBeEmpty();
});

it('is one case when the button is pressed twice', function (): void {
    foreach (range(1, 2) as $ignored) {
        SupportFixtures::post($this->patient, '/app/complaints', ['topic' => 'other', 'body' => 'Twice', 'clinical' => false], '01944444-0000-7000-8000-000000000001');
    }
    expect(Complaint::query()->count())->toBe(1);
});

it('goes the whole way: taken, a word, our answer, not solved, answered again, good', function (): void {
    $case = wp15bFile();
    $page = fn (): array => SupportFixtures::page($this->patient, "/app/complaints/{$case->id}")['complaint'];
    expect($page()['state'])->toBe('received')->and($page()['canWrite'])->toBeTrue();
    wp15bStep($this->office, $case, 'reply', ['body' => 'Too early'])->assertSessionHasErrors('form');

    wp15bStep($this->office, $case, 'take')->assertSessionHasNoErrors();
    wp15bStep($this->office, $case, 'notes', ['note' => 'The network was down'])->assertSessionHasNoErrors();
    $this->clock->advance('1 minute');
    wp15bStep($this->office, $case, 'reply', ['body' => 'We are looking into it.', 'urgent_at' => null])->assertSessionHasNoErrors();
    expect($page()['state'])->toBe('in_review')
        ->and(array_column($page()['lines'], 'body'))->toBe([null, 'We are looking into it.'])
        ->and($case->refresh()->first_reply_at)->not->toBeNull()
        ->and(ComplaintFixtures::told(ComplaintNews::ANSWERED))->toBe([$this->patient->id]);

    SupportFixtures::post($this->patient, "/app/complaints/{$case->id}/messages", ['body' => 'It happened again'])->assertSessionHasNoErrors();
    ComplaintFixtures::settle();
    expect(ComplaintFixtures::told(ComplaintNews::NEWS))->toBe([$this->office->id]);
    SupportFixtures::post($this->patient, "/app/complaints/{$case->id}/accept")->assertSessionHasErrors('form');

    wp15bStep($this->office, $case, 'resolve', ['body' => 'It is repaired.'])->assertSessionHasNoErrors();
    expect($page())->toMatchArray(['state' => 'closed', 'canAccept' => true, 'canWrite' => false, 'dueAt' => null])
        ->and($page()['reopenUntil'])->not->toBeNull();
    wp15bStep($this->office, $case, 'reply', ['body' => 'One more thing'])->assertSessionHasErrors('form');

    $this->clock->advance('2 days');
    SupportFixtures::post($this->patient, "/app/complaints/{$case->id}/reopen", ['body' => 'Still broken'])->assertSessionHasNoErrors();
    ComplaintFixtures::settle();
    $case->refresh();
    expect([$case->status, $case->reopened_count, $case->due_at->toIso8601ZuluString(), $case->resolved_at])->toBe(['investigating', 1, '2027-01-24T17:59:59Z', null]);

    wp15bStep($this->office, $case, 'resolve', ['body' => 'Now it is.'])->assertSessionHasNoErrors();
    SupportFixtures::post($this->patient, "/app/complaints/{$case->id}/accept")->assertSessionHasNoErrors();
    ComplaintFixtures::settle();
    expect($case->refresh()->status)->toBe('closed')->and($page()['canAccept'])->toBeFalse()
        // Every answer stays in its line, and nothing of our people's side is on the page of the person.
        ->and(array_column($page()['lines'], 'step'))->toBe(['received', null, null, 'answered', 'reopened', 'answered', 'accepted'])
        ->and(json_encode($page()))->not->toContain('network')->not->toContain('Nadia');
});

it('is no more reopened after the days for it, and the third time an admin takes it', function (): void {
    $case = ComplaintFixtures::answered($this->office, ComplaintFixtures::filed($this->patient));
    foreach (range(1, 3) as $n) {
        app()->forgetScopedInstances();
        app(ReopenComplaint::class)->handle($this->patient, $case->id, "Not solved, {$n}");
        ComplaintFixtures::settle();
        if ($n < 3) {
            ComplaintFixtures::answered($this->office, $case);
        }
    }
    expect(ComplaintFixtures::told(ComplaintNews::WAITING))->toContain($this->admin->id);
    wp15bStep($this->office, $case, 'reply', ['body' => 'Me again'])->assertSessionHasErrors('form');
    wp15bStep($this->admin, $case, 'take')->assertSessionHasNoErrors();
    wp15bStep($this->admin, $case, 'resolve', ['body' => 'From an admin.'])->assertSessionHasNoErrors();

    $this->clock->advance('14 days');
    SupportFixtures::post($this->patient, "/app/complaints/{$case->id}/reopen", ['body' => 'Too late'])->assertSessionHasErrors('body');
    expect($case->refresh()->status)->toBe('resolved');
});

it('stays with whoever took it, and an admin may take it over', function (): void {
    $case = ComplaintFixtures::taken($this->office, ComplaintFixtures::filed($this->patient));
    wp15bStep(SupportFixtures::staff(['OPS'], 'Karim Office'), $case, 'take')->assertSessionHasErrors('form');
    wp15bStep($this->admin, $case, 'take')->assertSessionHasNoErrors();
    expect($case->refresh()->assigned_to)->toBe($this->admin->id);
});

it('leaves whoever may not read it any more', function (string $step, array $data): void {
    $case = ComplaintFixtures::taken($this->office, ComplaintFixtures::filed($this->patient));
    wp15bStep($this->office, $case, $step, $data)->assertRedirect(url('/admin/complaints'));
    expect($case->refresh()->assigned_to)->toBeNull();
    SupportFixtures::get($this->office, "/admin/complaints/{$case->id}")->assertNotFound();
})->with([
    'about one of our people' => ['topic', ['topic' => 'staff_conduct', 'about' => null]],
    'about a treatment' => ['clinical', ['clinical' => true]],
]);

it('lets only the medical lead or an admin take the mark "about a treatment" away', function (): void {
    $lead = SupportFixtures::staff(['ML'], 'Dr. Lead');
    $case = ComplaintFixtures::taken($lead, ComplaintFixtures::filed($this->patient, 'other', true));
    wp15bStep($lead, $case, 'clinical', ['clinical' => false])->assertSessionHasNoErrors();
    expect($case->refresh()->clinical)->toBeFalse()->and($case->assigned_to)->toBeNull();
});

it('never makes somebody the one who handles what is about them', function (): void {
    $case = ComplaintFixtures::taken($this->admin, ComplaintFixtures::filed($this->patient, 'staff_conduct'));
    wp15bStep($this->admin, $case, 'topic', ['topic' => 'staff_conduct', 'about' => $this->admin->id])->assertSessionHasErrors('about');
    wp15bStep($this->admin, $case, 'topic', ['topic' => 'staff_conduct', 'about' => $this->patient->id])->assertSessionHasErrors('about');
    wp15bStep($this->admin, $case, 'topic', ['topic' => 'staff_conduct', 'about' => $this->office->id])->assertSessionHasNoErrors();
    expect($case->refresh()->about_user_id)->toBe($this->office->id);
});

it('takes a visit that is found out later once, and it counts as if it had been named', function (): void {
    [$booking, $doctor] = ComplaintFixtures::visit($this->patient);
    $case = ComplaintFixtures::taken($this->office, ComplaintFixtures::filed($this->patient));
    wp15bStep($this->office, $case, 'visit', ['visit' => $booking->id])->assertSessionHasErrors('form');
    $found = SupportFixtures::page($this->admin, "/admin/complaints/{$case->id}?visit=".strtolower($booking->number))['visitFound'];
    expect($found['id'])->toBe($booking->id);

    [$foreign] = ComplaintFixtures::visit(SupportFixtures::patient('Karim Ali'));
    expect(SupportFixtures::page($this->admin, "/admin/complaints/{$case->id}?visit={$foreign->number}")['visitFound'])->toBeFalse();
    wp15bStep($this->admin, $case, 'visit', ['visit' => $foreign->id])->assertSessionHasErrors('visit');

    // Whoever handles it has the number of the doctor of this visit: from now on it is their own case.
    DB::table('users')->where('id', $this->office->id)->update(['phone_hash' => DB::table('users')->where('id', $doctor->id)->value('phone_hash')]);
    wp15bStep($this->admin, $case, 'visit', ['visit' => $booking->id])->assertSessionHasNoErrors();
    $case->refresh();
    expect([$case->booking_id, $case->about_doctor_id, $case->assigned_to])->toBe([$booking->id, $booking->doctor_id, null]);
    wp15bStep($this->admin, $case, 'visit', ['visit' => $booking->id])->assertSessionHasErrors('form');
});

it('becomes an incident by one button, and our answer stays our work', function (): void {
    Event::fake([ComplaintBecameIncident::class]);
    $case = ComplaintFixtures::taken($this->office, ComplaintFixtures::filed($this->patient));
    wp15bStep($this->office, $case, 'escalate', ['note' => 'Somebody was hurt after the call', 'kind' => 'delay', 'severity' => 'moderate'])->assertSessionHasNoErrors();
    wp15bStep($this->office, $case, 'escalate', ['note' => 'The same button once more', 'kind' => 'delay', 'severity' => 'moderate'])->assertSessionHasNoErrors();
    Event::assertDispatchedTimes(ComplaintBecameIncident::class, 1);
    expect(ComplaintFixtures::told(ComplaintNews::ESCALATED))->toBe([$this->admin->id]);
    wp15bStep($this->office, $case, 'resolve', ['body' => 'We are sorry.'])->assertSessionHasNoErrors();
});

it('refuses an address that is not ours in what the person reads', function (): void {
    $case = ComplaintFixtures::taken($this->office, ComplaintFixtures::filed($this->patient));
    wp15bStep($this->office, $case, 'reply', ['body' => 'See https://evil.example/pay'])->assertSessionHasErrors('body');
    wp15bStep($this->office, $case, 'resolve', ['body' => 'See evil.example'])->assertSessionHasErrors('body');
});
