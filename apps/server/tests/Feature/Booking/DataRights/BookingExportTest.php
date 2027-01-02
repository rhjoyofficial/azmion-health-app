<?php

declare(strict_types=1);

use App\Core\DataRights\ExportBundle;
use App\Core\RuleSets\RuleSetKind;
use App\Models\User;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Actions\Intake\SaveVoiceNote;
use App\Modules\Booking\Contracts\BackSum;
use App\Modules\Booking\Contracts\MoneyBack;
use App\Modules\Booking\DataRights\BookingSection;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Enums\RefundReason;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\BookingMove;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\IntakeFormTemplate;
use App\Modules\Booking\Models\NoShowRecord;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\DoctorPortal\Models\BookingIntervention;
use Database\Seeders\Booking\IntakeTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorOutFixtures;
use Tests\Support\IntakeFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PassMoneyStandIn;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;
use Tests\Support\RuleSetFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-12 decision 48: the bookings of a person in the copy of their data, as the pages of the booking show them: the time and
 * the doctor, who did what, the form, the questions about danger signs and the recording for the doctor. The files are read back
 * from the zip somebody downloads.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    BookingFixtures::shop();
    (new IntakeTemplateSeeder)->run();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    DB::table('persons')->where('id', $this->person->id)->update(['preferred_language' => 'en']);
    $this->doctor = CalendarFixtures::doctor();
});

afterEach(fn () => RightsFixtures::cleanFiles());

/** @return array{0: string, 1: list<string>, 2: list<array<string, mixed>>} the whole copy as one text, the lines of its page, its resources */
function wp12a_e_copy(User $user, Person $person): array
{
    [, $job] = RightsFixtures::export($user, $person);
    expect($job->status)->toBe('ready');
    $zip = RightsFixtures::zip((string) $job->file_id);
    preg_match_all('/<dt>(.*?)<\/dt><dd>(.*?)<\/dd>/', $zip['summary.html'], $lines, PREG_SET_ORDER);

    return [
        implode("\n", $zip),
        array_map(fn (array $line): string => html_entity_decode($line[1].': '.$line[2], ENT_QUOTES | ENT_HTML5), $lines),
        array_column(json_decode($zip['data.json'], true, flags: JSON_THROW_ON_ERROR)['entry'], 'resource'),
    ];
}

/** @param  list<array<string, mixed>>  $resources */
function wp12a_e_only(array $resources, string $type): array
{
    return array_values(array_filter($resources, fn (array $one): bool => $one['resourceType'] === $type));
}

