<?php

declare(strict_types=1);

use App\Modules\Doctors\Actions\Schedule\AddScheduleException;
use App\Modules\Doctors\Actions\Schedule\RemoveScheduleException;
use App\Modules\Doctors\Enums\ExceptionKind;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\ScheduleFixtures;

/*
 * Extra hours for one speciality of the doctor (the lead's decision of 23 December on plan-WP-11 decision 32), and the
 * banner of the doctor's consent on DC-17 (decision 46). The doctor has a main speciality, priced for video and audio, and a
 * second one, priced for audio only. Now is Friday 15 January 2027, 12:00 in Dhaka.
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = AccessFixtures::boot();
    $this->doctor = CalendarFixtures::doctor();
    $this->login = ScheduleFixtures::login($this->doctor);
    $this->main = CalendarFixtures::primary($this->doctor);
    $this->second = CalendarFixtures::speciality();
    DB::table('doctor_specialities')->insert(['doctor_id' => $this->doctor, 'speciality_id' => $this->second, 'is_primary' => false]);
    CalendarFixtures::fee($this->second, 'audio');
    ScheduleFixtures::onConsole($this->login);
});

/** @return list<array{0: string, 1: string}> speciality and modes of the free times on Wednesday the 20th */
function wp11d_wednesday(string $doctorId): array
{
    return DB::table('slots')->where('doctor_id', $doctorId)->where('status', 'open')->whereRaw("(starts_at AT TIME ZONE 'Asia/Dhaka')::date = '2027-01-20'")
        ->orderBy('starts_at')->get()->map(fn (object $slot): array => [$slot->speciality_id, $slot->modes])->all();
}

/** @return array<string, mixed> extra hours on Wednesday the 20th, 18:00 to 19:00, as a page or an app sends them */
function wp11d_extra(array $change = []): array
{
    return ['kind' => 'extra_hours', 'starts_at' => '2027-01-20 18:00', 'ends_at' => '2027-01-20 19:00', 'slot_minutes' => 30, 'modes' => ['video', 'audio'], ...$change];
}

it('makes the times with the chosen speciality and its prices, and keeps it in the log', function (): void {
    $values = ScheduleFixtures::exception(ExceptionKind::ExtraHours, '2027-01-20 18:00', '2027-01-20 19:00', ['speciality_id' => $this->second]);
    $added = app(AddScheduleException::class)->handle($this->doctor, $values, $this->login);

    expect($added['exception']->speciality_id)->toBe($this->second)
        ->and(wp11d_wednesday($this->doctor))->toBe([[$this->second, '{audio}'], [$this->second, '{audio}']])
        ->and(json_decode(AccessFixtures::audits('schedule.exception_added')[0]->after, true)['speciality_id'])->toBe($this->second);

    app(RemoveScheduleException::class)->handle($this->doctor, $added['exception']->id, $this->login);
    expect(wp11d_wednesday($this->doctor))->toBe([])
        ->and(json_decode(AccessFixtures::audits('schedule.exception_removed')[0]->before, true)['speciality_id'])->toBe($this->second);
});

it('takes the main speciality when none is named', function (array $change): void {
    $this->postJson('/console/schedule/exceptions', wp11d_extra($change))->assertStatus(303);

    expect(DB::table('schedule_exceptions')->where('doctor_id', $this->doctor)->value('speciality_id'))->toBeNull()
        ->and(wp11d_wednesday($this->doctor))->toBe([[$this->main, '{audio,video}'], [$this->main, '{audio,video}']]);
})->with(['no word of it' => [[]], 'null' => [['speciality_id' => null]]]);

it('takes only an own speciality that is active, and none on an absence', function (Closure $body): void {
    $before = ScheduleFixtures::rows($this->doctor);
    $sent = $body($this->second);

    $this->postJson('/console/schedule/exceptions', $sent)->assertStatus(422)->assertJsonValidationErrors(['speciality_id'], 'errors');
    AccessFixtures::actor(['OPS']);
    $before = ['audit' => DB::table('audit_logs')->count()] + $before;
    $this->postJson("/admin/doctors/{$this->doctor}/schedule/exceptions", [...$sent, 'reason' => 'Asked by phone'])->assertStatus(422)->assertJsonValidationErrors(['speciality_id'], 'errors');
    expect(ScheduleFixtures::rows($this->doctor))->toEqual($before);
})->with([
    'of nobody' => [fn (string $second): array => wp11d_extra(['speciality_id' => '00000000-0000-7000-8000-000000000001'])],
    'of another doctor' => [fn (string $second): array => wp11d_extra(['speciality_id' => CalendarFixtures::primary(CalendarFixtures::doctor())])],
    'switched off' => [function (string $second): array {
        DB::table('specialities')->where('id', $second)->update(['is_active' => false]);

        return wp11d_extra(['speciality_id' => $second]);
    }],
    'no id' => [fn (string $second): array => wp11d_extra(['speciality_id' => 'cardiology'])],
    'on a leave' => [fn (string $second): array => ['kind' => 'leave', 'starts_at' => '2027-01-20 09:00', 'ends_at' => '2027-01-20 10:00', 'speciality_id' => $second]],
    'on a break' => [fn (string $second): array => ['kind' => 'break', 'starts_at' => '2027-01-20 09:00', 'ends_at' => '2027-01-20 10:00', 'speciality_id' => $second]],
]);

it('shows it on the page of the doctor, and staff may choose it too', function (): void {
    AccessFixtures::actor(['OPS']);
    ScheduleFixtures::notice('doctor.schedule_changed_by_staff');
    // An id in capitals is the same id.
    $this->postJson("/admin/doctors/{$this->doctor}/schedule/exceptions", wp11d_extra(['speciality_id' => Str::upper($this->second), 'reason' => 'Asked by phone']))->assertStatus(303);

    ScheduleFixtures::onConsole($this->login);
    $plan = ApplyFixtures::props('/console/schedule', 'console/schedule/index')['plan'];
    expect($plan['exceptions'][0])->toMatchArray(['kind' => 'extra_hours', 'specialityId' => $this->second])
        ->and(array_column($plan['specialities'], 'id'))->toBe([$this->main, $this->second]);
});

it('takes the same field from the doctor app', function (): void {
    $token = FlowsFixtures::bareToken($this->login, ['app:doctor']);
    $send = function (array $body) use ($token) {
        auth()->forgetGuards();

        return $this->withToken($token)->postJson('/api/v1/doctor/me/leaves', $body, ['Idempotency-Key' => (string) Str::uuid()]);
    };
    $times = ['starts_at' => '2027-01-20T12:00:00Z', 'ends_at' => '2027-01-20T13:00:00Z', 'speciality_id' => $this->second];

    $send(wp11d_extra($times))->assertStatus(201)->assertJsonPath('leave.speciality_id', $this->second);
    $send(['kind' => 'leave', ...$times])->assertStatus(422)->assertJsonValidationErrors(['speciality_id'], 'errors');
    expect(wp11d_wednesday($this->doctor))->toHaveCount(2);
});

it('sends the doctor to the consent that waits, and no longer after it was given', function (): void {
    expect(ApplyFixtures::props('/console/schedule', 'console/schedule/index')['consentDueUrl'])->toEndWith('/console/consent/doctor');

    ApplyFixtures::send('POST', '/console/consent/doctor', ['consent' => true, 'consent_version' => 1], from: '/console/consent/doctor')->assertStatus(303);

    expect(ApplyFixtures::errors())->toBe([])
        ->and(ApplyFixtures::props('/console/schedule', 'console/schedule/index')['consentDueUrl'])->toBeNull();
});
