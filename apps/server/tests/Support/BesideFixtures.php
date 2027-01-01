<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\RuleSets\RuleSetKind;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Booking\Models\Booking;
use Database\Seeders\Booking\IntakeTemplateSeeder;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/** A health worker inside an open session (plan-WP-24 decisions 23 to 27): signed in, the patient beside them, a doctor with a free time. */
final class BesideFixtures
{
    public const string START = '2027-01-17 09:00';

    private function __construct(public readonly TestClock $clock, public readonly User $worker, public readonly User $patient, public Person $person, public AssistSession $session, public readonly string $doctor, public readonly string $slot) {}

    public static function open(bool $child = false): self
    {
        AccessFixtures::boot();
        $clock = PayFixtures::boot();
        (new IntakeTemplateSeeder)->run();
        $worker = HelperFixtures::worker();
        AccessFixtures::signIn($worker, stepUp: false);
        [$patient, $person] = BookingFixtures::signedUp();
        $holder = $person;
        if ($child) {
            $person = BookingFixtures::child($holder);
            PeopleFixtures::sync($holder);
        }
        $doctor = CalendarFixtures::doctor();

        return new self($clock, $worker, $patient->refresh(), $person, self::session($worker, $patient->refresh(), $person), $doctor, BookingFixtures::slot($doctor, self::START));
    }

    public static function session(User $worker, User $patient, Person $person): AssistSession
    {
        return HelperFixtures::session($worker, $person, ['phone_hash' => $patient->phone_hash]);
    }

    public function url(string $path = ''): string
    {
        return "/hw/sessions/{$this->session->id}".($path === '' ? '' : "/{$path}");
    }

    /** @return TestResponse<Response> */
    public function visit(string $path = ''): TestResponse
    {
        app()->forgetScopedInstances();
        $answer = test()->withHeaders(SettingsFixtures::inertia())->get($this->url($path));
        test()->flushHeaders();

        return $answer;
    }

    /** @param  array<string, mixed>  $data  @return TestResponse<Response> */
    public function send(string $path, array $data = [], string $method = 'post'): TestResponse
    {
        app()->forgetScopedInstances();
        $answer = test()->withHeaders(SettingsFixtures::inertia('http://localhost'.$this->url()))->{$method}($this->url($path), $data);
        test()->flushHeaders();

        return $answer;
    }

    /** "None of these signs", as the patient says it and the worker ticks it on the screen. @return TestResponse<Response> */
    public function clear(): TestResponse
    {
        return $this->send('danger-checks', ['version' => RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns), 'signs' => []]);
    }

    /** What the page of the times sends. @param  array<string, mixed>  $change  @return array<string, mixed> */
    public function order(array $change = []): array
    {
        return ['slot_id' => $this->slot, 'mode' => 'video', 'fee_shown_taka' => BookingFixtures::FEE, 'danger_check_id' => BookingFixtures::clearCheck($this->patient, $this->person->id), ...$change];
    }

    public function booked(): Booking
    {
        $this->send('bookings', $this->order())->assertStatus(303)->assertSessionHasNoErrors();

        return Booking::query()->where('person_id', $this->person->id)->latest('created_at')->firstOrFail();
    }

    /** Asks for the code of the yes, and reads it as the patient would. */
    public function yesCode(Booking $booking, string $locale = 'en'): string
    {
        $this->send("bookings/{$booking->id}/consent/code", ['version' => 1, 'shown_locale' => $locale])->assertStatus(303)->assertSessionHasNoErrors();

        return (string) FlowsFixtures::code((string) $this->patient->phone_enc);
    }

    public function over(): void
    {
        AssistSession::query()->whereKey($this->session->id)->update(['status' => 'closed', 'closed_by' => 'patient', 'closed_at' => now()]);
    }
}
