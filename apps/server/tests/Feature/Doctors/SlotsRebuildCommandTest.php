<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Console\SlotsRebuildCommand;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;

/*
 * doctors:slots-rebuild (plan-WP-11 decision 38). Now is Friday 15 January 2027, 12:00 in Dhaka.
 */

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->doctor = CalendarFixtures::doctor();
    app(Kernel::class)->registerCommand(app(SlotsRebuildCommand::class)); // the provider's line is the lead's
});

it('withdraws the times that are an hour off, makes the right ones, and lists the consults that stay', function (): void {
    CalendarFixtures::block($this->doctor, 7, '09:00', '11:00');
    DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($this->doctor));
    // As if the clock had changed after they were made: every coming time is hours early.
    DB::statement("UPDATE slots SET starts_at = starts_at - interval '6 hours', ends_at = ends_at - interval '6 hours' WHERE starts_at >= '2027-01-20'");
    $booked = CalendarFixtures::slotAt($this->doctor, '2027-01-24 03:00');
    CalendarFixtures::book($booked);
    $promise = CalendarFixtures::promise($booked);

    $this->artisan('doctors:slots-rebuild', ['--from' => '2027-01-20'])
        ->expectsOutputToContain("doctor {$this->doctor}: 2027-01-24 03:00 booked stays")
        ->expectsOutputToContain('times made 16, withdrawn 15, consults outside the hours 1, failed 0')
        ->assertSuccessful();

    expect(CalendarFixtures::starts($this->doctor, '2027-01-24'))->toBe(['09:00', '09:30', '10:00', '10:30'])
        ->and(CalendarFixtures::promise($booked))->toEqual($promise)
        ->and(CalendarFixtures::state($booked))->toBe(['booked', 'void']);
    [$audit] = AccessFixtures::audits('slots.reconciled');
    expect([$audit->subject_id, json_decode($audit->after, true)])->toBe([$this->doctor, ['kept_count' => 1, 'made_count' => 16, 'withdrawn_count' => 15]]);

    $this->artisan('doctors:slots-rebuild', ['--from' => '2027-01-20'])->expectsOutputToContain('times made 0, withdrawn 0')->assertSuccessful();
    expect(AccessFixtures::audits('slots.reconciled'))->toHaveCount(1);
});

it('asks for a day', function (?string $from): void {
    $this->artisan('doctors:slots-rebuild', $from === null ? [] : ['--from' => $from])->assertExitCode(2);
})->with([null, 'tomorrow', '2027-02-30']);

it('goes on after a doctor who cannot be done, and says so at the end', function (): void {
    $second = CalendarFixtures::doctor();
    foreach ([$this->doctor, $second] as $doctorId) {
        CalendarFixtures::block($doctorId, 7, '09:00', '10:00');
    }
    DB::unprepared("CREATE FUNCTION wp11d_refuse() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN
        IF NEW.doctor_id = '{$this->doctor}' THEN RAISE EXCEPTION 'broken'; END IF; RETURN NEW; END \$\$;
        CREATE TRIGGER wp11d_refuse BEFORE INSERT ON slots FOR EACH ROW EXECUTE FUNCTION wp11d_refuse();");

    $this->artisan('doctors:slots-rebuild', ['--from' => '2027-01-15'])->expectsOutputToContain('failed 1')->assertExitCode(1);
    expect(CalendarFixtures::starts($second, '2027-01-17'))->toBe(['09:00', '09:30'])
        ->and(CalendarFixtures::starts($this->doctor))->toBe([]);
});
