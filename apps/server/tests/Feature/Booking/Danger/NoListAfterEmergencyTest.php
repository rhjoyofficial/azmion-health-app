<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Models\User;
use App\Modules\Booking\Actions\Booking\BookConsult;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\DangerGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * Without a published list nobody can be asked, so nobody is stopped (plan-WP-12 decision 10), except a person who had a danger
 * sign a moment ago (corrected 26 Dec 2026): the list that disappears after the tick is not a way back into booking.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->slot = BookingFixtures::slot($this->doctor, '2027-01-17 09:00');
    $this->start = "/app/people/{$this->person->id}/book";
    PeopleFixtures::web($this->user);
});

/** A sign was ticked for this person now, and then the list is withdrawn. */
function wp12a_nl_ticked(User $by, ?string $personId = null): void
{
    DangerSignCheck::factory()->emergencyShown()->create(['person_id' => $personId ?? test()->person->id, 'checked_by_user_id' => $by->id, 'created_at' => now()]);
    DB::table('rule_sets')->where(['kind' => RuleSetKind::DangerSigns->value, 'status' => 'active'])->update(['status' => 'retired']);
}

function wp12a_nl_book(?string $checkId = null): string
{
    app()->forgetScopedInstances();
    try {
        $order = BookingFixtures::order(test()->user, test()->person->id, test()->slot, ['dangerCheckId' => $checkId]);

        return app(BookConsult::class)->handle(test()->user, test()->person->id, $order)->status;
    } catch (BookingProblem $no) {
        expect([$no->status, $no->field, $no->facts])->toBe([422, 'dangerCheck', []])->and(Booking::query()->count())->toBe(0);

        return $no->problem;
    }
}

it('lets nobody through while a sign of this person is fresh, whoever ticked it, and lets them through after', function (Closure $who): void {
    wp12a_nl_ticked($who());

    expect(wp12a_nl_book())->toBe('danger_check_due');
    // booking.danger_check_minutes is 30.
    $this->clock->advance('29 minutes 59 seconds');
    expect(wp12a_nl_book())->toBe('danger_check_due');
    $this->clock->advance('1 second');
    expect(wp12a_nl_book())->toBe('pending_payment')
        ->and((string) DB::table('audit_logs')->where('action', 'booking.created')->sole()->after)->toContain('list_not_available');
})->with([
    'this login' => [fn (): User => test()->user],
    'another login' => [fn (): User => BookingFixtures::caregiver(test()->person, ['bookings'])],
]);

it('goes on without a list when the sign was of somebody else', function (): void {
    wp12a_nl_ticked($this->user, BookingFixtures::child($this->person)->id);

    expect(wp12a_nl_book())->toBe('pending_payment');
});

it('keeps a clear check that this login gave after the sign', function (): void {
    DangerSignCheck::factory()->emergencyShown()->create(['person_id' => $this->person->id, 'checked_by_user_id' => $this->user->id, 'created_at' => now()]);
    $this->clock->advance('1 minute');
    $clear = BookingFixtures::clearCheck($this->user, $this->person->id);
    DB::table('rule_sets')->where(['kind' => RuleSetKind::DangerSigns->value, 'status' => 'active'])->update(['status' => 'retired']);

    expect(app(DangerGate::class)->isDue($this->person->id, $this->user->id))->toBeFalse()->and(wp12a_nl_book($clear))->toBe('pending_payment');
});

it('offers no way on: not on the first page, not in the list of doctors, not at the times', function (): void {
    wp12a_nl_ticked($this->user);
    [$component, $first] = PeopleFixtures::page($this->start);
    expect(BookingPagesContract::mismatchesFor($component, $first))->toBe([])
        ->and([$first['dangerList'], $first['nextUrl'], $first['clearUntil']])->toBe([null, null, null])
        ->and($first['help']['number'])->toBe('999');

    [, $doctors] = PeopleFixtures::page("{$this->start}/doctors");
    [, $times] = PeopleFixtures::page("{$this->start}/doctors/{$this->doctor}");
    expect($doctors['checkUrl'])->toBe($this->start)->and($times['bookUrl'])->toBeNull();

    $this->clock->advance('30 minutes');
    [, $later] = PeopleFixtures::page($this->start);
    expect($later['nextUrl'])->toBe("{$this->start}/doctors");
});

it('tells the app the numbers to call with the refusal, and nothing of a sign', function (): void {
    wp12a_nl_ticked($this->user);
    $answer = PeopleFixtures::api('post', '/api/v1/bookings', ['slot_id' => $this->slot, 'mode' => 'video', 'fee_shown_taka' => BookingFixtures::FEE, 'danger_check_id' => null],
        [...PeopleFixtures::app($this->user), 'Idempotency-Key' => (string) Str::uuid7()])->assertStatus(422);

    OpenApiAnswer::assertMatches('/bookings', 'post', $answer);
    expect($answer->json('code'))->toBe('danger_check_due')
        ->and($answer->json('help.number'))->toBe('999')
        ->and($answer->json('help.hospitals'))->toBe([])
        ->and($answer->json('detail'))->toBe('Answer the danger-sign questions first.');
});

it('brings no numbers with another refusal of a booking', function (): void {
    CalendarFixtures::hold($this->slot);
    $answer = PeopleFixtures::api('post', '/api/v1/bookings', ['slot_id' => $this->slot, 'mode' => 'video', 'fee_shown_taka' => BookingFixtures::FEE, 'danger_check_id' => BookingFixtures::clearCheck($this->user, $this->person->id)],
        [...PeopleFixtures::app($this->user), 'Idempotency-Key' => (string) Str::uuid7()])->assertStatus(409);

    expect($answer->json())->not->toHaveKey('help');
});
