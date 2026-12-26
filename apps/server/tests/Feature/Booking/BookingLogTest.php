<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Core\Notify\Models\Notification;
use App\Core\Queues\QueueName;
use App\Core\RuleSets\RuleSetKind;
use App\Modules\Booking\Events\BookingCancelled;
use App\Modules\Booking\Events\BookingConfirmed;
use App\Modules\Booking\Events\BookingMoved;
use App\Modules\Booking\Jobs\ReleaseUnpaidBookingsJob;
use App\Modules\Booking\Jobs\TellPatientsDoctorIsOutJob;
use App\Modules\Booking\Models\Booking;
use Database\Seeders\Booking\IntakeTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FailedJobFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\IntakeFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RuleSetFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-12, T11: nothing about health leaks. One patient walks the whole way through the real doors: a danger sign, a clear answer, a
 * booking, the form, a recording, the payment, a move, a cancel by the office. Then every table of the database, every line of the
 * log and every notice is read for the words that were typed and the sign that was ticked. A new table or a new log line is read as
 * well, without a change here.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    (new IntakeTemplateSeeder)->run();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->slot = BookingFixtures::slot($this->doctor, '2027-01-17 09:00');
    $this->later = BookingFixtures::slot($this->doctor, '2027-01-19 10:00');
});

afterEach(fn () => ApplyFixtures::forgetObjects());

/** The tables that hold this word anywhere in a row, as the database would print it. @return list<string> */
function wp12a_tables_with(string $word): array
{
    $tables = DB::table('information_schema.tables')->where('table_schema', 'public')->where('table_type', 'BASE TABLE')->orderBy('table_name')->pluck('table_name');

    return $tables->filter(fn (string $table): bool => DB::table($table, 't')->whereRaw('position(? in t::text) > 0', [$word])->exists())->values()->all();
}

it('leaves no word about health in a log line, a notice, an audit row or any table but the one it belongs to', function (): void {
    $lines = [];
    Log::listen(function ($line) use (&$lines): void {
        $lines[] = $line->message.' '.json_encode($line->context, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    });
    $sign = RuleSetFixtures::activeEntryId(RuleSetKind::DangerSigns);
    $list = RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns);
    $base = "/app/people/{$this->person->id}";
    $typed = 'Zqxfever since Friday';
    $reason = 'Zqxoffice: the family asked us by phone.';

    PeopleFixtures::web($this->user);
    PeopleFixtures::form('post', "{$base}/danger-checks", ['version' => $list, 'signs' => [$sign]])->assertStatus(303)->assertSessionHasNoErrors();
    $this->clock->advance('10 minutes');
    PeopleFixtures::form('post', "{$base}/danger-checks", ['version' => $list, 'signs' => []])->assertStatus(303)->assertSessionHasNoErrors();
    $check = DB::table('danger_sign_checks')->orderByDesc('created_at')->value('id');
    PeopleFixtures::form('post', "{$base}/bookings", ['slot_id' => $this->slot, 'mode' => 'video', 'fee_shown_taka' => BookingFixtures::FEE, 'danger_check_id' => $check])
        ->assertStatus(303)->assertSessionHasNoErrors();
    $booking = Booking::query()->sole();
    IntakeFixtures::save($this->user, $booking, ['problem' => $typed])->assertStatus(303)->assertSessionHasNoErrors();
    // Refused as well: the words that were typed must not come back in an error or stay in the session.
    PeopleFixtures::form('put', IntakeFixtures::url($booking), ['answers' => ['problem' => $typed, 'nobody' => $typed], 'version' => null], IntakeFixtures::page($booking));
    PeopleFixtures::form('post', IntakeFixtures::url($booking, 'voice-note'), [
        'recording' => UploadedFile::fake()->createWithContent('Zqxname.mp4', (string) file_get_contents(base_path('tests/Fixtures/Sound/chrome-aac.mp4'))),
    ])->assertStatus(303)->assertSessionHasNoErrors();
    $session = (string) json_encode(session()->all(), JSON_UNESCAPED_UNICODE);
    $paid = MyBookingFixtures::paid($this->user, $this->person->id, $this->later);
    OfficeFixtures::signIn(OfficeFixtures::office());
    OfficeFixtures::post("/admin/bookings/{$paid->id}/cancel", ['gives' => 'all', 'share_bp' => 10_000, 'reason' => $reason, 'version' => ETag::forModel($paid->refresh())])
        ->assertStatus(303)->assertSessionHasNoErrors();

    expect($paid->refresh()->status)->toBe('cancelled')
        ->and(IntakeFixtures::stored($booking))->toContain($typed)
        // The form is encrypted, so its words stand in no table at all; the name of the file is nobody's business.
        ->and(wp12a_tables_with('Zqxfever'))->toBe([])
        ->and(wp12a_tables_with('Zqxname'))->toBe([])
        ->and(wp12a_tables_with('Zqxoffice'))->toBe(['bookings'])
        ->and(implode("\n", $lines))->not->toContain('Zqx')->not->toContain($sign)
        ->and($session)->not->toContain('Zqx')->not->toContain($sign);
    // The sign stands in the list of the medical lead and in the answer of the patient, and nowhere else.
    expect(array_values(array_diff(wp12a_tables_with($sign), ['danger_signs', 'danger_sign_checks'])))->toBe([]);
    foreach (DB::table('notifications')->pluck('id') as $id) {
        $notice = Notification::query()->findOrFail($id);
        expect($notice->title.' '.$notice->body_enc.' '.json_encode($notice->getAttributes()['data'] ?? null))->not->toContain('Zqx')->not->toContain($sign);
    }
});

