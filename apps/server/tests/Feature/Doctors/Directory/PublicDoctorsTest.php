<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Time\TestClock;
use App\Modules\Doctors\Actions\Catalogue\ListPublicSpecialities;
use App\Modules\Doctors\Models\Department;
use App\Modules\Doctors\Models\DoctorQualification;
use App\Modules\Doctors\Models\Speciality;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\ContentFixtures;
use Tests\Support\DatabaseDoctorWorld;
use Tests\Support\DoctorDirectoryContract;
use Tests\Support\FeeFixtures;

/*
 * The public reads of the API (plan-WP-11 decision 48, spec/05 1.5): both languages on one answer, the filters, sorts and
 * cursors, and the keys counted one by one, so a new column of a doctor is never public by itself.
 */

const FEEC_CARD_KEYS = ['id', 'name', 'title', 'photo_url', 'photo_small_url', 'specialities', 'qualification_line', 'bmdc_number', 'languages',
    'fee_from_taka', 'next_free_at', 'modes', 'is_sample'];

beforeEach(function (): void {
    TestClock::install(DoctorDirectoryContract::NOW);
    $this->world = new DatabaseDoctorWorld;
    $this->names = fn (string $query): array => $this->getJson("/api/v1/doctors{$query}")->assertOk()->json('data.*.name');
});

afterEach(fn () => ContentFixtures::removeObjects());

it('gives a guest the card in both languages with exactly these keys', function (): void {
    $department = Department::factory()->create();
    $heart = Speciality::factory()->create(['department_id' => $department->id, 'slug' => 'heart', 'name_en' => 'Heart', 'name_bn' => 'হৃদরোগ']);
    $doctor = $this->world->doctor(['full_name' => 'Aleya Khatun', 'title' => 'Dr.', 'contact_phone' => '+8801700999888', 'languages' => ['bn'], 'bio_en' => 'Words', 'bmdc_number' => 'SAMPLE-1'], null, $heart);
    DatabaseDoctorWorld::free($doctor, '2027-01-16 03:00', ['audio']);
    FeeFixtures::price($heart->id, 500);
    $answer = $this->getJson('/api/v1/doctors')->assertOk();

    expect($answer->json('data.0'))->toBe([
        'id' => $doctor->id, 'name' => 'Aleya Khatun', 'title' => 'Dr.', 'photo_url' => null, 'photo_small_url' => null,
        'specialities' => [['slug' => 'heart', 'name_en' => 'Heart', 'name_bn' => 'হৃদরোগ']], 'qualification_line' => null, 'bmdc_number' => 'SAMPLE-1',
        'languages' => ['bn'], 'fee_from_taka' => 500, 'next_free_at' => '2027-01-16T03:00:00Z', 'modes' => ['audio'], 'is_sample' => true,
    ])
        ->and(array_keys($answer->json('data.0')))->toBe(FEEC_CARD_KEYS)
        ->and($answer->json('meta'))->toBe(['limit' => 20, 'has_more' => false, 'next_cursor' => null, 'prev_cursor' => null])
        ->and($answer->headers->getCookies())->toBe([])
        ->and($answer->getContent())->not->toContain('999888')->not->toContain($doctor->user_id);
});

it('gives the profile with both bios, the degrees, the prices in force and the first free time of each mode', function (): void {
    $doctor = $this->world->doctor(['bio_en' => 'Words', 'bio_bn' => null], null, $heart = Speciality::factory()->create(['slug' => 'heart', 'name_en' => 'Heart', 'name_bn' => 'হৃদরোগ']));
    DoctorQualification::factory()->create(['doctor_id' => $doctor->id, 'degree' => 'MBBS', 'institute' => 'DMC', 'year' => 2010, 'sort' => 1]);
    FeeFixtures::price($heart->id, 500);
    FeeFixtures::price($heart->id, 900, from: '2027-02-01 00:00:00+00', values: ['mode' => 'audio']);
    DatabaseDoctorWorld::free($doctor, '2027-01-16 03:00', ['video']);
    DatabaseDoctorWorld::free($doctor, '2027-01-17 03:00');
    $data = $this->getJson("/api/v1/doctors/{$doctor->id}")->assertOk()->json('data');

    expect(array_keys($data))->toBe([...FEEC_CARD_KEYS, 'bio_en', 'bio_bn', 'qualifications', 'fees', 'next_free_by_mode'])
        ->and([$data['bio_en'], $data['bio_bn'], $data['qualification_line']])->toBe(['Words', null, 'MBBS'])
        ->and($data['qualifications'])->toBe([['degree' => 'MBBS', 'institute' => 'DMC', 'year' => 2010]])
        ->and($data['fees'])->toBe([['speciality' => ['slug' => 'heart', 'name_en' => 'Heart', 'name_bn' => 'হৃদরোগ'], 'kind' => 'scheduled', 'mode' => 'video', 'fee_taka' => 500]])
        ->and($data['next_free_by_mode'])->toBe(['video' => '2027-01-16T03:00:00Z', 'audio' => '2027-01-17T03:00:00Z'])
        ->and($data['modes'])->toBe(['video', 'audio']);
});

