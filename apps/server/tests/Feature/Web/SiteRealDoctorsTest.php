<?php

declare(strict_types=1);

use App\Core\Directory\PublicDoctorDirectory;
use App\Models\User;
use App\Modules\Doctors\Models\DoctorQualification;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Support\DirectoryCursor;
use App\Modules\Doctors\Support\DoctorDirectoryAdapter;
use Illuminate\Support\Facades\DB;
use Tests\Support\DatabaseDoctorWorld;
use Tests\Support\FeeFixtures;
use Tests\Support\PagesContract;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesDoctors;
use Tests\Support\SiteFixturesSeo;

/*
 * The public doctor pages over the doctors of the database (plan-WP-10 T6, the part of the second branch): the binding of
 * the build, real rows, no directory in memory. SiteDoctorsTest and SiteDoctorInputTest hold the pages against a fake; here
 * the two halves meet.
 */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
    $this->world = new DatabaseDoctorWorld;
    $this->heart = Speciality::factory()->create(['slug' => 'heart', 'name_en' => 'Heart', 'name_bn' => 'হৃদরোগ']);
});

/** @return array<string, mixed> */
function realDoctorsPage(string $address): array
{
    return SiteFixturesDoctors::props(test()->get($address));
}

/** @return list<string> */
function realDoctorsNames(string $address): array
{
    return SiteFixturesDoctors::names(realDoctorsPage($address));
}

/** A Bangla name of exactly this many signs, the longest an application takes being 120. */
function realDoctorsLongName(int $signs): string
{
    return mb_substr(str_repeat('মোছাম্মৎ জান্নাতুল ফেরদৌস ', 6), 0, $signs - 1).'ক';
}

it('reads the doctors of the module, not an empty or a planted directory', function (): void {
    expect(app(PublicDoctorDirectory::class))->toBeInstanceOf(DoctorDirectoryAdapter::class);
});

it('shows a doctor of the database in the list and on the profile, in the language of the address', function (string $locale, string $speciality, string $bio): void {
    $doctor = $this->world->doctor(['full_name' => 'Aleya Khatun', 'title' => 'Dr.', 'bmdc_number' => 'SAMPLE-1', 'languages' => ['bn'], 'sex' => 'female', 'bio_en' => 'English words', 'bio_bn' => 'বাংলা কথা'], null, $this->heart);
    DoctorQualification::factory()->create(['doctor_id' => $doctor->id, 'degree' => 'MBBS', 'institute' => 'DMC', 'year' => 2010, 'sort' => 1]);
    DatabaseDoctorWorld::free($doctor, '2027-01-16 03:00');
    FeeFixtures::price($this->heart->id, 500);
    $card = [
        'id' => $doctor->id, 'name' => 'Aleya Khatun', 'title' => 'Dr.', 'photoUrl' => null, 'photoSmallUrl' => null,
        'specialities' => [$speciality], 'qualificationLine' => 'MBBS', 'bmdcNumber' => 'SAMPLE-1', 'languages' => ['bn'],
        'feeFromTaka' => 500, 'nextFreeAt' => '2027-01-16T03:00:00Z', 'isSample' => true,
    ];
    $contract = new PagesContract(['types/site-pages.d.ts', 'kit/display/doctor-card.tsx', 'types/ui-kit.ts']);

    $list = realDoctorsPage("/{$locale}/doctors");
    $profile = realDoctorsPage($list['doctors'][0]['href']);

    expect($list['doctors'])->toBe([['doctor' => $card, 'href' => "/{$locale}/doctors/{$doctor->id}"]])
        ->and($list['options'])->toBe(['specialities' => [['slug' => 'heart', 'name' => $speciality]], 'languages' => ['bn'], 'sexes' => ['female']])
        ->and($contract->mismatches('SiteDoctorsPageProps', $list))->toBe([])
        ->and($profile['doctor'])->toBe([...$card, 'bio' => $bio,
            'qualifications' => [['degree' => 'MBBS', 'institute' => 'DMC', 'year' => 2010]],
            'fees' => [['speciality' => $speciality, 'kind' => 'scheduled', 'mode' => 'video', 'taka' => 500]]])
        ->and($contract->mismatches('SiteDoctorPageProps', $profile))->toBe([]);
})->with([['bn', 'হৃদরোগ', 'বাংলা কথা'], ['en', 'Heart', 'English words']]);