it('sends events that carry the id of the booking and nothing else', function (string $event): void {
    $fields = array_map(fn (ReflectionProperty $field): string => $field->getName(), (new ReflectionClass($event))->getProperties());

    expect($fields)->toBe(['bookingId']);
})->with([BookingConfirmed::class, BookingMoved::class, BookingCancelled::class]);

/** The real log file of this journey, as it lies on the disk of the server. */
function wp12a_log_of(Closure $journey): string
{
    $path = storage_path('logs/wp12a-'.Str::uuid()->toString().'.log');
    config(['logging.channels.wp12a' => array_merge(config('logging.channels.single'), ['path' => $path]), 'logging.default' => 'wp12a', 'app.debug' => false]);
    Log::forgetChannel('wp12a');
    try {
        $journey();

        return is_file($path) ? (string) file_get_contents($path) : '';
    } finally {
        Log::forgetChannel('wp12a');
        if (is_file($path)) {
            unlink($path);
        }
    }
}

/** From now on no row of this table can be written: the database names the whole row in its error, the worst case there is. */
function wp12a_full(string $table): void
{
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::unprepared("ALTER TABLE {$table} ADD CONSTRAINT wp12a_full CHECK (id IS NULL) NOT VALID");
}

describe('when a save fails in the middle', function (): void {
    beforeEach(function (): void {
        (new IntakeTemplateSeeder)->run();
        $this->paid = MyBookingFixtures::paid($this->user, $this->person->id, $this->later);
    });

    it('says to the person that it failed, and to the log nothing of what was typed', function (string $table, Closure $save, string $kept): void {
        $answer = null;
        $log = wp12a_log_of(function () use ($table, $save, &$answer): void {
            wp12a_full($table);
            $answer = $save($this);
        });

        expect($answer->getStatusCode())->toBe(500)
            ->and((string) $answer->getContent())->not->toContain('Zqx')
            // The failure itself is in the log, with the table it happened in: without that nobody could repair it.
            ->and($log)->toContain('SQLSTATE')->toContain($table)
            ->and($log)->not->toContain('Zqx')->not->toContain('Failing row')
            ->and($log)->not->toContain($kept)
            ->and(wp12a_tables_with('Zqx'))->toBe([]);
    })->with([
        'the form' => ['intake_forms', fn (object $test): TestResponse => IntakeFixtures::save($test->user, $test->paid, ['problem' => 'Zqxfever since Friday']), 'since Friday'],
        'the recording' => ['voice_notes', function (object $test): TestResponse {
            PeopleFixtures::web($test->user);

            return PeopleFixtures::form('post', IntakeFixtures::url($test->paid, 'voice-note'), [
                'recording' => UploadedFile::fake()->createWithContent('Zqxname.mp4', (string) file_get_contents(base_path('tests/Fixtures/Sound/chrome-aac.mp4'))),
            ]);
        }, 'Zqxname'],
        'the reason of the office' => ['bookings', function (object $test): TestResponse {
            OfficeFixtures::signIn(OfficeFixtures::office());

            return OfficeFixtures::post("/admin/bookings/{$test->paid->id}/cancel", [
                'gives' => 'all', 'share_bp' => 10_000, 'reason' => 'Zqxoffice: the family asked us by phone.', 'version' => ETag::forModel($test->paid->refresh()),
            ]);
        }, 'the family asked'],
    ]);

    it('keeps no more than ids and states of a job that fails: in the table, in Valkey where Horizon looks, in the log', function (): void {
        IntakeFixtures::save($this->user, $this->paid, ['problem' => 'Zqxfever since Friday'])->assertSessionHasNoErrors();
        DB::table('bookings')->where('id', $this->paid->id)->update(['cancel_reason' => 'Zqxoffice: the family asked us by phone.']);
        // A held time that no booking names: the clean-up frees it, outside the catch around each booking.
        CalendarFixtures::hold($this->slot);
        DB::table('slots')->where('id', $this->slot)->update(['hold_expires_at' => now()->subMinutes(6)]);
        FailedJobFixtures::boot();
        try {
            dispatch(new ReleaseUnpaidBookingsJob);
            dispatch(new TellPatientsDoctorIsOutJob);
            $traces = FailedJobFixtures::traces(function (): void {
                wp12a_full('slots');
                wp12a_full('bookings');
                FailedJobFixtures::work(implode(',', array_column(QueueName::cases(), 'value')));
                // The office's words stand in the row, and this job fails while it writes that row.
                FailedJobFixtures::push(fn () => DB::transaction(fn () => DB::table('bookings')->where('id', $this->paid->id)->update(['updated_at' => now()])));
            });
        } finally {
            FailedJobFixtures::forget();
        }

        expect(DB::table('failed_jobs')->count())->toBe(2);
        foreach ($traces as $text) {
            expect($text)->toContain('SQLSTATE[23514]', 'ReleaseUnpaidBookingsJob', '"bookings"')
                ->not->toContain('Zqx')->not->toContain('the family')->not->toContain('Failing row')->not->toContain($this->person->id);
        }
        expect(wp12a_tables_with('Zqx'))->toBe(['bookings']);
    });
});
