<?php

declare(strict_types=1);

use App\Core\Directory\DoctorCard;
use App\Core\Directory\DoctorFilters;
use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Support\ListedDoctors;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Architecture\Support\SourceScan;
use Tests\Support\ContentFixtures;
use Tests\Support\DatabaseDoctorWorld;

/*
 * A doctor whose registration has ended is in no public read from 00:00 in Dhaka on, also when the night job that takes
 * `is_bookable` away is late or failed (review of group B, M2). Here that job never runs.
 */

/** Everything that names `is_bookable` for a reason of its own. A public read asks ListedDoctors and is never on this list. */
const FEEC_BOOKABLE_FILES = [
    'app/Core/Settings/Checks/SampleModeNeedsPublishedRules.php',
    'app/Modules/Doctors/Actions/Review/CorrectCredentialDates.php',
    'app/Modules/Doctors/Actions/Review/DecideCredential.php',
    'app/Modules/Doctors/Actions/Review/ExpireCredentials.php',
    'app/Modules/Doctors/Actions/Review/RecomputeBookability.php',
    'app/Modules/Doctors/Actions/Review/SetDoctorStatus.php',
    'app/Modules/Doctors/Actions/Schedule/ReconcileSlots.php',
    // The admin pages of the doctors: staff see the mark itself, also on a doctor no guest may see.
    'app/Modules/Doctors/Http/Support/Review/DoctorPage.php',
    'app/Modules/Doctors/Http/Support/Review/DoctorsList.php',
    'app/Modules/Doctors/Models/Doctor.php',
    'app/Modules/Doctors/Support/ListedDoctors.php',
];

afterEach(fn () => ContentFixtures::removeObjects());

it('leaves a doctor out from the first moment after the last day of the registration in Dhaka', function (Closure $read, string $ends, string $stays): void {
    // The last second of 15 January in Dhaka. The clock of the database stands in another year.
    $clock = TestClock::install('2027-01-15 17:59:59');
    $this->world = new DatabaseDoctorWorld;
    $this->doctors = [];
    foreach (['Ends' => ['2027-01-15', 'heart', 'bn', 'female'], 'Stays' => ['2027-01-16', 'skin', 'en', 'male']] as $name => [$last, $slug, $language, $sex]) {
        $doctor = $this->world->doctor(['full_name' => $name, 'credentials_valid_until' => $last, 'languages' => [$language], 'sex' => $sex], null, Speciality::factory()->create(['slug' => $slug]));
        $photo = app(FileStore::class)->storeGenerated(ObjectPath::doctorPhoto($doctor->id), $name, 'image/jpeg', name: null, createdBy: $doctor->user_id);
        DB::table('doctors')->where('id', $doctor->id)->update(['photo_file_id' => $photo->id]);
        $this->doctors[$name] = $doctor->refresh();
    }

    expect($read($this))->toEqualCanonicalizing([$ends, $stays]);
    $clock->set(CarbonImmutable::parse('2027-01-15 18:00:00', 'UTC'));
    expect($read($this))->toBe([$stays])
        ->and(DB::table('doctors')->where('is_bookable', true)->count())->toBe(2);
})->with([
    'the list of the website' => [fn (object $t): array => array_map(fn (DoctorCard $card): string => $card->name, $t->world->directory()->list(new DoctorFilters, 'en', null, 48)->items), 'Ends', 'Stays'],
    'the profile of the website' => [fn (object $t): array => array_keys(array_filter($t->doctors, fn (Doctor $doctor): bool => $t->world->directory()->find($doctor->id, 'en') !== null)), 'Ends', 'Stays'],
    'the specialities of the filter' => [fn (object $t): array => array_column($t->world->directory()->options('en')->specialities, 'slug'), 'heart', 'skin'],
    'the languages of the filter' => [fn (object $t): array => $t->world->directory()->options('en')->languages, 'bn', 'en'],
    'the sexes of the filter' => [fn (object $t): array => $t->world->directory()->options('en')->sexes, 'female', 'male'],
    'the ids of the sitemap' => [fn (object $t): array => array_values(array_map(fn (string $id): string => $t->doctors['Ends']->id === $id ? 'Ends' : 'Stays', iterator_to_array($t->world->directory()->publicIds(), false))), 'Ends', 'Stays'],
    'the list of the API' => [fn (object $t): array => $t->getJson('/api/v1/doctors')->assertOk()->json('data.*.name'), 'Ends', 'Stays'],
    'the profile of the API' => [fn (object $t): array => array_keys(array_filter($t->doctors, fn (Doctor $doctor): bool => $t->getJson("/api/v1/doctors/{$doctor->id}")->status() === 200)), 'Ends', 'Stays'],
    'the counts of the specialities' => [fn (object $t): array => array_keys(array_filter(array_column($t->getJson('/api/v1/specialities')->assertOk()->json('data'), 'doctor_count', 'slug'))), 'heart', 'skin'],
    'the photo' => [fn (object $t): array => array_keys(array_filter($t->doctors, fn (Doctor $doctor): bool => $t->get("/doctor-media/{$doctor->photo_file_id}")->getStatusCode() === 200)), 'Ends', 'Stays'],
    'the small photo' => [fn (object $t): array => array_keys(array_filter($t->doctors, fn (Doctor $doctor): bool => $t->get("/doctor-media/{$doctor->photo_file_id}/small")->getStatusCode() === 200)), 'Ends', 'Stays'],
]);

it('asks for all three: bookable, a registration that has a last day and has not passed it, and a login that is active', function (bool $isBookable, ?string $last, bool $isListed, string $login = 'active'): void {
    TestClock::install('2027-01-15 06:00:00');
    [$rule, $values] = app(ListedDoctors::class)->rule();
    $userId = User::factory()->kind('doctor')->create(['status' => $login])->id;
    $found = DB::select("SELECT 1 FROM (SELECT ?::uuid AS user_id, ?::boolean AS is_bookable, ?::date AS credentials_valid_until) d WHERE {$rule}", [$userId, $isBookable ? 'true' : 'false', $last, ...$values]);

    expect(count($found) === 1)->toBe($isListed);
})->with([
    'the last day is today' => [true, '2027-01-15', true],
    'later' => [true, '2027-01-16', true],
    'it was yesterday' => [true, '2027-01-14', false],
    'no registration' => [true, null, false],
    'not bookable' => [false, '2027-01-16', false],
    'the login is locked' => [true, '2027-01-16', false, 'locked'],
]);

it('is the only place that decides whom a guest may see', function (): void {
    $root = strlen(base_path()) + 1;
    $found = [];
    foreach (SourceScan::serverFiles(['app', 'routes']) as $path) {
        if (str_contains((string) file_get_contents($path), 'is_bookable')) {
            $found[] = str_replace('\\', '/', substr($path, $root));
        }
    }

    expect(array_values(array_diff($found, FEEC_BOOKABLE_FILES)))->toBe([], 'goes by is_bookable alone; a public read asks ListedDoctors::rule()');
});
