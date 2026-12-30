<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\ComplaintFixtures;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\FlowsFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\SupportFixtures;

/*
 * An open complaint about a visit holds the share of its doctor back until our answer is out (plan-WP-13 decision 37, plan-WP-15 decision 28).
 * Support knows the complaint and Payments the share: here the two are asked together, through the daily job, with nothing put in between.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $person] = BookingFixtures::patient();
    $this->doctor = CalendarFixtures::doctor();
    $this->login = FlowsFixtures::login(['DOC']);
    DB::table('doctors')->where('id', $this->doctor)->update(['user_id' => $this->login->id]);
    $this->booking = Pay::booked($this->user, $person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
    Pay::paid($this->user, $this->booking->id);
    Earn::over($this->booking, '2027-01-17 03:20:00+00');
    Earn::account($this->doctor);
    [$this->one, $this->two] = [OfficeFixtures::office(['FIN'], 'Finance One'), OfficeFixtures::office(['FIN'], 'Finance Two')];
    SupportFixtures::dangerList();
    // One consult is enough for a withdrawal here.
    MessageFixtures::setting('payouts.min_withdrawal_taka', 300);
    $this->clock->set('2027-01-18 04:00:00');
    /** What the daily job makes of it at this moment (UTC): still waiting, ready to withdraw, sent. */
    $this->at = function (string $moment): array {
        $this->clock->set($moment);
        Earn::release();

        return Earn::books($this->doctor);
    };
});

it('holds the share while the complaint of the patient is open: not ready, and in no batch', function (): void {
    ComplaintFixtures::filed($this->user, 'payment', visit: $this->booking->id);

    // Its seven days are over since the 24th.
    expect(($this->at)('2027-01-25 04:00:00'))->toBe([400, 0, 0])
        ->and(Pay::problem(fn () => Earn::ask($this->doctor, 400))->problem)->toBe('withdrawal_too_early')
        ->and(DB::table('payout_items')->count())->toBe(0);
});

it('lets the share go on once our answer is out, up to the bank', function (): void {
    $case = ComplaintFixtures::filed($this->user, 'payment', visit: $this->booking->id);
    expect(($this->at)('2027-01-25 04:00:00'))->toBe([400, 0, 0]);
    ComplaintFixtures::answered(SupportFixtures::staff(), $case);

    expect(($this->at)('2027-01-26 04:00:00'))->toBe([0, 400, 0]);
    Earn::sent($this->one, $this->two, Earn::approved($this->one, $this->doctor, 400));
    expect(Earn::books($this->doctor))->toBe([0, 0, 400]);
});

it('changes nothing by itself when the complaint comes after the share was paid', function (): void {
    expect(($this->at)('2027-01-25 04:00:00'))->toBe([0, 400, 0]);
    $item = Earn::sent($this->one, $this->two, Earn::approved($this->one, $this->doctor, 400));
    $before = fn (): array => [Earn::books($this->doctor), $item->refresh()->status, DB::table('journal_entries')->count(),
        (array) DB::table('doctor_earnings')->where('booking_id', $this->booking->id)->first(['released_at', 'clawed_back_taka', 'ended_at'])];
    $stood = $before();

    ComplaintFixtures::filed($this->user, 'payment', visit: $this->booking->id);
    ($this->at)('2027-01-26 04:00:00');

    expect($before())->toBe($stood)->and($stood[0])->toBe([0, 0, 400]);
});

it('holds nothing for a complaint that the doctor filed', function (): void {
    ComplaintFixtures::filed($this->login, 'technical', visit: $this->booking->id);

    expect(($this->at)('2027-01-25 04:00:00'))->toBe([0, 400, 0]);
});
