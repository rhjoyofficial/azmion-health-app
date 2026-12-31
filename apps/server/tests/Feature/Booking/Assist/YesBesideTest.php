<?php

declare(strict_types=1);

use App\Core\Notify\Models\MessageLog;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Booking\Models\Booking;
use App\Modules\Foundation\Models\OtpCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\BesideFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\HelperFixtures;

uses(RefreshDatabase::class);

/*
 * The yes of the patient to the consult, beside a health worker (plan-WP-24 decision 25, RL-16 c): a code to their phone, read out after the
 * text was read aloud. The worker never says it for them: without the code nothing is written, and the code is a yes to this consult alone.
 */

beforeEach(function (): void {
    $this->beside = BesideFixtures::open();
    $this->booking = $this->beside->booked();
    $this->yes = fn (array $data, ?Booking $booking = null) => $this->beside->send('bookings/'.($booking ?? $this->booking)->id.'/consent', $data);
});

it('writes the yes of the patient with the code as its proof', function (string $locale): void {
    $code = $this->beside->yesCode($this->booking, $locale);
    ($this->yes)(['code' => $code])->assertStatus(303)->assertSessionHasNoErrors()->assertSessionMissing('auth_problem');

    $row = ConsentRecord::query()->where('context', 'consult')->sole();
    $audit = DB::table('audit_logs')->where('action', 'consent.given')->latest('occurred_at')->first();
    expect([$row->method, $row->given_by_user_id, $row->person_id, $row->proof_ref])
        ->toBe(['patient_otp', $this->beside->patient->id, $this->beside->person->id, OtpCode::query()->where('purpose', 'consent_proof')->sole()->id])
        ->and($row->document->locale)->toBe($locale)
        ->and(DB::table('consults')->where('booking_id', $this->booking->id)->value('consent_record_id'))->toBe($row->id)
        ->and([$audit->actor_user_id, $audit->actor_role, $audit->acting_for_person_id])->toBe([$this->beside->worker->id, 'HW', $this->beside->person->id])
        ->and($this->beside->visit("bookings/{$this->booking->id}")->json('props.consent.isGiven'))->toBeTrue();
})->with(['bn', 'en']);

it('says in the message who asks, and that it is the yes to a consult', function (): void {
    $this->beside->yesCode($this->booking);

    expect((string) MessageLog::query()->where('template_key', 'otp.consent_proof')->sole()->body_enc)->toContain('Rina Helper')->toContain('consult')->toContain('next to you');
});

it('takes no tick for a code', function (array $data): void {
    $this->beside->yesCode($this->booking);
    ($this->yes)($data)->assertSessionHasErrors('code');

    expect(ConsentRecord::query()->where('context', 'consult')->count())->toBe(0);
})->with(['a tick' => [['consent' => true, 'version' => 1, 'shown_locale' => 'en']], 'nothing' => [[]]]);

it('takes no wrong code and no code twice', function (): void {
    $code = $this->beside->yesCode($this->booking);
    expect(($this->yes)(['code' => $code === '111111' ? '222222' : '111111'])->getSession()->get('auth_problem.code'))->toBe('code_invalid');
    ($this->yes)(['code' => $code])->assertSessionMissing('auth_problem');
    ($this->yes)(['code' => $code]);

    expect(ConsentRecord::query()->where('context', 'consult')->count())->toBe(1);
});

it('is a yes to this consult and to no other one', function (): void {
    $slot = BookingFixtures::slot($this->beside->doctor, '2027-01-18 09:00');
    $this->beside->send('bookings', $this->beside->order(['slot_id' => $slot]))->assertStatus(303)->assertSessionHasNoErrors();
    $other = Booking::query()->where('slot_id', $slot)->sole();
    $code = $this->beside->yesCode($this->booking);
    ($this->yes)(['code' => $code], $other);

    expect(ConsentRecord::query()->where('context', 'consult')->count())->toBe(0);
});

it('is no yes to a text that was changed after it was read aloud', function (): void {
    $code = $this->beside->yesCode($this->booking);
    DB::table('otp_codes')->where('purpose', 'consent_proof')->update(['asks_for' => "consult:{$this->booking->id}:en:7"]);
    ($this->yes)(['code' => $code]);

    expect(ConsentRecord::query()->where('context', 'consult')->count())->toBe(0);
});

it('takes neither the code of a session nor that of another worker', function (): void {
    $session = HelperFixtures::code((string) $this->beside->patient->phone_enc);
    expect(($this->yes)(['code' => $session])->getSession()->get('auth_problem.code'))->toBe('code_invalid');

    $code = $this->beside->yesCode($this->booking);
    DB::table('otp_codes')->where('purpose', 'consent_proof')->update(['asked_by_user_id' => HelperFixtures::worker()->id]);
    expect(($this->yes)(['code' => $code])->getSession()->get('auth_problem.code'))->toBe('code_invalid')
        ->and(ConsentRecord::query()->where('context', 'consult')->count())->toBe(0);
});

it('goes to the phone of the session only, and is limited like every code', function (): void {
    $this->beside->send("bookings/{$this->booking->id}/consent/code", ['version' => 1, 'shown_locale' => 'en', 'phone' => '+8801911000001'])->assertSessionHasNoErrors();
    expect(MessageLog::query()->where('template_key', 'otp.consent_proof')->sole()->to_hash)->toBe(MessageLog::query()->latest('created_at')->first()->to_hash)
        ->and(OtpCode::query()->where('purpose', 'consent_proof')->sole()->phone_hash)->toBe($this->beside->patient->phone_hash);
    foreach (range(1, 12) as $_) {
        $last = $this->beside->send("bookings/{$this->booking->id}/consent/code", ['version' => 1, 'shown_locale' => 'en']);
    }
    expect($last->status() === 429 || $last->getSession()->get('auth_problem.code') === 'too_many_attempts')->toBeTrue();
});

it('writes nothing when the session ended between the code and the answer', function (): void {
    $code = $this->beside->yesCode($this->booking);
    $this->beside->over();
    ($this->yes)(['code' => $code])->assertNotFound();

    expect(ConsentRecord::query()->where('context', 'consult')->count())->toBe(0);
    test()->flushSession();
    AccessFixtures::signIn($this->beside->worker, stepUp: false);
});