it('has nothing on any page that a guest may not know of a doctor (T6)', function (): void {
    $login = User::factory()->kind('doctor')->withPhone('+8801799000333')->sample();
    $doctor = $this->world->doctor(['user_id' => $login, 'full_name' => 'Aleya Khatun', 'sex' => 'female', 'contact_phone' => '+8801799000111',
        'pending_bio_en' => 'MARK-PENDING-EN', 'pending_bio_bn' => 'MARK-PENDING-BN', 'pending_submitted_at' => '2027-01-14 00:00:00+00'], $this->clock->now()->addHour(), $this->heart);
    $hiddenIds = $this->world->hiddenDoctors();
    DB::table('doctors')->whereIn('id', array_values($hiddenIds))->update(['contact_phone' => '+8801799000222', 'bio_en' => 'MARK-HIDDEN-BIO']);
    $doctor->refresh();
    $email = (string) DB::table('users')->where('id', $doctor->user_id)->value('email');
    $marks = ['799000111', '799000222', '799000333', 'MARK-', 'Hidden Doctor', $doctor->user_id, $email, '2027-01-14', ...array_values($hiddenIds)];
    // The marks are really there to be found.
    expect($doctor->contact_phone)->toBe('+8801799000111')->and($doctor->pending_bio_en)->toBe('MARK-PENDING-EN')->and($email)->not->toBe('');

    SiteFixturesSeo::open();
    foreach (['/bn', '/en', '/bn/doctors', '/en/doctors', '/en/doctors?q=aleya', '/en/doctors?q=hidden', '/en/doctors?filter[speciality]=heart', "/bn/doctors/{$doctor->id}", "/en/doctors/{$doctor->id}", '/sitemap.xml'] as $address) {
        $body = (string) $this->get($address)->assertOk()->getContent();
        if (! str_contains($address, 'hidden')) {
            expect(str_contains($body, $doctor->id))->toBeTrue("the doctor is not on {$address}");
        }
        foreach ($marks as $mark) {
            expect(str_contains($body, $mark))->toBeFalse("{$mark} stands on {$address}");
        }
    }
});

it('answers every doctor a guest may not see with the common 404, and lists none of them', function (): void {
    $unknown = SiteFixtures::withoutUrl($this->get('/bn/doctors/0195b3c6-7f00-4000-8000-00000000dead')->assertNotFound());

    foreach ($this->world->hiddenDoctors() as $why => $id) {
        expect(SiteFixtures::withoutUrl($this->get("/bn/doctors/{$id}")->assertNotFound()))->toBe($unknown, $why);
    }
    $list = realDoctorsPage('/bn/doctors');
    expect($list['doctors'])->toBe([])
        ->and($list['options'])->toBe(['specialities' => [], 'languages' => [], 'sexes' => []])
        ->and(realDoctorsPage('/bn')['doctors'])->toBe([]);
});

it('names in the sitemap the doctors a guest may see, each with an address that opens, and no other', function (): void {
    $seen = [$this->world->publicDoctor('Aleya', null), $this->world->publicDoctor('Bimal', null)];
    $this->world->hiddenDoctors();
    SiteFixturesSeo::open();

    $doctors = array_values(array_filter(array_keys(SiteFixturesSeo::sitemap($this->get('/sitemap.xml')->assertOk())), fn (string $address): bool => preg_match('~/doctors/.~', $address) === 1));

    expect($doctors)->toEqualCanonicalizing(array_merge(...array_map(fn (string $id): array => [SiteFixtures::PUBLIC_URL."/bn/doctors/{$id}", SiteFixtures::PUBLIC_URL."/en/doctors/{$id}"], $seen)));
    foreach ($doctors as $address) {
        expect(realDoctorsPage(substr($address, strlen(SiteFixtures::PUBLIC_URL)))['seo']['canonical'])->toBe($address);
    }
});

