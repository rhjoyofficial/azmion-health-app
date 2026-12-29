<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Modules\Accounts\Actions\Consent\AiListeningStatus;
use App\Modules\Booking\Actions\Booking\BookConsult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\RacePair;

/*
 * A booking waits for its slot, because somebody else has the row in hand and then lets it go (speed package). The wait is as long
 * as the other transaction, and nothing stops the office from saving in that time. What the booking writes after the wait must be
 * what is true after the wait: so it asks for the consent again and names the settings again, and keeps no answer from before.
 *
 * At READ COMMITTED only, as the app runs: at REPEATABLE READ a transaction sees the moment it began, in every version of this code.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
    [$this->doctor, $this->slot] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        $doctor = CalendarFixtures::doctor();

        return [$doctor, BookingFixtures::slot($doctor, '2027-01-17 09:00')];
    });
    $this->ready = $this->pair->committed(function (): array {
        [$user, $person] = BookingFixtures::patient();

        return [$user, $person->id, BookingFixtures::order($user, $person->id, $this->slot)];
    });
});

afterEach(function (): void {
    $this->pair->down();
});

/**
 * Books while somebody else holds the row of the slot, does $meanwhile and lets go.
 *
 * @return array{waited: bool, error: string|null, ai: bool|null, recording: string|null, rules: array<string, mixed>}
 */
function b12wait_book(Closure $meanwhile): array
{
    $test = test();
    $answer = $test->pair->race('READ COMMITTED', function () use ($test, $meanwhile): void {
        DB::select('SELECT id FROM slots WHERE id = ? FOR UPDATE', [$test->slot]);
        $meanwhile();
    }, fn (): string => app(BookConsult::class)->handle(...$test->ready)->id);
    $row = $test->pair->on(fn (): ?object => DB::table('bookings as b')->join('consults as c', 'c.booking_id', '=', 'b.id')
        ->where('b.id', $answer['value'])->first(['b.rules', 'c.ai_listening_allowed', 'c.recording_mode']));

    return [
        'waited' => $answer['waited'], 'error' => $answer['error'], 'ai' => $row?->ai_listening_allowed, 'recording' => $row?->recording_mode,
        'rules' => $row === null ? [] : json_decode($row->rules, true, flags: JSON_THROW_ON_ERROR),
    ];
}

it('lets the AI listen when nothing changed during the wait', function (): void {
    expect(b12wait_book(fn (): null => null))->toMatchArray(['waited' => true, 'error' => null, 'ai' => true]);
});

it('does not let the AI listen when a new sign-up text was published during the wait', function (): void {
    $booked = b12wait_book(function (): void {
        $published = DB::table('consent_documents')->where('key', 'signup_required')->where('status', 'published');
        $old = (clone $published)->get();
        (clone $published)->update(['status' => 'retired']);
        foreach ($old as $text) {
            DB::table('consent_documents')->insert([...(array) $text, 'id' => (string) Str::uuid7(), 'version' => $text->version + 1, 'body' => $text->body.' New.']);
        }
    });

    expect($booked)->toMatchArray(['waited' => true, 'error' => null, 'ai' => false])
        ->and($this->pair->on(fn (): bool => app(AiListeningStatus::class)->allowed($this->ready[1])))->toBeFalse();
});

it('writes the settings that the office saved during the wait', function (): void {
    $speciality = $this->pair->on(fn (): string => CalendarFixtures::primary($this->doctor));
    try {
        $booked = b12wait_book(function () use ($speciality): void {
            $office = app()->build(SettingsService::class)->asSystem();
            $office->set('recordings.default_mode', 'audio_only', SettingScope::global(), 'b12wait');
            $office->set('booking.max_reschedules', 1, SettingScope::global(), 'b12wait');
            $office->set('noshow.patient_grace_minutes', 22, SettingScope::speciality($speciality), 'b12wait');
        });
    } finally {
        // The history of the settings takes no DELETE, and its id is a number, so down() does not find these rows.
        $this->pair->committed(function (): void {
            DB::statement('SET LOCAL session_replication_role = replica');
            DB::table('setting_changes')->where('reason', 'b12wait')->delete();
        });
    }

    expect($booked)->toMatchArray(['waited' => true, 'error' => null, 'recording' => 'audio_only'])
        ->and($booked['rules'])->toMatchArray(['maxMoves' => 1, 'patientGraceMinutes' => 22]);
});
