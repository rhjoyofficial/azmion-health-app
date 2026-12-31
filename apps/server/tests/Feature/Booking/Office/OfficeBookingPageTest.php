<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Core\Ui\Words;
use App\Modules\Booking\Enums\RefundReason;
use App\Modules\Booking\Models\BookingMove;
use App\Modules\Booking\Models\BookingStatusHistory;
use App\Modules\Booking\Support\BookingProblem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * AD-15, one booking on the page of the office, and the cancel for a patient (plan-WP-12 decisions 29, 30 and 46). Group B builds
 * CancelBooking: a stand-in answers here, and the page must hand it what the staff member saw.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->staff = OfficeFixtures::office();
    OfficeFixtures::signIn($this->staff);
    $this->booking = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-17 09:00', $this->clock);
    MyBookingFixtures::basket($this->booking);
    $this->url = "/admin/bookings/{$this->booking->id}";
    $this->show = fn (): array => OfficeFixtures::props($this->url);
    $this->send = fn (array $data = []): array => ['gives' => 'rule', 'share_bp' => 10000, 'reason' => 'The patient asked us by phone.', 'version' => ETag::forModel($this->booking->refresh()), ...$data];
});

it('shows one booking with the phone in full, its life, and who may cancel it with what', function (): void {
    $props = ($this->show)();

    expect(BookingPagesContract::mismatchesFor('admin/bookings/show', $props))->toBe([])
        ->and($props['booking'])->toMatchArray(['number' => $this->booking->number, 'phone' => $this->user->refresh()->phone_enc, 'phoneOf' => 'patient', 'phoneName' => 'Rahima Begum'])
        ->and(array_column($props['steps'], 'to'))->toBe(['pending_payment', 'confirmed'])
        ->and(array_column($props['steps'], 'byStaffName'))->toBe([null, null])
        ->and($props['version'])->toBe(ETag::forModel($this->booking))
        ->and($props['cancel'])->toBe(['url' => "{$this->url}/cancel", 'ruleBp' => 10000, 'ruleTaka' => 500])
        ->and([$props['refund'], $props['cancelReason'], $props['earlier']])->toBe([null, null, []])
        ->and(OfficeFixtures::reads($this->staff))->toBe([[$this->person->id, 'staff_permission', 'OPS', $this->booking->id]]);
});

it('writes a line at every opening, also when there is no number to show', function (): void {
    DB::table('users')->where('id', $this->user->id)->update(['status' => 'locked']);

    expect(($this->show)()['booking'])->toMatchArray(['phone' => null, 'phoneOf' => null, 'phoneName' => null]);
    ($this->show)();
    expect(OfficeFixtures::reads($this->staff))->toHaveCount(2);
});

it('says what the rule gives at this hour, and nothing for one nobody paid', function (): void {
    $this->clock->set($this->booking->scheduled_start->subHours(10));
    OfficeFixtures::signIn($this->staff);
    expect(($this->show)()['cancel'])->toMatchArray(['ruleBp' => 5000, 'ruleTaka' => 250]);

    OfficeFixtures::leave($this->booking);
    expect(($this->show)()['cancel'])->toMatchArray(['ruleBp' => 10000, 'ruleTaka' => 500]);

    app()->forgetScopedInstances();
    $held = BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
    expect(OfficeFixtures::props("/admin/bookings/{$held->id}")['cancel'])->toMatchArray(['ruleBp' => null, 'ruleTaka' => null]);
});

it('offers no cancel to finance, and none for a booking that is over', function (): void {
    $over = OfficeFixtures::row($this->person->id, $this->user->id, $this->doctor, 'completed', '2027-01-14 09:00');
    expect(OfficeFixtures::props("/admin/bookings/{$over->id}")['cancel'])->toBeNull();

    OfficeFixtures::signIn(OfficeFixtures::office(['FIN'], 'Fahim Finance'));
    expect(($this->show)()['cancel'])->toBeNull();
});

it('tells the end of a booking the office cancelled: who, why, what is owed, and the earlier times', function (): void {
    BookingMove::factory()->create(['booking_id' => $this->booking->id, 'from_start' => '2027-01-16 03:00:00+00', 'to_start' => $this->booking->scheduled_start, 'moved_by' => $this->user->id, 'cause' => 'doctor_out']);
    DB::table('bookings')->where('id', $this->booking->id)->update([
        'status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $this->staff->id, 'cancel_reason' => 'The patient asked us by phone.',
        'refund_bp' => 10000, 'refund_reason' => RefundReason::OfficeCancel->value, 'refund_decided_at' => now(),
    ]);
    BookingStatusHistory::factory()->create(['booking_id' => $this->booking->id, 'from_status' => 'confirmed', 'to_status' => 'cancelled', 'changed_by' => $this->staff->id, 'changed_at' => now()->addMinute()]);
    $props = ($this->show)();

    expect(BookingPagesContract::mismatchesFor('admin/bookings/show', $props))->toBe([])
        ->and($props['cancelReason'])->toBe('The patient asked us by phone.')
        ->and($props['refund'])->toMatchArray(['state' => 'not_yet', 'taka' => null, 'reason' => 'office_cancel'])
        ->and(end($props['steps']))->toMatchArray(['to' => 'cancelled', 'byStaffName' => 'Nadia Office'])
        ->and($props['earlier'][0]['doctorCouldNotCome'])->toBeTrue()
        ->and($props['cancel'])->toBeNull();
});

