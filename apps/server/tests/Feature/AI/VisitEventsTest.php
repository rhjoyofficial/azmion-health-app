<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Modules\AI\Jobs\PrepareVisitJob;
use App\Modules\Booking\Events\VisitWordsChanged;
use App\Modules\Booking\Models\IntakeForm;
use Database\Seeders\Booking\IntakeTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\IntakeFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/* What the patient does tells the AI that something has changed: which booking, and nothing of what was said. */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    (new IntakeTemplateSeeder)->run();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot(RosterFixtures::doctor()->id, '2027-01-18 09:00'))->refresh();
});

afterEach(fn () => ApplyFixtures::forgetObjects());

it('says so once for each form and recording that is saved or taken away, and not when it was refused', function (): void {
    Event::fake([VisitWordsChanged::class]);
    $told = fn (int $times) => Event::assertDispatchedTimes(VisitWordsChanged::class, $times);
    IntakeFixtures::save($this->user, $this->booking)->assertSessionHasNoErrors();
    $told(1);
    IntakeFixtures::save($this->user, $this->booking, ['since' => 'days'], ETag::forModel(IntakeForm::query()->sole()))->assertSessionHasNoErrors();
    $told(2);
    IntakeFixtures::save($this->user, $this->booking, ['since' => 'never'], ETag::forModel(IntakeForm::query()->sole()))->assertSessionHasErrors();
    $told(2);

    $sound = UploadedFile::fake()->createWithContent('a.ogg', (string) file_get_contents(base_path('tests/Fixtures/Sound/tone-opus.ogg')));
    PeopleFixtures::form('post', IntakeFixtures::url($this->booking, 'voice-note'), ['recording' => $sound], IntakeFixtures::page($this->booking))->assertSessionHasNoErrors();
    $told(3);
    PeopleFixtures::form('delete', IntakeFixtures::url($this->booking, 'voice-note'), [], IntakeFixtures::page($this->booking))->assertSessionHasNoErrors();
    $told(4);
    Event::assertDispatched(VisitWordsChanged::class, fn (VisitWordsChanged $event): bool => get_object_vars($event) === ['bookingId' => $this->booking->id]);
});

it('hands the visit to the queue of the AI', function (): void {
    Queue::fake();
    IntakeFixtures::save($this->user, $this->booking)->assertSessionHasNoErrors();

    Queue::assertPushedOn('ai', PrepareVisitJob::class, fn (PrepareVisitJob $job): bool => $job->bookingId === $this->booking->id);
});

it('saves the form also when the AI is not there at all', function (): void {
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('no queue'));
    IntakeFixtures::save($this->user, $this->booking)->assertSessionHasNoErrors();

    expect(IntakeFixtures::stored($this->booking))->toBe(['problem' => IntakeFixtures::PROBLEM]);
});
