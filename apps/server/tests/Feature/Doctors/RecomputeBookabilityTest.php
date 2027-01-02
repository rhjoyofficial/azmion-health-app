<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Doctors\Actions\Review\RecomputeBookability;
use App\Modules\Doctors\Events\DoctorBookabilityChanged;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\CalendarFixtures;

/*
 * Bookability (BR-03, plan-WP-11 decision 24). Now is Friday 15 January 2027, 12:00 in Dhaka.
 */

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->doctor = CalendarFixtures::doctor();
    CalendarFixtures::everyDay($this->doctor, '09:00', '09:30');
    DB::transaction(fn (): array => app(RecomputeBookability::class)->handle($this->doctor));
});

function wp11cBookability(string $doctorId, ?bool $was = null): array
{
    $answer = DB::transaction(fn (): array => app(RecomputeBookability::class)->handle($doctorId, $was));
    expect(DB::table('doctors')->where('id', $doctorId)->value('is_bookable'))->toBe($answer['is']);

    return [$answer['was'], $answer['is']];
}

it('says no when one of the four conditions is missing, and yes again when it is back', function (Closure $break, Closure $mend, string $slots): void {
    $break($this->doctor);
    expect(wp11cBookability($this->doctor, was: true))->toBe([true, false])
        ->and(CalendarFixtures::starts($this->doctor))->toBe([])
        ->and(CalendarFixtures::starts($this->doctor, status: $slots))->toHaveCount(31);

    $mend($this->doctor);
    expect(wp11cBookability($this->doctor))->toBe([false, true])
        ->and(CalendarFixtures::starts($this->doctor))->toHaveCount(31);
})->with([
    'suspended' => [
        fn (string $id) => DB::table('doctors')->where('id', $id)->update(['status' => 'suspended', 'is_bookable' => false]),
        fn (string $id) => DB::table('doctors')->where('id', $id)->update(['status' => 'approved']), 'blocked',
    ],
    'hidden' => [
        fn (string $id) => DB::table('doctors')->where('id', $id)->update(['is_hidden' => true, 'is_bookable' => false]),
        fn (string $id) => DB::table('doctors')->where('id', $id)->update(['is_hidden' => false]), 'blocked',
    ],
    'no verified registration' => [
        fn (string $id) => DB::table('doctor_credentials')->where('doctor_id', $id)->update(['status' => 'expired']),
        fn (string $id) => DB::table('doctor_credentials')->where('doctor_id', $id)->update(['status' => 'verified']), 'void',
    ],
    'the primary speciality is switched off' => [
        fn (string $id) => DB::table('specialities')->where('id', CalendarFixtures::primary($id))->update(['is_active' => false]),
        fn (string $id) => DB::table('specialities')->where('id', CalendarFixtures::primary($id))->update(['is_active' => true]), 'void',
    ],
]);

it('counts the last day of the registration, by the day in Dhaka', function (): void {
    DB::table('doctor_credentials')->where('doctor_id', $this->doctor)->update(['expires_on' => '2027-01-20']);

    $this->clock->set('2027-01-20 17:59:59'); // 23:59:59 on the 20th
    expect(wp11cBookability($this->doctor))->toBe([true, true]);
    $this->clock->set('2027-01-20 18:00:00'); // midnight
    expect(wp11cBookability($this->doctor))->toBe([true, false]);
});

it('never gives an applicant or a doctor without a primary speciality bookability', function (): void {
    $applicant = CalendarFixtures::doctor();
    DB::table('doctors')->where('id', $applicant)->update(['is_bookable' => false, 'status' => 'under_review']);
    $bare = CalendarFixtures::doctor();
    DB::table('doctor_specialities')->where('doctor_id', $bare)->delete();

    expect(wp11cBookability($applicant))->toBe([false, false])
        ->and(wp11cBookability($bare))->toBe([true, false]);
});