it('holds the booking, its form, the danger questions and the recording, in the words of the person', function (): void {
    $booking = BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'))->refresh();
    IntakeFixtures::save($this->user, $booking)->assertSessionHasNoErrors();
    $sound = UploadedFile::fake()->createWithContent('Rahima fever.mp4', (string) file_get_contents(base_path('tests/Fixtures/Sound/chrome-aac.mp4')));
    $note = app(SaveVoiceNote::class)->handle($this->user, $this->person->id, $booking->id, $sound);
    $doctor = DB::table('doctors')->where('id', $this->doctor)->first(['title', 'full_name']);
    $question = collect(IntakeFormTemplate::query()->findOrFail(IntakeForm::query()->where('booking_id', $booking->id)->value('template_id'))->questions)->firstWhere('id', 'problem');

    [$all, $lines, $resources] = wp12a_e_copy($this->user, $this->person);

    $page = implode("\n", $lines);
    expect($page)->toContain("Booking: {$booking->number} · 2027-01-18 09:00 · video · ".trim("{$doctor->title} {$doctor->full_name}"))
        ->toContain('waiting for payment · ৳'.BookingFixtures::FEE)
        ->toContain('Booked: 2027-01-15 12:00 · me')
        ->toContain("Form for the doctor: {$question['label_en']} · ".IntakeFixtures::PROBLEM)
        ->toContain('Questions about danger signs: 2027-01-15 12:00 · none of these signs')
        ->toContain("Recording for the doctor: 2027-01-15 12:00 · {$note->duration_s} · seconds · recordings/1.m4a")
        ->and($all)->not->toContain($note->file_id)->not->toContain('Rahima fever')
        // The sound itself, as it was recorded: whoever fetches the copy can listen to it.
        ->and(str_contains($all, (string) file_get_contents(base_path('tests/Fixtures/Sound/chrome-aac.mp4'))))->toBeTrue();
    $appointment = wp12a_e_only($resources, 'Appointment')[0];
    expect($appointment)->toMatchArray(['id' => $booking->id, 'status' => 'pending', 'start' => '2027-01-18T03:00:00Z', 'end' => '2027-01-18T03:30:00Z'])
        ->and($appointment['participant'][0]['actor'])->toBe(['reference' => "Patient/{$this->person->id}"])
        ->and(array_column($appointment['extension'], 'valueInteger'))->toBe([$note->duration_s])
        ->and(data_get(array_column($appointment['extension'], 'valueAttachment'), '0.url'))->toBe('recordings/1.m4a')
        ->and(wp12a_e_only($resources, 'QuestionnaireResponse'))->toHaveCount(2)
        ->and(data_get(wp12a_e_only($resources, 'QuestionnaireResponse'), '0.item.0.answer.0.valueString'))->toBe(IntakeFixtures::PROBLEM);
});

it('says in which order the time changed, who cancelled and what comes back, and which signs were ticked', function (): void {
    $booking = Booking::factory()->create(['person_id' => $this->person->id, 'slot_id' => BookingFixtures::slot($this->doctor, '2027-01-18 09:00'), 'status' => 'cancelled',
        'cancelled_at' => now(), 'cancelled_by' => $this->user->id, 'refund_bp' => 5000, 'refund_reason' => 'patient_cancel', 'refund_decided_at' => now(), 'refund_to' => 'wallet']);
    foreach ([['2027-01-17 10:00', '2027-01-18 09:00', 'doctor_out', 60], ['2027-01-16 08:00', '2027-01-17 10:00', 'patient', 120]] as [$from, $to, $cause, $ago]) {
        BookingMove::factory()->create(['booking_id' => $booking->id, 'from_start' => CalendarFixtures::at($from), 'to_start' => CalendarFixtures::at($to), 'moved_by' => $this->user->id,
            'cause' => $cause, 'moved_at' => now()->subMinutes($ago)]);
    }
    $sign = RuleSetFixtures::activeEntryId(RuleSetKind::DangerSigns);
    DangerSignCheck::factory()->emergencyShown()->create(['person_id' => $this->person->id, 'ticked_sign_ids' => [$sign]]);

    [, $lines, $resources] = wp12a_e_copy($this->user, $this->person);

    $label = DB::table('danger_signs')->where('id', $sign)->value('label_en');
    expect(array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'Time changed'))))->toBe([
        'Time changed: 2027-01-16 08:00 · to · 2027-01-17 10:00 · me',
        'Time changed: 2027-01-17 10:00 · to · 2027-01-18 09:00 · me · the doctor could not come',
    ])->and($lines)->toContain('Cancelled: 2027-01-15 12:00 · me')
        ->toContain('Money back: we are still checking how much comes back · cancelled by the patient')
        ->toContain("Questions about danger signs: 2027-01-15 12:00 · a danger sign was ticked, 999 was shown · {$label}")
        ->and(wp12a_e_only($resources, 'Appointment')[0]['status'])->toBe('cancelled');
});

