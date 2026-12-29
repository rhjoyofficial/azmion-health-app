<?php

declare(strict_types=1);

use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorQualification;
use App\Modules\Doctors\Models\Speciality;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;

/*
 * The first steps of the form (plan-WP-11 decisions 8, 11, 12): who the doctor is, the degrees, the specialities. Every
 * value is checked on the server and nothing that was typed is put into the session or, in clear, into the log.
 */

beforeEach(function (): void {
    $this->clock = ApplyFixtures::boot();
    $this->doctor = ApplyFixtures::applicant(values: ['updated_at' => '2027-01-15 06:00:00+00']);
    ApplyFixtures::signIn($this->doctor);
});

/** @param array<string, mixed> $values @return array<string, mixed> */
function wp11a_profile(array $values = []): array
{
    return [
        'name' => 'Sample Nasrin Akter', 'title' => 'Dr.', 'sex' => 'female', 'languages' => ['en', 'bn'], 'bio_bn' => '', 'bio_en' => 'Heart care.',
        'contact_phone' => '01712-345678', 'bmdc_number' => ' sample-771 ', ...$values,
    ];
}

function wp11a_save(string $part, array $data): array
{
    ApplyFixtures::send('PUT', "/console/application/{$part}", $data)->assertStatus(303);

    return ApplyFixtures::errors();
}

it('saves who the doctor is, the phone as +880 and the number as the team compares it', function (): void {
    expect(wp11a_save('profile', wp11a_profile()))->toBe([]);

    $doctor = $this->doctor->refresh();
    expect($doctor->only(['full_name', 'title', 'sex', 'languages', 'bio_bn', 'bio_en', 'contact_phone', 'bmdc_number']))->toBe([
        'full_name' => 'Sample Nasrin Akter', 'title' => 'Dr.', 'sex' => 'female', 'languages' => ['bn', 'en'], 'bio_bn' => null, 'bio_en' => 'Heart care.',
        'contact_phone' => '+8801712345678', 'bmdc_number' => $doctor->bmdc_number,
    ])->and(strtoupper($doctor->bmdc_number))->toBe('SAMPLE-771');
});

it('writes one line in the log, with no name, phone or text in clear', function (): void {
    wp11a_save('profile', wp11a_profile());

    $rows = AccessFixtures::audits('doctor.profile_updated');
    expect($rows)->toHaveCount(1);
    $line = ApplyFixtures::logText('doctor.profile_updated');
    expect($line)->toContain('full_name');
    wp11a_save('profile', wp11a_profile());
    expect(AccessFixtures::audits('doctor.profile_updated'))->toHaveCount(1);
    foreach (['Nasrin', '1712345678', 'Heart care'] as $private) {
        expect($line)->not->toContain($private);
    }
    expect($rows[0]->actor_user_id ?? $rows[0]->actor_id ?? null)->toBe($this->doctor->user_id);
});

it('refuses a wrong value on its own field and puts nothing typed into the session', function (string $field, mixed $value): void {
    $errors = wp11a_save('profile', wp11a_profile([$field => $value]));

    expect(array_values(array_unique(array_map(fn (string $key): string => explode('.', $key)[0], array_keys($errors)))))->toBe([$field])
        ->and($this->doctor->refresh()->full_name)->not->toBe('Sample Nasrin Akter')
        ->and(session()->has('_old_input'))->toBeFalse()
        ->and(json_encode(session()->all()))->not->toContain('Nasrin');
})->with([
    'no name' => ['name', ''],
    'a name of one letter' => ['name', 'A'],
    'a name with a line break' => ['name', "Nasrin\nAkter"],
    'a name too long' => ['name', str_repeat('a', 121)],
    'a long title' => ['title', str_repeat('a', 41)],
    'another sex' => ['sex', 'unknown'],
    'no language' => ['languages', []],
    'a language that is not on the list' => ['languages', ['bn', 'xx']],
    'a language twice' => ['languages', ['bn', 'bn']],
    'a bio too long' => ['bio_bn', str_repeat('ক', 2001)],
    'a foreign phone' => ['contact_phone', '+447911123456'],
    'no BMDC number' => ['bmdc_number', ''],
    'a BMDC number that is none' => ['bmdc_number', '<b>1</b>'],
    'a real number on the trial site' => ['bmdc_number', 'A-12345'],
]);

it('says nothing about a BMDC number that somebody else has', function (): void {
    ApplyFixtures::doctor(values: ['bmdc_number' => 'SAMPLE-771']);

    expect(wp11a_save('profile', wp11a_profile()))->toBe([]);
});

it('takes no other column from the form', function (): void {
    wp11a_save('profile', wp11a_profile(['status' => 'approved', 'is_bookable' => true, 'duty_roles' => ['supervisor'], 'user_id' => (string) Str::uuid7(), 'is_sample' => false]));

    expect($this->doctor->refresh()->only(['status', 'is_bookable', 'user_id', 'is_sample']))
        ->toBe(['status' => 'draft', 'is_bookable' => false, 'user_id' => $this->doctor->user_id, 'is_sample' => true]);
});

