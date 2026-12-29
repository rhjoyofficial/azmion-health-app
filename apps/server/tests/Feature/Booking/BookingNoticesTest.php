<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Support\BookingKindRule;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Booking\Support\KindProof;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-12 decision 49: what a notice may say, who gets it, and when. And decision 19: a kind that sets a price is never sold
 * without the right to it.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $doctorId = CalendarFixtures::doctor();
    $this->doctor = User::query()->findOrFail(DB::table('doctors')->where('id', $doctorId)->value('user_id'));
    $this->booking = BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot($doctorId, '2027-01-17 09:00'));
    $this->notices = app(BookingNotices::class);
});

/** @return list<string> every key a class constant names */
function wp12a_noticeKeys(): array
{
    return array_values((new ReflectionClass(BookingNotices::class))->getConstants());
}

it('has a text in both languages for every notice, which names a doctor, a date and a time and nothing else; one to the staff may say how many', function (): void {
    foreach (wp12a_noticeKeys() as $key) {
        $texts = DB::table('notification_templates')->where('key', $key)->where('channel', 'in_app')->where('status', 'published')->get();
        expect($texts->pluck('locale')->sort()->values()->all())->toBe(['bn', 'en'], $key);
        foreach ($texts as $text) {
            preg_match_all('/\{\{\s*(\w+)\s*\}\}/', $text->title.' '.$text->body, $names);
            expect(array_diff($names[1], str_starts_with($key, 'staff.') ? ['count'] : ['doctor', 'date', 'time']))->toBe([], $key);
        }
    }
});

it('says the time in Dhaka, and leads to the booking', function (): void {
    $this->notices->patient($this->booking, BookingNotices::CONFIRMED);
    $row = Notification::query()->where('user_id', $this->user->id)->where('template_key', BookingNotices::CONFIRMED)->sole();

    expect($row->body_enc)->toContain('17/01/2027')->and($row->body_enc)->not->toContain('{{')
        ->and($row->data)->toBe(['id' => $this->booking->id, 'type' => 'booking']);
});

it('goes to the side of the patient, to the doctor of the booking and to who can help in the office, each their own', function (): void {
    $booker = BookingFixtures::caregiver($this->person, ['bookings']);
    $payer = BookingFixtures::caregiver($this->person, ['payments']);
    [$office, $finance] = [AccessFixtures::staff(['OPS']), AccessFixtures::staff(['FIN'])];
    app()->forgetScopedInstances();
    $notices = app(BookingNotices::class);
    $notices->patient($this->booking, BookingNotices::MOVED);
    $notices->doctor($this->booking, BookingNotices::FOR_DOCTOR_MOVED);
    $notices->office($this->booking, BookingNotices::FOR_OFFICE_DOCTOR_OUT);

    $got = fn (string $key): array => DB::table('notifications')->where('template_key', $key)->orderBy('user_id')->pluck('user_id')->all();
    expect($got(BookingNotices::MOVED))->toEqualCanonicalizing([$this->user->id, $booker->id])->not->toContain($payer->id)
        ->and($got(BookingNotices::FOR_DOCTOR_MOVED))->toBe([$this->doctor->id])
        ->and($got(BookingNotices::FOR_OFFICE_DOCTOR_OUT))->toBe([$office->id])->not->toContain($finance->id);
});

it('tells nobody of a change that was rolled back', function (): void {
    try {
        DB::transaction(function (): void {
            $this->notices->patient($this->booking, BookingNotices::CANCELLED);
            throw new RuntimeException('the change failed');
        });
    } catch (RuntimeException) {
    }

    expect(AccessFixtures::notices($this->user, BookingNotices::CANCELLED))->toBe(0);
});

it('sells a kind that sets its own price only with the right to exactly that kind', function (): void {
    $id = (string) Str::uuid7();
    $right = [
        BookingKind::FollowUp->value => KindProof::afterConsult(BookingKind::FollowUp, $id),
        BookingKind::AlertFollowup->value => KindProof::afterAlert($id),
        BookingKind::Referral->value => KindProof::referral($id),
    ];
    foreach (BookingKind::cases() as $kind) {
        foreach ([null, ...array_values($right)] as $proof) {
            // A report after a consult is sent free and answered in writing (WP-17 decision 39): no right makes it a booking.
            $isRight = $kind !== BookingKind::ReportFollowup && $proof === ($right[$kind->value] ?? null);
            $sold = fn () => BookingKindRule::assertMayBeSold($kind, $proof);
            $isRight ? expect($sold)->not->toThrow(LogicException::class) : expect($sold)->toThrow(LogicException::class);
        }
    }

    expect(fn () => KindProof::afterConsult(BookingKind::Referral, $id))->toThrow(InvalidArgumentException::class)
        ->and(fn () => KindProof::afterConsult(BookingKind::ReportFollowup, $id))->toThrow(InvalidArgumentException::class);
});
