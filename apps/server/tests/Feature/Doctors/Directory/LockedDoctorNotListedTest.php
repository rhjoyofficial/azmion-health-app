<?php

declare(strict_types=1);

use App\Core\Directory\DoctorCard;
use App\Core\Directory\DoctorFilters;
use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Core\Time\TestClock;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Support\ListedDoctors;
use Illuminate\Support\Facades\DB;
use Tests\Support\ContentFixtures;
use Tests\Support\DatabaseDoctorWorld;

/*
 * A doctor whose sign-in is locked can answer nobody, so no guest is sent to them: not in the list, the profile, the
 * sitemap, the counts or the photo, and their free times are offered to nobody. Unlocked, they are back at once.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->world = new DatabaseDoctorWorld;
    $this->doctors = [];
    foreach (['Locked' => ['heart', 'bn', 'female'], 'Stays' => ['skin', 'en', 'male']] as $name => [$slug, $language, $sex]) {
        $doctor = $this->world->doctor(['full_name' => $name, 'languages' => [$language], 'sex' => $sex], null, Speciality::factory()->create(['slug' => $slug]));
        DatabaseDoctorWorld::free($doctor, '2027-01-15 08:00:00');
        $photo = app(FileStore::class)->storeGenerated(ObjectPath::doctorPhoto($doctor->id), $name, 'image/jpeg', name: null, createdBy: $doctor->user_id);
        DB::table('doctors')->where('id', $doctor->id)->update(['photo_file_id' => $photo->id]);
        $this->doctors[$name] = $doctor->refresh();
    }
    $this->login = fn (string $status) => DB::table('users')->where('id', $this->doctors['Locked']->user_id)->update(['status' => $status]);
});

afterEach(fn () => ContentFixtures::removeObjects());

it('leaves a doctor out while the sign-in is locked, and has them back after', function (Closure $read, string $gone, string $stays): void {
    expect($read($this))->toEqualCanonicalizing([$gone, $stays]);
    ($this->login)('locked');
    expect($read($this))->toBe([$stays]);
    ($this->login)('active');
    expect($read($this))->toEqualCanonicalizing([$gone, $stays]);
})->with([
    'the list of the website' => [fn (object $t): array => array_map(fn (DoctorCard $card): string => $card->name, $t->world->directory()->list(new DoctorFilters, 'en', null, 48)->items), 'Locked', 'Stays'],
    'the profile of the website' => [fn (object $t): array => array_keys(array_filter($t->doctors, fn (Doctor $doctor): bool => $t->world->directory()->find($doctor->id, 'en') !== null)), 'Locked', 'Stays'],
    'the specialities of the filter' => [fn (object $t): array => array_column($t->world->directory()->options('en')->specialities, 'slug'), 'heart', 'skin'],
    'the languages of the filter' => [fn (object $t): array => $t->world->directory()->options('en')->languages, 'bn', 'en'],
    'the sexes of the filter' => [fn (object $t): array => $t->world->directory()->options('en')->sexes, 'female', 'male'],
    'the ids of the sitemap' => [fn (object $t): array => array_values(array_map(fn (string $id): string => $t->doctors['Locked']->id === $id ? 'Locked' : 'Stays', iterator_to_array($t->world->directory()->publicIds(), false))), 'Locked', 'Stays'],
    'the free times of the API' => [fn (object $t): array => array_column(array_filter($t->getJson('/api/v1/doctors')->assertOk()->json('data'), fn (array $row): bool => str_contains((string) json_encode($row), '2027-01-15')), 'name'), 'Locked', 'Stays'],
    'the profile of the API' => [fn (object $t): array => array_keys(array_filter($t->doctors, fn (Doctor $doctor): bool => $t->getJson("/api/v1/doctors/{$doctor->id}")->status() === 200)), 'Locked', 'Stays'],
    'the counts of the specialities' => [fn (object $t): array => array_keys(array_filter(array_column($t->getJson('/api/v1/specialities')->assertOk()->json('data'), 'doctor_count', 'slug'))), 'heart', 'skin'],
    'the photo' => [fn (object $t): array => array_keys(array_filter($t->doctors, fn (Doctor $doctor): bool => $t->get("/doctor-media/{$doctor->photo_file_id}")->getStatusCode() === 200)), 'Locked', 'Stays'],
]);

it('leaves out a closed login too', function (): void {
    DB::table('users')->where('id', $this->doctors['Locked']->user_id)->update(['status' => 'closed', 'closed_at' => '2027-01-15 05:00:00+00']);

    expect($this->world->directory()->find($this->doctors['Locked']->id, 'en'))->toBeNull();
});

it('still finds the listed doctors by the index', function (): void {
    // With two rows the planner may as well walk any index: a table with many doctors who are not on the list shows the choice.
    DB::statement("INSERT INTO users (account_kind, email) SELECT 'doctor', 'crowd-' || n || '@example.test' FROM generate_series(1, 2000) n");
    DB::statement("INSERT INTO doctors (user_id, full_name, bmdc_number, sex, languages, status, is_sample)
        SELECT id, 'Dr. Crowd', 'SAMPLE-CR-' || row_number() OVER (), 'female', '{bn}', 'approved', true FROM users WHERE email LIKE 'crowd-%'");
    [$rule, $values] = app(ListedDoctors::class)->rule();
    DB::statement('ANALYZE doctors');
    DB::statement('ANALYZE users');
    DB::statement('SET LOCAL enable_seqscan = off');
    $plan = implode("\n", array_column(DB::select("EXPLAIN SELECT d.id FROM doctors d WHERE {$rule}", $values), 'QUERY PLAN'));

    expect($plan)->toContain('doctors_bookable_index');
});