it('stays quiet over a renewal: the answer never changed, no free time changed, the calendar grew', function (): void {
    $old = DB::table('doctor_credentials')->where('doctor_id', $this->doctor)->value('id');
    DB::table('doctor_credentials')->where('id', $old)->update(['expires_on' => '2027-01-20']);
    DB::transaction(fn (): array => app(RecomputeBookability::class)->handle($this->doctor));
    $before = DB::table('slots')->where('doctor_id', $this->doctor)->where('status', 'open')->orderBy('id')->get()->all();

    // Decision 16: the old one is superseded first, and the database takes bookability away in the middle.
    DB::table('doctor_credentials')->where('id', $old)->update(['status' => 'superseded']);
    expect(DB::table('doctors')->where('id', $this->doctor)->value('is_bookable'))->toBeFalse();
    CalendarFixtures::registration($this->doctor, '2027-01-25');
    $answer = DB::transaction(fn (): array => app(RecomputeBookability::class)->handle($this->doctor, was: true));

    expect([$answer['was'], $answer['is']])->toBe([true, true])
        ->and($answer['slots'])->toBe(['kept' => [], 'made' => 5, 'withdrawn' => 0, 'blocked' => 0, 'reopened' => 0])
        ->and(DB::table('slots')->whereIn('id', array_column($before, 'id'))->orderBy('id')->get()->all())->toEqual($before);
});

it('withdraws the free times after an earlier end date though the doctor stays bookable', function (): void {
    DB::table('doctor_credentials')->where('doctor_id', $this->doctor)->update(['expires_on' => '2027-01-18']);

    expect(wp11cBookability($this->doctor))->toBe([true, true])
        ->and(CalendarFixtures::starts($this->doctor))->toBe(['2027-01-16 09:00', '2027-01-17 09:00', '2027-01-18 09:00']);
});

it('lists the taken times when it takes bookability away', function (): void {
    CalendarFixtures::hold($slot = CalendarFixtures::slotAt($this->doctor, '2027-01-17 09:00'));
    DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'suspended', 'is_bookable' => false]);
    $answer = DB::transaction(fn (): array => app(RecomputeBookability::class)->handle($this->doctor, was: true));

    expect(array_column($answer['slots']['kept'], 'release_to', 'id'))->toBe([$slot => 'blocked']);
});

it('leaves the version of the doctor alone when the answer is the same', function (): void {
    $before = DB::table('doctors')->where('id', $this->doctor)->value('updated_at');
    DB::transaction(fn (): array => app(RecomputeBookability::class)->handle($this->doctor));

    expect(DB::table('doctors')->where('id', $this->doctor)->value('updated_at'))->toBe($before);
});

it('tells the other modules after the commit, and only when the answer changed', function (): void {
    Event::fake([DoctorBookabilityChanged::class]);
    DB::transaction(fn () => app(RecomputeBookability::class)->handle($this->doctor));
    Event::assertNotDispatched(DoctorBookabilityChanged::class);

    DB::transaction(function (): void {
        DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'suspended', 'is_bookable' => false]);
        app(RecomputeBookability::class)->handle($this->doctor, was: true);
        Event::assertNotDispatched(DoctorBookabilityChanged::class);
    });
    Event::assertDispatchedTimes(DoctorBookabilityChanged::class, 1);
    Event::assertDispatched(DoctorBookabilityChanged::class, fn (DoctorBookabilityChanged $event): bool => $event->doctorId === $this->doctor && ! $event->isBookable);
});

it('refuses an unknown doctor and a call outside a transaction', function (): void {
    expect(fn () => DB::transaction(fn () => app(RecomputeBookability::class)->handle('00000000-0000-7000-8000-000000000000')))->toThrow(ModelNotFoundException::class);
    CalendarFixtures::withoutTransaction(fn () => expect(fn () => app(RecomputeBookability::class)->handle($this->doctor))->toThrow(LogicException::class));
});