it('says the sum that was decided and where it is, not the share that was promised', function (): void {
    $cancelled = fn (string $hour, array $values): string => Booking::factory()->create(['person_id' => $this->person->id, 'slot_id' => BookingFixtures::slot($this->doctor, "2027-01-18 {$hour}:00"),
        'status' => 'cancelled', 'cancelled_at' => now(), 'refund_bp' => 10000, 'refund_reason' => 'office_cancel', 'refund_decided_at' => now(), 'refund_settled_at' => now(), ...$values])->id;
    $sent = $cancelled('09', []);
    $cancelled('10', ['refund_bp' => 0, 'refund_reason' => 'patient_cancel']);
    $wallet = $cancelled('11', []);
    app()->instance(MoneyBack::class, new class([$sent => new BackSum(250, 100, 40, false, false, 'office_cancel', now()->toImmutable()), $wallet => new BackSum(500, 500, 0, false, true, 'office_cancel', now()->toImmutable())]) implements MoneyBack
    {
        /** @param  array<string, BackSum>  $sums */
        public function __construct(private readonly array $sums) {}

        public function of(array $bookingIds): array
        {
            return array_intersect_key($this->sums, array_flip($bookingIds));
        }

        public function offered(array $shares): array
        {
            return [];
        }
    });

    [, $lines] = wp12a_e_copy($this->user, $this->person);

    expect(array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'Money back'))))->toEqualCanonicalizing([
        'Money back: ৳250 · on its way · cancelled by our office · to the wallet of the account · ৳100 · an open amount from before was paid · ৳40',
        'Money back: ৳0 · nothing comes back · cancelled by the patient',
        'Money back: ৳500 · given back · cancelled by our office · to the wallet of the account',
    ]);
});

it('names somebody only while they care for the person, and never a colleague of ours or what the office typed', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    $office = User::factory()->kind('staff')->create();
    foreach (['2027-01-18 09:00' => $caregiver->id, '2027-01-18 10:00' => $office->id] as $start => $by) {
        Booking::factory()->create(['person_id' => $this->person->id, 'slot_id' => BookingFixtures::slot($this->doctor, $start), 'status' => 'cancelled', 'booked_by_user_id' => $by,
            'cancelled_at' => now(), 'cancelled_by' => $office->id, 'cancel_reason' => 'Her neighbour Jamal rang twice']);
    }

    [$while, $linesWhile] = wp12a_e_copy($this->user, $this->person);
    CaregiverLink::query()->where('caregiver_user_id', $caregiver->id)->update(['status' => 'revoked', 'revoked_at' => now(), 'ended_by' => $this->user->id]);
    $this->clock->advance('1 day');
    [$after, $linesAfter] = wp12a_e_copy($this->user, $this->person);

    expect($linesWhile)->toContain('Booked: 2027-01-15 12:00 · Karim Uddin')->toContain('Booked: 2027-01-15 12:00 · our office')->toContain('Cancelled: 2027-01-15 12:00 · our office')
        ->and($linesAfter)->toContain('Booked: 2027-01-15 12:00 · a former member')
        ->and($after)->not->toContain('Karim Uddin')
        ->and($while.$after)->not->toContain($office->id)->not->toContain('Jamal');
});

it('gives a manager the bookings of the child and nothing of their own', function (): void {
    $child = BookingFixtures::child($this->person);
    PeopleFixtures::sync($this->person);
    $own = Booking::factory()->create(['person_id' => $this->person->id, 'slot_id' => BookingFixtures::slot($this->doctor, '2027-01-18 09:00'), 'status' => 'cancelled']);
    $childs = Booking::factory()->create(['person_id' => $child->id, 'slot_id' => BookingFixtures::slot($this->doctor, '2027-01-18 10:00'), 'status' => 'cancelled', 'booked_by_user_id' => $this->user->id]);

    [$all] = wp12a_e_copy($this->user, $child);

    expect($all)->toContain($childs->number)->not->toContain($own->number);
});