it('leaves a price out whose speciality was switched while the page was being read', function (Closure $read): void {
    $doctor = $this->world->doctor([], null, $heart = Speciality::factory()->create(['name_en' => 'Heart']));
    FeeFixtures::practises($doctor, $skin = Speciality::factory()->create(['name_en' => 'Skin', 'is_active' => false]));
    FeeFixtures::price($heart->id, 500);
    FeeFixtures::price($skin->id, 700);
    // Somebody switches it on after the specialities were read and before the prices are.
    DB::listen(function ($query) use ($skin): void {
        if (str_contains($query->sql, 'from "doctor_qualifications"')) {
            DB::table('specialities')->where('id', $skin->id)->update(['is_active' => true]);
        }
    });

    expect($read($this, $doctor->id))->toBe([500])
        ->and($skin->fresh()->is_active)->toBeTrue();
})->with([
    'the API' => [fn (object $t, string $id): array => $t->getJson("/api/v1/doctors/{$id}")->assertOk()->json('data.fees.*.fee_taka')],
    'the website' => [fn (object $t, string $id): array => array_column($t->world->directory()->find($id, 'en')->fees, 'taka')],
]);

it('answers a hidden doctor, an unknown one and any other text with the same 404', function (): void {
    $bodies = [];
    foreach ([...array_values($this->world->hiddenDoctors()), '0195b3c6-7f00-4000-8000-00000000dead', 'dr-rahim', '%27', '42'] as $id) {
        $answer = $this->getJson("/api/v1/doctors/{$id}")->assertNotFound();
        $bodies[] = json_encode(array_diff_key($answer->json(), ['instance' => 1, 'request_id' => 1, 'trace_id' => 1]));
    }
    expect(array_unique($bodies))->toHaveCount(1)
        ->and($this->getJson('/api/v1/doctors')->json('data'))->toBe([]);
});

it('filters', function (): void {
    $heart = Speciality::factory()->create(['slug' => 'heart']);
    $aleya = $this->world->doctor(['full_name' => 'Aleya 100%', 'sex' => 'female', 'languages' => ['bn', 'en']], null, $heart);
    DatabaseDoctorWorld::free($aleya, '2027-01-16 03:00', ['video']);
    FeeFixtures::price($heart->id, 900);
    $bimal = $this->world->doctor(['full_name' => 'Bimal', 'sex' => 'male', 'languages' => ['bn']]);
    DatabaseDoctorWorld::free($bimal, '2027-01-18 03:00', ['audio']);
    FeeFixtures::price(FeeFixtures::primary($bimal), 300);

    expect(($this->names)('?filter[q]=0%25'))->toBe(['Aleya 100%'])
        ->and(($this->names)('?filter[speciality]=heart'))->toBe(['Aleya 100%'])
        ->and(($this->names)('?filter[sex]=male&filter[language]=bn'))->toBe(['Bimal'])
        ->and(($this->names)('?filter[mode]=audio'))->toBe(['Bimal'])
        ->and(($this->names)('?filter[fee_min]=300&filter[fee_max]=899'))->toBe(['Bimal'])
        ->and(($this->names)('?filter[available_from]=2027-01-17'))->toBe(['Bimal'])
        ->and(($this->names)('?filter[available_from]=2029-01-17'))->toBe([]);
});

it('counts the free times of the mode asked for the order', function (): void {
    $aleya = $this->world->doctor(['full_name' => 'Aleya']);
    DatabaseDoctorWorld::free($aleya, '2027-01-16 03:00', ['video']);
    DatabaseDoctorWorld::free($aleya, '2027-01-19 03:00', ['audio']);
    DatabaseDoctorWorld::free($this->world->doctor(['full_name' => 'Bimal']), '2027-01-17 03:00');

    expect(($this->names)('?filter[mode]=video'))->toBe(['Aleya', 'Bimal'])
        ->and(($this->names)('?filter[mode]=audio'))->toBe(['Bimal', 'Aleya']);
});

