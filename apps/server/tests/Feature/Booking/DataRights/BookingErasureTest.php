<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Core\Http\ETag;
use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\BookingMove;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\NoShowRecord;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\DoctorPortal\Models\BookingIntervention;
use App\Modules\Support\Models\Complaint;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\RightsFixtures;
use Tests\Support\SignUpFixtures;

/*
 * plan-WP-12 decision 48: a deletion keeps the bookings of the person, with the form and the recording, because they are part of
 * the health record and that has its own years. The outcome says so, table by table, and until when. What the office typed about
 * the person goes at once.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    DeletionFixtures::everythingIsBuilt();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = Booking::factory()->create(['person_id' => $this->person->id, 'slot_id' => BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-14 09:00'), 'status' => 'completed']);
    BookingMove::factory()->create(['booking_id' => $this->booking->id]);
    $this->form = IntakeForm::factory()->create(['booking_id' => $this->booking->id]);
    $this->note = VoiceNote::factory()->create(['booking_id' => $this->booking->id, 'file_id' => ErasureFixtures::file($this->person, 'vault')]);
    DangerSignCheck::factory()->create(['person_id' => $this->person->id]);
});

afterEach(fn () => RightsFixtures::cleanFiles());

it('keeps the booking, the form and the recording at a deletion, and says why and until when', function (int $years, string $until): void {
    // Who looked is kept at least as long as the record (LooksKeptAsLongAsTheRecord).
    SignUpFixtures::setting('retention.access_logs.years', max(7, $years));
    SignUpFixtures::setting('retention.health_records.years_after_last_activity', $years);

    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

    $outcome = ErasureFixtures::outcome($request);
    $record = 'part of the health record, retention.health_records.years_after_last_activity, plan-WP-12 decision 48';
    expect($outcome['bookings'])->toBe(["1 kept ({$record})"])
        ->and($outcome['booking_moves'])->toBe(["1 kept ({$record})"])
        ->and($outcome['booking_status_history'])->toHaveCount(1)
        ->and($outcome['danger_sign_checks'])->toBe(["1 kept ({$record})"])
        ->and($outcome['intake_forms'][0])->toStartWith("1 kept (kept until {$until}, later if the health record grows or a legal hold stands")
        ->and($outcome['voice_notes'][0])->toStartWith("1 kept (kept until {$until},")
        ->and(IntakeForm::query()->whereKey($this->form->id)->exists())->toBeTrue()
        ->and(VoiceNote::query()->whereKey($this->note->id)->exists())->toBeTrue()
        ->and(StoredFile::query()->findOrFail($this->note->file_id)->isDeleted())->toBeFalse()
        ->and(array_filter(array_keys(ErasureFixtures::log($this->person)), fn (string $what): bool => preg_match('/^(booking|intake|voice|danger|files)/', $what) === 1))->toBe([]);
})->with([[5, '2032-01-15'], [12, '2039-01-15']]);

it('empties the words the office typed when it cancelled, and no trace of them is left', function (): void {
    $booking = BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-18 09:00'))->refresh();
    $office = User::factory()->kind('staff')->create();
    app(CancelBooking::class)->handle($booking->id, CancelBy::office($office, false, null, 'Her neighbour Jamal rang twice', ETag::forModel($booking)));

    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

    expect(DB::table('bookings')->where('id', $booking->id)->first(['status', 'cancel_reason']))->toEqual((object) ['status' => 'cancelled', 'cancel_reason' => null])
        ->and(ErasureFixtures::outcome($request)['bookings'][0])->toBe('1 anonymised (cancel_reason)')
        ->and(ErasureFixtures::log($this->person)['bookings anonymised'])->toBe(1)
        ->and((string) DB::table('audit_logs')->selectRaw("string_agg(row_to_json(audit_logs)::text, ' ') AS line")->value('line'))->not->toContain('Jamal')
        ->and((string) DB::table('booking_status_history')->selectRaw("string_agg(coalesce(reason, ''), ' ') AS line")->value('line'))->not->toContain('Jamal')
        ->and(Notification::query()->where('person_id', $this->person->id)->orWhere('user_id', $this->user->id)->count())->toBe(0);
});

it('empties what was typed when a doctor could not come, and keeps what happened, when and by whom', function (): void {
    $act = BookingIntervention::factory()->create(['booking_id' => $this->booking->id, 'reason' => 'Her neighbour Jamal rang me twice']);
    $other = BookingIntervention::factory()->create(['reason' => 'Words about another patient']);
    $before = (array) DB::table('booking_interventions')->where('id', $act->id)->sole();

    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

    $outcome = ErasureFixtures::outcome($request);
    expect((array) DB::table('booking_interventions')->where('id', $act->id)->sole())->toBe([...$before, 'reason' => '(erased text)'])
        ->and($other->refresh()->reason)->toBe('Words about another patient')
        ->and($outcome['booking_interventions'][0])->toBe('1 anonymised (reason)')
        ->and($outcome['booking_interventions'][1])->toStartWith('1 kept (part of the health record')
        ->and(ErasureFixtures::log($this->person)['booking_interventions anonymised'])->toBe(1)
        // The door is shut again in the same transaction.
        ->and((string) DB::scalar("SELECT current_setting('dorodi.person_erase', true)"))->toBe('');
});

it('waits with those words as long as the deletion waits for a complaint', function (): void {
    DeletionFixtures::everythingIsBuilt('complaints.person_id', 'complaints.raised_by');
    $act = BookingIntervention::factory()->create(['booking_id' => $this->booking->id, 'reason' => 'The patient was angry with me']);
    Complaint::factory()->create(['person_id' => $this->person->id]);

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

    expect($act->refresh()->reason)->toBe('The patient was angry with me')->and($this->person->refresh()->erased_at)->toBeNull();
});

it('empties the words the office typed about a missed consult, and keeps the fact with the health record', function (): void {
    $staff = User::factory()->kind('staff')->create();
    $record = NoShowRecord::factory()->create(['booking_id' => $this->booking->id, 'overridden_at' => now(), 'overridden_by' => $staff->id, 'override_reason' => 'Her neighbour Jamal says the power was out']);
    $other = NoShowRecord::factory()->create(['overridden_at' => now(), 'overridden_by' => $staff->id, 'override_reason' => 'Words about another patient']);
    QueueEntry::factory()->create(['booking_id' => $this->booking->id]);

    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

    $outcome = ErasureFixtures::outcome($request);
    expect($record->refresh()->override_reason)->toBe('(erased text)')->and($record->overridden_by)->toBe($staff->id)
        ->and($other->refresh()->override_reason)->toBe('Words about another patient')
        ->and($outcome['no_show_records'][0])->toBe('1 anonymised (override_reason)')
        ->and($outcome['no_show_records'][1])->toStartWith('1 kept (part of the health record')
        ->and($outcome['queue_entries'][0])->toStartWith('1 kept (part of the health record')
        ->and(ErasureFixtures::log($this->person)['no_show_records anonymised'])->toBe(1);
});