it('finds a doctor by each filter of the form and by a part of the name, taken as it is', function (string $query, array $names): void {
    $aleya = $this->world->doctor(['full_name' => 'Aleya 100%', 'sex' => 'female', 'languages' => ['bn', 'en']], null, $this->heart);
    DatabaseDoctorWorld::free($aleya, '2027-01-16 03:00');
    FeeFixtures::price($this->heart->id, 900);
    $bimal = $this->world->doctor(['full_name' => 'বিমল রায়', 'sex' => 'male', 'languages' => ['bn']]);
    DatabaseDoctorWorld::free($bimal, '2027-01-18 03:00');
    FeeFixtures::price(FeeFixtures::primary($bimal), 300);

    expect(realDoctorsNames("/bn/doctors?{$query}"))->toBe($names);
})->with([
    'no filter: the soonest first' => ['', ['Aleya 100%', 'বিমল রায়']],
    'a part of the name' => ['q=ale', ['Aleya 100%']],
    'a Bangla name' => ['q='.rawurlencode('বিমল'), ['বিমল রায়']],
    'a percent sign is a percent sign' => ['q=0%25', ['Aleya 100%']],
    'an underscore is no wildcard' => ['q=a_e', []],
    'the speciality' => ['filter[speciality]=heart', ['Aleya 100%']],
    'the language' => ['filter[language]=en', ['Aleya 100%']],
    'the sex' => ['filter[sex]=male', ['বিমল রায়']],
    'the fee' => ['filter[fee_min]=300&filter[fee_max]=899', ['বিমল রায়']],
    'the first free day' => ['filter[available_from]=2027-01-17', ['বিমল রায়']],
    'two of them that no doctor has together' => ['filter[speciality]=heart&filter[sex]=male', []],
]);

it('leads through every page and back, whatever the names, each doctor once', function (int $signs): void {
    SiteFixtures::setting('site.doctors_per_page', 2);
    $long = realDoctorsLongName($signs);
    expect(mb_strlen($long))->toBe($signs);
    // The long name is the last card of page 1 and the first of page 2: "next" and "previous" both carry one.
    $order = ['Aleya', $long, realDoctorsLongName($signs - 1), 'Dipa', 'Esha'];
    foreach ($order as $hour => $name) {
        $this->world->publicDoctor($name, $this->clock->now()->addHours($hour + 1));
    }

    [$walk, $back, $cursor] = [[], [], null];
    do {
        $page = realDoctorsPage('/bn/doctors'.($cursor === null ? '' : "?cursor={$cursor}"));
        array_push($walk, ...SiteFixturesDoctors::names($page));
    } while (($cursor = $page['nextCursor']) !== null && count($walk) < 10);
    while (($cursor = $page['previousCursor']) !== null && count($back) < 10) {
        $page = realDoctorsPage("/bn/doctors?cursor={$cursor}");
        array_unshift($back, ...SiteFixturesDoctors::names($page));
    }

    expect($walk)->toBe($order)->and($back)->toBe(array_slice($order, 0, 4));
})->with(['short names' => 10, 'past 512 signs of cursor' => 60, 'the longest there can be' => 120]);

it('takes from the address every cursor the directory can give out, and none that is longer', function (): void {
    $most = PublicDoctorDirectory::MAX_CURSOR;
    $worst = new DirectoryCursor('free', '2027-01-15 08:00:00.123456', str_repeat('𞤀', 120), '0195b3c6-7f00-4000-8000-00000000abcd', true);

    expect(strlen($worst->encode()))->toBeLessThanOrEqual($most)
        ->and(DirectoryCursor::decode($worst->encode(), 'free'))->toEqual($worst);

    $fake = SiteFixturesDoctors::bind();
    $this->get('/bn/doctors?cursor='.str_repeat('a', $most))->assertOk();
    expect($fake->calls[1][3])->toBe(str_repeat('a', $most))
        ->and(SiteFixturesDoctors::sentOnWith($this->get('/bn/doctors?cursor='.str_repeat('a', $most + 1))))->toBe([]);
});