it('replaces the degrees as a whole, in the order of the form', function (): void {
    DoctorQualification::factory()->create(['doctor_id' => $this->doctor->id, 'sort' => 1]);

    expect(wp11a_save('qualifications', ['qualifications' => [
        ['degree' => 'MBBS', 'institute' => 'SBMC', 'year' => 2010], ['degree' => 'FCPS', 'institute' => null, 'year' => null],
    ]]))->toBe([]);
    expect(DB::table('doctor_qualifications')->where('doctor_id', $this->doctor->id)->orderBy('sort')->get(['degree', 'institute', 'year', 'sort'])->map(fn (object $r): array => (array) $r)->all())
        ->toBe([['degree' => 'MBBS', 'institute' => 'SBMC', 'year' => 2010, 'sort' => 1], ['degree' => 'FCPS', 'institute' => null, 'year' => null, 'sort' => 2]]);

    expect(wp11a_save('qualifications', ['qualifications' => []]))->toBe([])
        ->and(DB::table('doctor_qualifications')->where('doctor_id', $this->doctor->id)->count())->toBe(0);
});

it('refuses a wrong list of degrees and keeps the old one', function (array $rows, string $field): void {
    DoctorQualification::factory()->create(['doctor_id' => $this->doctor->id, 'sort' => 1]);

    expect(array_keys(wp11a_save('qualifications', ['qualifications' => $rows])))->toBe([$field])
        ->and(DB::table('doctor_qualifications')->where('doctor_id', $this->doctor->id)->count())->toBe(1);
})->with([
    'more than twelve' => [array_fill(0, 13, ['degree' => 'MBBS', 'institute' => null, 'year' => null]), 'qualifications'],
    'no degree' => [[['degree' => '', 'institute' => 'SBMC', 'year' => 2010]], 'qualifications.0.degree'],
    'a year to come' => [[['degree' => 'MBBS', 'institute' => null, 'year' => 2028]], 'qualifications.0.year'],
    'a year too old' => [[['degree' => 'MBBS', 'institute' => null, 'year' => 1949]], 'qualifications.0.year'],
    'an unknown key' => [[['degree' => 'MBBS', 'institute' => null, 'year' => null, 'sort' => 9]], 'qualifications.0'],
]);

it('replaces the specialities as a whole, one of them the main one', function (): void {
    $old = ApplyFixtures::speciality($this->doctor);
    [$one, $two] = Speciality::factory()->count(2)->create();

    expect(wp11a_save('specialities', ['specialities' => [$one->id, $two->id], 'primary' => $two->id]))->toBe([]);
    $rows = DB::table('doctor_specialities')->where('doctor_id', $this->doctor->id)->pluck('is_primary', 'speciality_id')->all();
    expect($rows)->toEqualCanonicalizing([$one->id => false, $two->id => true])
        ->and($rows)->not->toHaveKey($old->id);
});

it('refuses a wrong list of specialities and keeps the old one', function (Closure $list, string $field): void {
    $old = ApplyFixtures::speciality($this->doctor);

    expect(array_map(fn (string $key): string => explode('.', $key)[0], array_keys(wp11a_save('specialities', $list()))))->toBe([$field])
        ->and(DB::table('doctor_specialities')->where('doctor_id', $this->doctor->id)->pluck('speciality_id')->all())->toBe([$old->id]);
})->with([
    'none' => [fn (): array => ['specialities' => [], 'primary' => (string) Str::uuid7()], 'specialities'],
    'more than the setting allows' => [function (): array {
        $ids = Speciality::factory()->count(4)->create()->modelKeys();

        return ['specialities' => $ids, 'primary' => $ids[0]];
    }, 'specialities'],
    'one that is switched off' => [function (): array {
        $id = Speciality::factory()->create(['is_active' => false])->id;

        return ['specialities' => [$id], 'primary' => $id];
    }, 'specialities'],
    'one that is not there' => [function (): array {
        $id = (string) Str::uuid7();

        return ['specialities' => [$id], 'primary' => $id];
    }, 'specialities'],
    'a main one outside the list' => [fn (): array => ['specialities' => [Speciality::factory()->create()->id], 'primary' => Speciality::factory()->create()->id], 'primary'],
]);

it('changes nothing in an application that was sent', function (string $status): void {
    Doctor::query()->whereKey($this->doctor->id)->update(['status' => $status, 'submitted_at' => '2027-01-15 05:00:00+00', 'is_bookable' => false]);
    $id = Speciality::factory()->create()->id;

    // Not a bare 404: an old tab ends on the page that says where the application stands (ClosedApplicationTest).
    foreach (['profile' => wp11a_profile(), 'qualifications' => ['qualifications' => []], 'specialities' => ['specialities' => [$id], 'primary' => $id]] as $part => $data) {
        expect(wp11a_save($part, $data))->toBe(['form' => ApplyFixtures::words('application_not_open')]);
    }
    expect(AccessFixtures::audits('doctor.profile_updated'))->toBe([]);
})->with(['applied', 'under_review', 'approved', 'suspended', 'left']);

it('changes the application of who is signed in and of nobody else', function (): void {
    $other = ApplyFixtures::applicant(values: ['full_name' => 'Sample Other']);

    wp11a_save('profile', wp11a_profile(['id' => $other->id, 'doctor_id' => $other->id]));

    expect($other->refresh()->full_name)->toBe('Sample Other')->and($this->doctor->refresh()->full_name)->toBe('Sample Nasrin Akter');
});
