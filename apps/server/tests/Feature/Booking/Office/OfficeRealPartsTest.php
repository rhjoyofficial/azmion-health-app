<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Core\Http\ETag;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\IntakeFormTemplate;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Payments\Jobs\SettleBookingDebtsJob;
use Database\Seeders\Booking\IntakeTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/*
 * The pages of group D with nothing standing in: the cancel of group B behind the button of the office, and the form and the
 * recording of group C on the page of the doctor. Green only where those two are merged.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = RosterFixtures::doctor(['DUT'], 'Farhana Haque');
    $this->booking = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor->id, '2027-01-17 09:00', $this->clock);
    $this->url = "/admin/bookings/{$this->booking->id}";
    $this->staff = OfficeFixtures::office();
    OfficeFixtures::signIn($this->staff);
    $this->cancel = fn (array $data = []) => OfficeFixtures::post("{$this->url}/cancel", ['gives' => 'rule', 'share_bp' => 10000, 'reason' => 'The patient asked us by phone.', 'version' => $this->version, ...$data], $this->url);
    $this->version = ETag::forModel($this->booking->refresh());
});

it('cancels for the patient, gives the slot back, and says on the page what is owed and why', function (): void {
    // The moment after the press: the job has not settled it yet.
    Queue::fake([SettleBookingDebtsJob::class]);
    ($this->cancel)()->assertStatus(303)->assertSessionHasNoErrors();
    $props = OfficeFixtures::props($this->url);

    expect(BookingPagesContract::mismatchesFor('admin/bookings/show', $props))->toBe([])
        ->and($props['booking']['status'])->toBe('cancelled')
        ->and($props['refund'])->toMatchArray(['state' => 'not_yet', 'taka' => null, 'reason' => 'office_cancel'])
        ->and([$props['cancelReason'], $props['cancel']])->toBe(['The patient asked us by phone.', null])
        ->and(array_column($props['steps'], 'to'))->toBe(['pending_payment', 'confirmed', 'cancelled'])
        ->and(last($props['steps'])['byStaffName'])->toBe('Nadia Office')
        ->and(DB::table('slots')->where('id', $this->booking->slot_id)->value('status'))->toBe('open');
});

it('takes a second press for the first, and tells a colleague in another tab that the page is old', function (): void {
    ($this->cancel)()->assertSessionHasNoErrors();
    $after = (array) DB::table('bookings')->where('id', $this->booking->id)->first();
    ($this->cancel)()->assertStatus(303)->assertSessionHasNoErrors();

    OfficeFixtures::signIn(OfficeFixtures::office(['OPS'], 'Karim Office'));
    $answer = ($this->cancel)(['gives' => 'all', 'reason' => 'Cancelled by a colleague.']);

    expect(PeopleFixtures::errors($answer))->not->toBe([])
        ->and((array) DB::table('bookings')->where('id', $this->booking->id)->first())->toBe($after)
        ->and(DB::table('booking_status_history')->where('booking_id', $this->booking->id)->where('to_status', 'cancelled')->count())->toBe(1);
});

it('cancels nothing when the rule gives less than the page showed, unless everything is given', function (): void {
    $this->clock->set($this->booking->scheduled_start->subHours(10));
    OfficeFixtures::signIn($this->staff);

    expect(PeopleFixtures::errors(($this->cancel)()))->not->toBe([])
        ->and($this->booking->refresh()->status)->toBe('confirmed');
    ($this->cancel)(['gives' => 'all'])->assertSessionHasNoErrors();
    expect($this->booking->refresh()->only(['status', 'refund_bp']))->toBe(['status' => 'cancelled', 'refund_bp' => 10000]);
});

it('shows the doctor the form as it was filled in, and a recording that plays', function (): void {
    (new IntakeTemplateSeeder)->run();
    IntakeForm::factory()->create([
        'booking_id' => $this->booking->id, 'answers_enc' => ['problem' => 'তিন দিন ধরে জ্বর', 'since' => 'today'], 'submitted_by' => $this->user->id,
        'template_id' => IntakeFormTemplate::query()->whereNull('speciality_id')->where('status', 'published')->sole()->id,
    ]);
    $file = app(FileStore::class)->storeGenerated(ObjectPath::prescription((string) Str::uuid7(), 1), 'OggS sound of a cough', 'audio/ogg');
    VoiceNote::factory()->create(['booking_id' => $this->booking->id, 'file_id' => $file->id, 'duration_s' => 42]);
    OfficeFixtures::signIn(RosterFixtures::login($this->doctor), Surface::Console);
    $props = OfficeFixtures::props("/console/bookings/{$this->booking->id}");

    expect(BookingPagesContract::mismatchesFor('console/bookings/show', $props))->toBe([])
        ->and($props['answers'])->toBe([['question' => 'problem', 'answer' => 'তিন দিন ধরে জ্বর'], ['question' => 'since', 'answer' => 'today']])
        ->and(array_column($props['questions'], 'id'))->toContain('problem', 'since')
        ->and($props['voice']['seconds'])->toBe(42)
        ->and(OfficeFixtures::visit($props['voice']['url'])->assertOk()->streamedContent())->toBe('OggS sound of a cough');
});

it('shows no question to the doctor before anything is written', function (): void {
    (new IntakeTemplateSeeder)->run();
    OfficeFixtures::signIn(RosterFixtures::login($this->doctor), Surface::Console);

    expect(OfficeFixtures::props("/console/bookings/{$this->booking->id}"))->toMatchArray(['questions' => [], 'answers' => [], 'voice' => null]);
});
