<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Modules\Booking\Actions\Intake\ReadIntake;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\IntakeFormTemplate;
use App\Modules\Booking\Models\VoiceNote;
use Database\Seeders\Booking\IntakeTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;

uses(RefreshDatabase::class);

/*
 * The form and the recording of one booking as plain values (plan-WP-12 decisions 24 and 27), for the patient's side and for the
 * doctor. The caller has asked who may read.
 */

beforeEach(function (): void {
    FlowsFixtures::boot();
    BookingFixtures::shop();
    (new IntakeTemplateSeeder)->run();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-18 09:00'));
});

function wp12a_c_read(Booking $booking): array
{
    return app(ReadIntake::class)->handle($booking);
}

/** The published form for every speciality, filled in. @param  array<string, string>  $answers */
function wp12a_c_filled(Booking $booking, array $answers): IntakeForm
{
    return IntakeForm::factory()->create([
        'booking_id' => $booking->id, 'answers_enc' => $answers, 'submitted_by' => $booking->booked_by_user_id,
        'template_id' => IntakeFormTemplate::query()->whereNull('speciality_id')->where('status', 'published')->sole()->id,
    ]);
}

it('gives the questions of the published form before anything is written', function (): void {
    $intake = wp12a_c_read($this->booking);

    expect(array_keys($intake))->toBe(['questions', 'answers', 'version', 'voice'])
        ->and(array_column($intake['questions'], 'id'))->toBe(['problem', 'since', 'medicines', 'question'])
        ->and([$intake['answers'], $intake['version'], $intake['voice']])->toBe([[], null, null]);
    foreach ($intake['questions'] as $question) {
        expect(BookingPagesContract::typeMismatches('IntakeQuestion', $question))->toBe([]);
    }
    expect($intake['questions'][1]['options'][0])->toBe(['id' => 'today', 'labelBn' => 'আজ থেকে', 'labelEn' => 'Since today']);
});

it('gives the answers in the order of the questions, with the version of the form', function (): void {
    $form = wp12a_c_filled($this->booking, ['medicines' => 'না', 'problem' => 'তিন দিন ধরে জ্বর', 'gone' => 'a question that is no more']);
    $intake = wp12a_c_read($this->booking);

    expect($intake['answers'])->toBe([['question' => 'problem', 'answer' => 'তিন দিন ধরে জ্বর'], ['question' => 'medicines', 'answer' => 'না']])
        ->and($intake['version'])->toBe(ETag::forModel($form))
        ->and((string) DB::table('intake_forms')->value('answers_enc'))->not->toContain('জ্বর');
});

it('asks the form of the speciality when there is one, and keeps a form with the questions it was begun with', function (): void {
    $special = IntakeFormTemplate::factory()->create(['speciality_id' => $this->booking->speciality_id]);
    IntakeFormTemplate::factory()->create();
    expect(array_column(wp12a_c_read($this->booking)['questions'], 'id'))->toBe(['q1', 'q2']);

    IntakeForm::factory()->create(['booking_id' => $this->booking->id, 'template_id' => $special->id]);
    $special->update(['status' => 'retired']);
    IntakeFormTemplate::factory()->create(['speciality_id' => $this->booking->speciality_id, 'version' => 2, 'questions' => [
        ['id' => 'new', 'type' => 'text', 'label_bn' => 'New', 'label_en' => 'New', 'required' => false, 'options' => []],
    ]]);

    $intake = wp12a_c_read($this->booking);
    expect(array_column($intake['questions'], 'id'))->toBe(['q1', 'q2'])
        ->and(array_column($intake['answers'], 'question'))->toBe(['q1', 'q2']);
});

it('has no questions when no form is published', function (): void {
    DB::table('intake_form_templates')->update(['status' => 'retired']);

    expect(wp12a_c_read($this->booking))->toBe(['questions' => [], 'answers' => [], 'version' => null, 'voice' => null]);
});

it('names the recording by its file, and none whose file is deleted', function (): void {
    $note = VoiceNote::factory()->create(['booking_id' => $this->booking->id, 'duration_s' => 42])->refresh();

    expect(wp12a_c_read($this->booking)['voice'])
        ->toBe(['id' => $note->id, 'fileId' => $note->file_id, 'seconds' => 42, 'recordedAt' => $note->created_at->toIso8601ZuluString()]);

    DB::table('files')->where('id', $note->file_id)->update(['deleted_at' => now()]);
    expect(wp12a_c_read($this->booking)['voice'])->toBeNull();
});