it('sorts and pages in both directions, each doctor once', function (string $sort, array $order): void {
    foreach (['Chitra' => [null, 200], 'Aleya' => ['2027-01-18 03:00', null], 'Dipa' => ['2027-01-16 03:00', 400], 'Bimal' => [null, 400]] as $name => [$free, $taka]) {
        $doctor = $this->world->doctor(['full_name' => $name], $free === null ? null : CarbonImmutable::parse($free, 'UTC'), $speciality = Speciality::factory()->create());
        if ($taka !== null) {
            FeeFixtures::price($speciality->id, $taka);
        }
    }
    $walk = [];
    $url = "/api/v1/doctors?sort={$sort}&limit=1";
    while ($url !== null) {
        $page = $this->getJson($url)->assertOk();
        $walk[] = $page->json('data.0.name');
        $url = $page->json('links.next');
        $last = $page;
    }
    $back = [];
    while (($url = $last->json('links.prev')) !== null) {
        $last = $this->getJson($url)->assertOk();
        $back[] = $last->json('data.0.name');
    }
    expect($walk)->toBe($order)->and($back)->toBe(array_slice(array_reverse($order), 1));
})->with([
    ['soonest', ['Dipa', 'Aleya', 'Bimal', 'Chitra']], ['name', ['Aleya', 'Bimal', 'Chitra', 'Dipa']], ['fee', ['Chitra', 'Bimal', 'Dipa', 'Aleya']],
]);

it('takes a cursor it can not read, or one of another sort, as the first page', function (): void {
    foreach (['Aleya', 'Bimal'] as $name) {
        $this->world->doctor(['full_name' => $name]);
    }
    $next = $this->getJson('/api/v1/doctors?limit=1')->json('meta.next_cursor');
    foreach (['?limit=1&cursor=nonsense', "?limit=1&sort=name&cursor={$next}", '?limit=1&cursor[]=a', '?limit=1&cursor=%00%FF'] as $query) {
        expect(($this->names)($query))->toBe(['Aleya']);
    }
});

it('names every mistake of the question and never fails on it', function (string $query, string $field): void {
    $answer = $this->getJson("/api/v1/doctors?{$query}")->assertStatus(422)->assertJsonPath('code', 'invalid_list_query');
    expect(array_keys($answer->json('errors')))->toBe([$field]);
})->with([
    ['filter=x', 'filter'], ['filter[phone]=017', 'filter.phone'], ['filter[%FF]=1', 'filter'], ['filter[q]=a', 'filter.q'], ['filter[q]=%FF%FE%FD', 'filter.q'], ['filter[q]=a%00b', 'filter.q'],
    ['filter[q][]=ab', 'filter.q'], ['filter[sex]=other', 'filter.sex'], ['filter[mode]=chat', 'filter.mode'], ['filter[fee_min]=1.5', 'filter.fee_min'],
    ['filter[fee_min]=500&filter[fee_max]=100', 'filter.fee_max'], ['filter[available_from]=2027-02-30', 'filter.available_from'], ['filter[available_from]=2027-01-14', 'filter.available_from'],
    ['sort=rating', 'sort'], ['sort[]=fee', 'sort'], ['limit=0', 'limit'], ['limit=49', 'limit'], ['limit=2x', 'limit'],
]);

it('lists every active speciality with its department and how many doctors can be booked in it', function (): void {
    $department = Department::factory()->create(['name_en' => 'Medicine', 'name_bn' => 'মেডিসিন']);
    $heart = Speciality::factory()->create(['department_id' => $department->id, 'slug' => 'heart', 'name_en' => 'Heart', 'name_bn' => 'হৃদরোগ', 'sort' => 1]);
    $new = Speciality::factory()->create(['department_id' => $department->id, 'name_en' => 'New', 'sort' => 2]);
    Speciality::factory()->create(['department_id' => $department->id, 'is_active' => false]);
    $this->world->doctor([], null, $heart);
    $this->world->doctor(['status' => 'suspended', 'is_bookable' => false], null, $heart);
    $data = $this->getJson('/api/v1/specialities')->assertOk()->json('data');

    expect($data[0])->toBe(['id' => $heart->id, 'slug' => 'heart', 'name_en' => 'Heart', 'name_bn' => 'হৃদরোগ', 'is_gp' => false, 'department' => ['name_en' => 'Medicine', 'name_bn' => 'মেডিসিন'], 'doctor_count' => 1])
        ->and(array_column($data, 'doctor_count', 'id'))->toBe([$heart->id => 1, $new->id => 0]);
});

