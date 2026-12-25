<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Booking\Actions\Intake\RemoveVoiceNote;
use App\Modules\Booking\Actions\Intake\SaveIntake;
use App\Modules\Booking\Actions\Intake\SaveVoiceNote;
use App\Modules\Booking\Models\IntakeForm;
use Database\Seeders\Booking\IntakeTemplateSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\RacePair;

/*
 * Two people, or two tabs, at the form and the recording of one booking in the same moment (plan-WP-12, "Races"): two connections that
 * commit, at READ COMMITTED and at REPEATABLE READ, ordered by the database (RacePair).
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
    [$this->user, $this->person, $this->booking] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        if (DB::table('intake_form_templates')->where('status', 'published')->whereNull('speciality_id')->doesntExist()) {
            (new IntakeTemplateSeeder)->run();
        }
        [$user, $person] = BookingFixtures::patient();
        $booking = BookingFixtures::held($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));

        return [$user, $person->id, $booking->id];
    });
    $this->save = fn (string $words, ?string $version = null): string => app(SaveIntake::class)
        ->handle($this->user, $this->person, $this->booking, ['problem' => $words], $version)->id;
    $this->say = fn (): string => app(SaveVoiceNote::class)->handle($this->user, $this->person, $this->booking,
        UploadedFile::fake()->createWithContent('a.mp4', (string) file_get_contents(base_path('tests/Fixtures/Sound/tone.m4a'))))->id;
    $this->words = fn (): array => $this->pair->on(fn (): array => IntakeForm::query()->where('booking_id', $this->booking)->get()->map(fn (IntakeForm $form): string => $form->answers_enc['problem'])->all());
    $this->notes = fn (): array => $this->pair->on(fn (): array => DB::table('voice_notes')->where('booking_id', $this->booking)->pluck('id')->all());
    $this->files = fn (): int => $this->pair->on(fn (): int => DB::table('files')->where('owner_person_id', $this->person)->whereNull('deleted_at')->count());
});

afterEach(function (): void {
    $this->pair->on(fn () => ApplyFixtures::forgetObjects());
    $this->pair->down();
});

it('keeps the first of two first saves and tells the second', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level, fn () => ($this->save)('the first'), fn () => ($this->save)('the second'));

    expect($answer['waited'])->toBeTrue()->and($answer['value'])->toBeNull()->and($answer['error'])->toContain('StaleWrite')
        ->and(($this->words)())->toBe(['the first']);
})->with(RacePair::LEVELS);

it('keeps the first of two later saves from one version and tells the second', function (string $level): void {
    $this->pair->committed(fn () => ($this->save)('the start'));
    $version = $this->pair->on(fn (): string => ETag::forModel(IntakeForm::query()->where('booking_id', $this->booking)->sole()));

    $answer = $this->pair->raceThenAgain($level, fn () => ($this->save)('the first', $version), fn () => ($this->save)('the second', $version));

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toContain('StaleWrite')->and(($this->words)())->toBe(['the first']);
})->with(RacePair::LEVELS);

it('does not write into a booking that was cancelled a moment before', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level,
        fn () => DB::table('bookings')->where('id', $this->booking)->update(['status' => 'cancelled']),
        fn () => ($this->save)('too late'),
    );

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBe('intake_closed')->and(($this->words)())->toBe([]);
})->with(RacePair::LEVELS);

it('does not write for a login that was locked a moment before', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level,
        fn () => User::query()->whereKey($this->user->id)->update(['status' => 'locked']),
        fn () => ($this->save)('locked out'),
    );

    expect($answer['value'])->toBeNull()->and($answer['error'])->not->toBeNull()->and(($this->words)())->toBe([]);
})->with(RacePair::LEVELS);

it('keeps one recording and one file of two that are sent at once', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level, fn () => ($this->say)(), fn () => ($this->say)());

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()->and(($this->notes)())->toBe([$answer['value']]);
})->with(RacePair::LEVELS);

it('leaves no recording and no file when a remove comes behind a new one', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level, fn () => ($this->say)(),
        fn () => app(RemoveVoiceNote::class)->handle($this->user, $this->person, $this->booking));

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()->and(($this->notes)())->toBe([])->and(($this->files)())->toBe(0);
})->with(RacePair::LEVELS);