it('leaves out the name of a doctor whose data was erased, and a recording that is gone', function (): void {
    $booking = Booking::factory()->create(['person_id' => $this->person->id, 'slot_id' => BookingFixtures::slot($this->doctor, '2027-01-18 09:00'), 'status' => 'cancelled']);
    $note = VoiceNote::factory()->create(['booking_id' => $booking->id]);
    DB::table('files')->where('id', $note->file_id)->update(['deleted_at' => now()]);
    $name = DB::table('doctors')->where('id', $this->doctor)->value('full_name');
    DB::table('doctors')->where('id', $this->doctor)->update(['is_bookable' => false, 'status' => 'left', 'erased_at' => now()]);

    [$all] = wp12a_e_copy($this->user, $this->person);

    expect($all)->toContain($booking->number)->not->toContain($name)->not->toContain('Recording for the doctor');
});

it('asks the same number of questions for one booking and for forty', function (): void {
    $asked = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app()->make(BookingSection::class)->export($this->person->id, new ExportBundle);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $book = function (int $many): void {
        for ($n = 0; $n < $many; $n++) {
            $booking = Booking::factory()->create(['person_id' => $this->person->id, 'status' => 'cancelled', 'cancelled_by' => $this->user->id, 'cancelled_at' => now()]);
            IntakeForm::factory()->create(['booking_id' => $booking->id]);
            VoiceNote::factory()->create(['booking_id' => $booking->id]);
            BookingMove::factory()->create(['booking_id' => $booking->id]);
            DangerSignCheck::factory()->emergencyShown()->create(['person_id' => $this->person->id]);
        }
    };
    $book(1);
    $one = $asked();
    $book(39);

    // 25 different questions: the doctor who could not come and the referrals each brought one of their own.
    expect($asked())->toBe($one)->and($one)->toBeLessThan(26);
});

it('has a word in both languages for every state, reason and kind it can meet', function (): void {
    $words = [
        ...array_map(fn (BookingStatus $one): string => "booking_status.{$one->value}", BookingStatus::cases()),
        ...array_map(fn (RefundReason $one): string => "booking_refund.{$one->value}", RefundReason::cases()),
        ...array_map(fn (string $one): string => "booking_refund_state.{$one}", ['not_yet', 'second_person', 'on_its_way', 'given_back', 'nothing']),
        'booking_refund_to.original_method', 'booking_refund_to.wallet', 'booking_refund_netted', 'booking_mode.video', 'booking_mode.audio',
        'booking_label.first', 'booking_label.follow_up', 'booking_label.bmdc_follow_up', 'booking_danger.clear', 'booking_danger.emergency_shown',
        'booking_by.office', 'booking_by.system', 'booking_by.helper', 'booking_by.doctor', 'booking_doctor_out.cancel', 'booking_doctor_out.pass',
        'booking_doctor_out.reschedule', 'booking_pass.pending', 'booking_pass.accepted', 'booking_pass.declined', 'booking_pass.lapsed', 'booking_pass.not_needed',
        'booking_to', 'booking_seconds', 'booking_status.call_not_held', 'booking_alert_call',
    ];
    $missing = [];
    foreach (['bn', 'en'] as $locale) {
        foreach ($words as $word) {
            if (__("accounts_export.value.{$word}", [], $locale) === "accounts_export.value.{$word}") {
                $missing[] = "{$locale} {$word}";
            }
        }
    }

    expect($missing)->toBe([]);
});

it('tells what was done when the doctor could not come, and never why (plan-WP-19 decision 19)', function (): void {
    PassMoneyStandIn::bind();
    $login = DoctorOutFixtures::login($this->doctor);
    DoctorOutFixtures::works($this->doctor);
    $passed = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-18 09:00');
    // Both before the first leave: a leave asks the plan again, and the plan makes this time itself.
    $gone = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-19 09:00');
    DoctorOutFixtures::pass($login, $passed, DoctorOutFixtures::colleague($this->doctor, 500, '2027-01-18 09:00'), 500, at: '2027-01-18 09:00');
    DoctorOutFixtures::cancel($login, $gone);
    $reason = (string) BookingIntervention::query()->firstOrFail()->reason;

    [$all, $lines] = wp12a_e_copy($this->user, $this->person);
    $out = array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'The doctor could not come: ')));

    expect($reason)->not->toBe('')
        ->and($all)->not->toContain($reason)
        ->and($out)->toHaveCount(2)
        ->and(implode(' ', $out))->toContain('another doctor at the same time')->toContain('without a higher price')->toContain('cancelled')
        // The same time with another doctor is no change of the time.
        ->and(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'Time changed: ')))->toBe([])
        ->and(implode(' ', array_filter($lines, fn (string $line): bool => str_starts_with($line, 'Cancelled: '))))->toContain('the doctor');
});