it('gives the kept specialities back as plain arrays', function (): void {
    config(['cache.default' => 'file']);
    Speciality::factory()->create();
    $list = app(ListPublicSpecialities::class)->handle();
    expect(unserialize(serialize($list)))->toBe($list);
});

describe('the photo', function (): void {
    beforeEach(function (): void {
        $this->doctor = $this->world->doctor();
        $this->store = function (string $bytes, ?string $name = null, string $mime = 'image/jpeg'): StoredFile {
            return app(FileStore::class)->storeGenerated(ObjectPath::doctorPhoto($this->doctor->id), $bytes, $mime, name: $name, createdBy: $this->doctor->user_id);
        };
        $this->photo = ($this->store)('the photo');
        DB::table('doctors')->where('id', $this->doctor->id)->update(['photo_file_id' => $this->photo->id]);
    });

    it('is on the card as an address of this server and is given to everybody for a day, with no cookie', function (): void {
        $small = ($this->store)('the small copy', $this->photo->id, 'image/webp');
        $card = $this->getJson('/api/v1/doctors')->json('data.0');
        expect([$card['photo_url'], $card['photo_small_url']])->toBe([url("/doctor-media/{$this->photo->id}"), url("/doctor-media/{$this->photo->id}/small")])
            ->and($this->world->directory()->find($this->doctor->id, 'en')->card->photoSmallUrl)->toBe("/doctor-media/{$this->photo->id}/small");

        foreach (['' => ['the photo', 'image/jpeg'], '/small' => ['the small copy', 'image/webp']] as $path => [$bytes, $mime]) {
            $answer = $this->get("/doctor-media/{$this->photo->id}{$path}")->assertOk()->assertHeader('Content-Type', $mime)->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('Cache-Control', 'max-age=86400, public')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
            expect($answer->streamedContent())->toBe($bytes)->and($answer->headers->getCookies())->toBe([]);
        }
        // The copy has no address of its own.
        $this->get("/doctor-media/{$small->id}")->assertNotFound();
        $this->get("/doctor-media/{$small->id}/small")->assertNotFound();
    });

    it('stands in for a small copy that is not there', function (): void {
        ($this->store)('of another photo', '0195b3c6-7f00-4000-8000-00000000dead', 'image/webp');
        expect($this->get("/doctor-media/{$this->photo->id}/small")->assertOk()->streamedContent())->toBe('the photo');
    });

    it('is a 404 as soon as a guest may not see the doctor or the photo is another one', function (Closure $change): void {
        ($this->store)('the small copy', $this->photo->id, 'image/webp');
        $change($this);
        $this->get("/doctor-media/{$this->photo->id}")->assertNotFound();
        $this->get("/doctor-media/{$this->photo->id}/small")->assertNotFound();
    })->with([
        'suspended' => [fn (object $t) => DB::table('doctors')->where('id', $t->doctor->id)->update(['is_bookable' => false, 'status' => 'suspended'])],
        'not bookable' => [fn (object $t) => DB::table('doctors')->where('id', $t->doctor->id)->update(['is_bookable' => false])],
        'it waits for a reviewer' => [fn (object $t) => DB::table('doctors')->where('id', $t->doctor->id)->update(['photo_file_id' => null, 'pending_photo_file_id' => $t->photo->id, 'pending_submitted_at' => '2027-01-14 00:00:00+00'])],
        'replaced' => [fn (object $t) => DB::table('doctors')->where('id', $t->doctor->id)->update(['photo_file_id' => ($t->store)('newer')->id])],
        'deleted' => [fn (object $t) => app(FileStore::class)->delete($t->photo, 'Gone')],
    ]);

    it('is never a way to another file: a document of a doctor, a text, an unknown id', function (): void {
        $paper = app(FileStore::class)->storeGenerated(ObjectPath::doctorCredential($this->doctor->id), 'paper', 'image/png');
        foreach ([$paper->id, 'photo.jpg', '0195b3c6-7f00-4000-8000-00000000dead'] as $id) {
            $this->get("/doctor-media/{$id}")->assertNotFound();
            $this->get("/doctor-media/{$id}/small")->assertNotFound();
        }
        // Even a document that a mistake put on the doctor's row stays closed: it is not in the public bucket.
        DB::table('doctors')->where('id', $this->doctor->id)->update(['photo_file_id' => $paper->id]);
        $this->get("/doctor-media/{$paper->id}")->assertNotFound();
        $this->get("/doctor-media/{$paper->id}/small")->assertNotFound();
    });
});