it('never shows words the patient side wrote as a reason', function (): void {
    DB::table('bookings')->where('id', $this->booking->id)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $this->user->id, 'cancel_reason' => 'my fever is gone']);

    expect(($this->show)()['cancelReason'])->toBeNull();
});

describe('the cancel', function (): void {
    it('hands on what the staff member chose and saw, and goes back', function (string $gives, bool $all): void {
        $stand = OfficeFixtures::standInCancel();
        $answer = OfficeFixtures::post("{$this->url}/cancel", $sent = ($this->send)(['gives' => $gives, 'reason' => '  The patient asked us by phone.  ']), $this->url);

        [$id, $by] = $stand->asked[0];
        $answer->assertStatus(303)->assertRedirect(url($this->url))->assertSessionHasNoErrors();
        expect($stand->asked)->toHaveCount(1)->and($id)->toBe($this->booking->id)
            ->and([$by->reason, $by->user?->id, $by->giveAll, $by->shareShown, $by->words, $by->version, $by->refundTo])
            ->toBe([RefundReason::OfficeCancel, $this->staff->id, $all, 10000, 'The patient asked us by phone.', $sent['version'], null]);
    })->with(['the rule' => ['rule', false], 'everything' => ['all', true]]);

    it('takes no share for a booking nobody paid', function (): void {
        $stand = OfficeFixtures::standInCancel();
        OfficeFixtures::post("{$this->url}/cancel", ($this->send)(['share_bp' => null]), $this->url)->assertStatus(303)->assertSessionHasNoErrors();

        expect($stand->asked[0][1]->shareShown)->toBeNull();
    });

    it('asks for a reason and refuses what it cannot read, before anything is touched', function (string $field, mixed $value): void {
        $stand = OfficeFixtures::standInCancel();
        $answer = OfficeFixtures::post("{$this->url}/cancel", ($this->send)([$field => $value]), $this->url);

        $answer->assertRedirect(url($this->url));
        expect(array_keys(PeopleFixtures::errors($answer)))->toBe([$field])->and($stand->asked)->toBe([]);
    })->with([
        'no reason' => ['reason', ''], 'nine letters' => ['reason', '   ninechar '], 'too long' => ['reason', str_repeat('a', 501)], 'a list as reason' => ['reason', ['x']],
        'no choice' => ['gives', null], 'another choice' => ['gives', 'half'], 'a share above all' => ['share_bp', 10001], 'a share below nothing' => ['share_bp', -1], 'no version' => ['version', null],
    ]);

    it('brings a refusal back to the page in words', function (string $problem, string $words): void {
        OfficeFixtures::standInCancel(new BookingProblem($problem));
        $answer = OfficeFixtures::post("{$this->url}/cancel", ($this->send)(), $this->url);

        $answer->assertStatus(303)->assertRedirect(url($this->url));
        expect(PeopleFixtures::errors($answer)['form'] ?? '')->toBe(Words::get($words))
            ->and($this->booking->refresh()->status)->toBe('confirmed');
    })->with([
        // The words of the patient say "you get back"; the office reads about the patient.
        ['share_changed', 'booking_office.share_changed'], ['not_open_any_more', 'booking_errors.not_open_any_more'], ['too_late_to_cancel', 'booking_errors.too_late_to_cancel'],
    ]);

    it('keeps the code of the refusal for a caller that reads JSON', function (): void {
        OfficeFixtures::standInCancel(new BookingProblem('share_changed', facts: ['shareBp' => 5000]));

        app()->forgetScopedInstances();
        $this->postJson("{$this->url}/cancel", ($this->send)())->assertStatus(409)
            ->assertJson(['code' => 'share_changed', 'title' => Words::get('booking_office.share_changed'), 'shareBp' => 5000]);
    });

    it('keeps the typed reason out of the session', function (): void {
        OfficeFixtures::standInCancel(new BookingProblem('share_changed'));
        OfficeFixtures::post("{$this->url}/cancel", ($this->send)(['reason' => 'Karim called about zinnia']), $this->url);
        expect(json_encode(session()->all()))->not->toContain('zinnia');

        OfficeFixtures::post("{$this->url}/cancel", ($this->send)(['gives' => 'half', 'reason' => 'Karim called about zinnia']), $this->url);
        expect(json_encode(session()->all()))->not->toContain('zinnia');
    });
});
