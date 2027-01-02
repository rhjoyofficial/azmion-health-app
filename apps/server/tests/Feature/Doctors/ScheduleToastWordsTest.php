<?php

declare(strict_types=1);

use App\Core\Ui\Words;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\ScheduleFixtures;

/*
 * Browser walk L6: "1 booked consults stay outside the new hours", also for a time somebody is only booking at this moment.
 * Now is Friday 15 January 2027, 12:00 in Dhaka; the doctor works on Sundays 09:00 to 11:00, and Sunday is the 17th.
 */

it('counts one as one, and does not call a time that is only held "booked"', function (int $many, string $start): void {
    $this->withoutVite();
    AccessFixtures::boot();
    $doctor = CalendarFixtures::doctor();
    $login = ScheduleFixtures::login($doctor);
    CalendarFixtures::block($doctor, 7, '09:00', '11:00');
    DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($doctor));
    ScheduleFixtures::onConsole($login);
    CalendarFixtures::hold(CalendarFixtures::slotAt($doctor, '2027-01-17 10:00'));
    if ($many === 2) {
        CalendarFixtures::book(CalendarFixtures::slotAt($doctor, '2027-01-17 09:00'));
    }
    app()->setLocale('en');
    $login->forceFill(['locale' => 'en'])->save();

    $this->from('/console/schedule')->call('POST', '/console/schedule/exceptions', ['kind' => 'leave', 'starts_at' => '2027-01-17 00:00', 'ends_at' => '2027-01-18 00:00'],
        server: ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => ''])->assertStatus(303);

    $message = session('inertia.flash_data.toast')['message'];
    expect($message)->toContain($start)
        ->and($message)->toContain('booked or being booked')
        ->and($message)->not->toContain('{');
})->with([
    'one' => [1, '1 time stays outside'],
    'two' => [2, '2 times stay outside'],
]);

it('has both forms in both languages', function (): void {
    foreach (['en', 'bn'] as $locale) {
        app()->setLocale($locale);
        foreach (['one', 'other'] as $form) {
            // The list stands above everything else on the page of the hours (WALK-W12A-2, finding F).
            expect(Words::get("schedule.toast.kept.{$form}", ['count' => 1]))->toContain('1')->not->toContain('schedule.')
                ->toContain($locale === 'en' ? 'at the top of this page' : 'পাতার একেবারে উপরের তালিকা');
        }
    }
});