it('says how long somebody waited in the line, and that a consult was missed and what the office did about it', function (): void {
    $staff = User::factory()->kind('staff')->create();
    $booking = fn (string $status, string $created): Booking => Booking::factory()->instant()->create(['person_id' => $this->person->id, 'status' => $status, 'created_at' => $created]);
    $taken = $booking('completed', '2027-01-14 03:00:00+00');
    QueueEntry::factory()->create(['booking_id' => $taken->id, 'entered_at' => '2027-01-14 03:00:00+00', 'status' => 'done', 'assigned_doctor_id' => $this->doctor, 'assigned_at' => '2027-01-14 03:12:40+00',
        'assigned_how' => 'offer_accepted', 'ended_at' => '2027-01-14 03:40:00+00']);
    $left = $booking('cancelled', '2027-01-13 03:00:00+00');
    QueueEntry::factory()->create(['booking_id' => $left->id, 'entered_at' => '2027-01-13 03:00:00+00', 'status' => 'left', 'ended_at' => '2027-01-13 03:05:00+00']);
    $waiting = $booking('in_queue', '2027-01-15 05:50:00+00');
    QueueEntry::factory()->create(['booking_id' => $waiting->id, 'entered_at' => '2027-01-15 05:50:00+00', 'status' => 'waiting']);
    NoShowRecord::factory()->create(['booking_id' => $taken->id, 'party' => 'patient', 'detected_at' => '2027-01-14 03:30:00+00', 'overridden_at' => '2027-01-14 05:00:00+00', 'overridden_by' => $staff->id,
        'override_reason' => 'Her neighbour Jamal says the power was out']);
    NoShowRecord::factory()->create(['booking_id' => $left->id, 'party' => 'doctor', 'detected_at' => '2027-01-13 03:30:00+00']);
    // The line and the missed consult of somebody else.
    QueueEntry::factory()->create(['entered_at' => '2027-01-12 03:00:00+00']);
    NoShowRecord::factory()->create(['detected_at' => '2027-01-12 03:00:00+00']);

    [$all, $lines, $resources] = wp12a_e_copy($this->user, $this->person);

    $mine = array_values(array_filter($lines, fn (string $line): bool => preg_match('/^(In the line|Missed consult)/', $line) === 1));
    $extensions = array_map(fn (array $one): array => array_column($one['extension'], null, 'url'), array_column(wp12a_e_only($resources, 'Appointment'), null, 'id'));
    expect($mine)->toBe([
        'In the line: 2027-01-15 11:50 · still waiting',
        'In the line: 2027-01-14 09:00 · 12 · minutes',
        'Missed consult: 2027-01-14 09:30 · the patient did not come · changed by our office · 2027-01-14 11:00',
        'In the line: 2027-01-13 09:00 · 5 · minutes',
        'Missed consult: 2027-01-13 09:30 · the doctor did not come',
    ])->and($all)->not->toContain('Jamal')
        ->and($extensions[$taken->id]['urn:dorodi:waited-seconds']['valueInteger'])->toBe(760)
        ->and($extensions[$left->id]['urn:dorodi:waited-seconds']['valueInteger'])->toBe(300)
        ->and($extensions[$waiting->id])->not->toHaveKey('urn:dorodi:waited-seconds');
});
