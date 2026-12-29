<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Modules\Booking\Actions\Intake\SaveVoiceNote;
use App\Modules\Vault\Jobs\SweepVaultFilesJob;
use App\Modules\Vault\Support\FilesPointedAt;
use Database\Seeders\Booking\IntakeTemplateSeeder;
use Illuminate\Http\UploadedFile;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\IntakeFixtures;
use Tests\Support\RightsFixtures;
use Tests\Support\VaultPapers;

/*
 * The recording for the doctor (WP-12) lies in the same store as the papers of the vault (WP-18). The sweep of the vault deletes
 * files that no row names: it knows the recordings, and it does not even look at them.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    BookingFixtures::shop();
    (new IntakeTemplateSeeder)->run();
    [$user, $person] = BookingFixtures::signedUp();
    $booking = BookingFixtures::held($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-18 09:00'))->refresh();
    IntakeFixtures::save($user, $booking)->assertSessionHasNoErrors();
    $sound = UploadedFile::fake()->createWithContent('sound.mp4', (string) file_get_contents(base_path('tests/Fixtures/Sound/chrome-aac.mp4')));
    $this->note = app(SaveVoiceNote::class)->handle($user, $person->id, $booking->id, $sound);
    $this->lost = VaultPapers::file($person->id, 'lost');
    $this->clock->advance('48 hours');
});

afterEach(fn () => RightsFixtures::cleanFiles());

it('is left alone by the sweep of the vault, which takes the lost page beside it', function (bool $hasRow): void {
    $file = StoredFile::query()->findOrFail($this->note->file_id);
    if (! $hasRow) {
        $this->note->delete();
    }
    expect(app(FilesPointedAt::class)->among([$file->id]))->toBe($hasRow ? [$file->id] : []);

    SweepVaultFilesJob::dispatch(null, true);

    expect(VaultPapers::live([$file->id, $this->lost->id]))->toBe([$file->id])
        ->and(VaultPapers::hasObject($file))->toBeTrue();
})->with(['named by its row' => true, 'without its row' => false]);
