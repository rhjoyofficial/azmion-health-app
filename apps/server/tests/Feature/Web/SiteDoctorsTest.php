<?php

declare(strict_types=1);

use App\Core\Directory\DoctorFee;
use App\Core\Directory\DoctorFilters;
use App\Core\Directory\EmptyDoctorDirectory;
use App\Core\Directory\PublicDoctorDirectory;
use Illuminate\Support\Facades\Route;
use Tests\Support\PagesContract;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesDoctors;

/*
 * The doctor list and the public profile of one doctor (WB-04, WB-05; plan-WP-10 decisions 27 to 30 and 35, lead decisions
 * T6, T7 and G8), against a directory kept in memory. What an address may ask for is SiteDoctorInputTest.
 */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
    $this->doctors = SiteFixturesDoctors::bind();
});

function siteDoctorsContract(): PagesContract
{
    return new PagesContract(['types/site-pages.d.ts', 'kit/display/doctor-card.tsx', 'types/ui-kit.ts']);
}

/** The website is open to search engines. */
function siteDoctorsOpen(): void
{
    SiteFixtures::setting('system.sample_mode', false);
    SiteFixtures::setting('site.indexing_enabled', true);
}

/** The reads of a page view that are not the settings or the brand, which come from their caches in production. */
function siteDoctorsReads(string $address): array
{
    $queries = SiteFixtures::queries(fn () => test()->get($address)->assertOk());

    return array_values(array_filter($queries, fn (string $sql): bool => preg_match('/\b(cms_\w+|files|consent_\w+|doctor\w*|specialities|slots)\b/', $sql) === 1));
}

it('shows the doctors of the contract in its order, each with the address of the profile', function (): void {
    $first = $this->doctors->has('Rahima Khatun', ['specialities' => ['Heart Care', 'Medicine'], 'languages' => ['bn', 'en'], 'photoSmallUrl' => '/doctor-media/a/small', 'photoUrl' => '/doctor-media/a']);
    $second = $this->doctors->has('Anis Rahman', ['sex' => 'male', 'title' => null, 'qualificationLine' => null, 'feeFromTaka' => null, 'nextFreeAt' => null, 'isSample' => false, 'bmdcNumber' => 'A-12345']);

    $props = SiteFixturesDoctors::props($this->get('/bn/doctors'));

    expect($props['doctors'])->toBe([
        ['doctor' => [
            'id' => $first, 'name' => 'Rahima Khatun', 'title' => 'Dr.', 'photoUrl' => '/doctor-media/a', 'photoSmallUrl' => '/doctor-media/a/small',
            'specialities' => ['Heart Care', 'Medicine'], 'qualificationLine' => 'MBBS', 'bmdcNumber' => 'SAMPLE-0001', 'languages' => ['bn', 'en'],
            'feeFromTaka' => 500, 'nextFreeAt' => '2027-01-15T07:00:00Z', 'isSample' => true,
        ], 'href' => "/bn/doctors/{$first}"],
        ['doctor' => [
            'id' => $second, 'name' => 'Anis Rahman', 'title' => null, 'photoUrl' => null, 'photoSmallUrl' => null,
            'specialities' => ['Medicine'], 'qualificationLine' => null, 'bmdcNumber' => 'A-12345', 'languages' => ['bn'],
            'feeFromTaka' => null, 'nextFreeAt' => null, 'isSample' => false,
        ], 'href' => "/bn/doctors/{$second}"],
    ])
        ->and($props['listHref'])->toBe('/bn/doctors')
        ->and($props['filters'])->toBe(['q' => null, 'speciality' => null, 'language' => null, 'sex' => null, 'feeMinTaka' => null, 'feeMaxTaka' => null, 'availableFrom' => null])
        ->and($props['options'])->toBe([
            'specialities' => [['slug' => 'heart-care', 'name' => 'Heart Care'], ['slug' => 'medicine', 'name' => 'Medicine']],
            'languages' => ['bn', 'en'], 'sexes' => ['female', 'male'],
        ])
        ->and($props['availableDays'])->toBe(['first' => '2027-01-15', 'last' => '2027-02-14'])
        ->and([$props['previousCursor'], $props['nextCursor']])->toBe([null, null])
        ->and(siteDoctorsContract()->mismatches('SiteDoctorsPageProps', $props))->toBe([]);
});

it('asks the contract once for the options and once for the page, in the language of the address', function (string $locale): void {
    $this->doctors->has('Rahima Khatun');

    $props = SiteFixturesDoctors::props($this->get("/{$locale}/doctors"));

    expect($this->doctors->calls)->toEqual([['options', $locale], ['list', new DoctorFilters, $locale, null, 12]])
        ->and($props['listHref'])->toBe("/{$locale}/doctors")
        ->and($props['doctors'][0]['href'])->toStartWith("/{$locale}/doctors/");
})->with(['bn', 'en']);

it('puts as many doctors on a page as the setting says, fewer for a visitor who saves data', function (int $perPage, int $lowData, bool $saves, int $expected): void {
    SiteFixtures::setting('site.doctors_per_page', $perPage);
    SiteFixtures::setting('low_data.page_size', $lowData);
    if ($saves) {
        $this->withUnencryptedCookie('dorodi_low_data', '1');
    }

    $this->get('/bn/doctors')->assertOk();

    expect($this->doctors->calls[1])->toEqual(['list', new DoctorFilters, 'bn', null, $expected]);
})->with([
    'the setting' => [7, 5, false, 7],
    'low data, smaller' => [7, 5, true, 5],
    'low data, larger' => [7, 20, true, 7],
    'the largest page of the contract' => [48, 50, true, 48],
]);

it('leads through the pages with the two cursors of the contract', function (): void {
    SiteFixtures::setting('site.doctors_per_page', 4);
    foreach (range(1, 9) as $number) {
        $this->doctors->has("Doctor {$number}");
    }
    $open = fn (?string $cursor): array => SiteFixturesDoctors::props($this->get('/bn/doctors'.($cursor === null ? '' : "?cursor={$cursor}")));

    $first = $open(null);
    $second = $open($first['nextCursor']);
    $third = $open($second['nextCursor']);
    $back = $open($third['previousCursor']);

    expect(SiteFixturesDoctors::names($first))->toBe(['Doctor 1', 'Doctor 2', 'Doctor 3', 'Doctor 4'])
        ->and($first['previousCursor'])->toBeNull()
        ->and(SiteFixturesDoctors::names($second))->toBe(['Doctor 5', 'Doctor 6', 'Doctor 7', 'Doctor 8'])
        ->and(SiteFixturesDoctors::names($third))->toBe(['Doctor 9'])
        ->and($third['nextCursor'])->toBeNull()
        ->and(SiteFixturesDoctors::names($back))->toBe(SiteFixturesDoctors::names($second));
});

it('stands empty without a filter while no doctor is public: the list is being prepared', function (): void {
    app()->bind(PublicDoctorDirectory::class, EmptyDoctorDirectory::class);

    $props = SiteFixturesDoctors::props($this->get('/en/doctors'));

    expect($props['doctors'])->toBe([])
        ->and(array_filter($props['filters']))->toBe([])
        ->and($props['options'])->toBe(['specialities' => [], 'languages' => [], 'sexes' => []])
        ->and([$props['previousCursor'], $props['nextCursor']])->toBe([null, null]);
});

it('has its own title and one address, whatever it was opened with', function (string $query, string $robots): void {
    siteDoctorsOpen();
    $this->doctors->has('Rahima Khatun');

    $props = SiteFixturesDoctors::props($this->get("/en/doctors{$query}"));

    expect($props['seo'])->toMatchArray([
        'title' => 'Find a doctor',
        'description' => __('site.doctors.intro', locale: 'en'),
        'canonical' => SiteFixtures::PUBLIC_URL.'/en/doctors',
        'robots' => $robots,
        'alternates' => [['locale' => 'bn', 'href' => SiteFixtures::PUBLIC_URL.'/bn/doctors'], ['locale' => 'en', 'href' => SiteFixtures::PUBLIC_URL.'/en/doctors']],
        'ogImage' => SiteFixtures::PUBLIC_URL.'/brand/og-default.png',
        'structuredData' => null,
    ])->and($props['site']['languageHrefs'])->toBe(['bn' => '/bn/doctors', 'en' => '/en/doctors']);
})->with([
    'the bare list' => ['', 'index, follow'],
    'a search' => ['?q=rahima', 'noindex, follow'],
    'a filter' => ['?filter[sex]=female', 'noindex, follow'],
    'an empty form' => ['?q=', 'noindex, follow'],
    'a parameter nobody knows' => ['?utm_source=x', 'noindex, follow'],
]);

it('shows the whole public profile and where to book', function (): void {
    $id = $this->doctors->has('Rahima Khatun', [
        'specialities' => ['Heart Care', 'Medicine'], 'bio' => 'Sees families since 2011.',
        'qualifications' => [['degree' => 'MBBS', 'institute' => 'Dhaka Medical College', 'year' => 2010], ['degree' => 'FCPS', 'institute' => null, 'year' => null]],
        'fees' => [new DoctorFee('Heart Care', 'scheduled', 'video', 800), new DoctorFee('Heart Care', 'follow_up', 'audio', 400)],
    ]);

    $props = SiteFixturesDoctors::props($this->get("/bn/doctors/{$id}"));

    expect($props['doctor'])->toBe([
        'id' => $id, 'name' => 'Rahima Khatun', 'title' => 'Dr.', 'photoUrl' => null, 'photoSmallUrl' => null,
        'specialities' => ['Heart Care', 'Medicine'], 'qualificationLine' => 'MBBS', 'bmdcNumber' => 'SAMPLE-0001', 'languages' => ['bn'],
        'feeFromTaka' => 500, 'nextFreeAt' => '2027-01-15T07:00:00Z', 'isSample' => true,
        'bio' => 'Sees families since 2011.',
        'qualifications' => [['degree' => 'MBBS', 'institute' => 'Dhaka Medical College', 'year' => 2010], ['degree' => 'FCPS', 'institute' => null, 'year' => null]],
        'fees' => [
            ['speciality' => 'Heart Care', 'kind' => 'scheduled', 'mode' => 'video', 'taka' => 800],
            ['speciality' => 'Heart Care', 'kind' => 'follow_up', 'mode' => 'audio', 'taka' => 400],
        ],
    ])
        ->and($props['bookHref'])->toBe('/app')
        ->and($this->doctors->calls)->toBe([['find', $id, 'bn']])
        // Exactly the keys of the page type: no rating, no review, no slot, no count (lead decision G8).
        ->and(siteDoctorsContract()->mismatches('SiteDoctorPageProps', $props))->toBe([]);
});

it('leads to the booking of this doctor once that page exists', function (): void {
    $id = $this->doctors->has('Rahima Khatun');
    Route::get('app/book/{doctor}', fn (): string => '')->name('app.book.doctor');
    Route::getRoutes()->refreshNameLookups();

    expect(SiteFixturesDoctors::props($this->get('/bn/doctors/'.strtoupper($id)))['bookHref'])->toBe("/app/book/{$id}");
});

it('gives a profile one address, made from the id of the doctor', function (string $query): void {
    siteDoctorsOpen();
    $id = $this->doctors->has('Rahima Khatun');

    $props = SiteFixturesDoctors::props($this->get('/en/doctors/'.strtoupper($id).$query));

    expect($props['seo'])->toMatchArray([
        'canonical' => SiteFixtures::PUBLIC_URL."/en/doctors/{$id}",
        'robots' => 'index, follow',
        'alternates' => [['locale' => 'bn', 'href' => SiteFixtures::PUBLIC_URL."/bn/doctors/{$id}"], ['locale' => 'en', 'href' => SiteFixtures::PUBLIC_URL."/en/doctors/{$id}"]],
    ])->and($props['site']['languageHrefs'])->toBe(['bn' => "/bn/doctors/{$id}", 'en' => "/en/doctors/{$id}"]);
})->with(['bare' => '', 'with a parameter nobody knows' => '?fbclid=marker']);

it('answers a hidden doctor, an unknown one and a word that is no id with one and the same page', function (): void {
    $shown = $this->doctors->has('Rahima Khatun');
    $hidden = $this->doctors->has('Hidden Doctor', public: false);
    $answer = fn (string $id): string => SiteFixtures::withoutUrl($this->get("/bn/doctors/{$id}")->assertNotFound());

    $this->get("/bn/doctors/{$shown}")->assertOk();
    $common = SiteFixtures::withoutUrl($this->get('/bn/no-such-page')->assertNotFound());

    expect($answer($hidden))->toBe($common)
        ->and($answer('0193b6f2-7c1a-7000-8000-00000000ffff'))->toBe($common)
        ->and($answer('rahima-khatun'))->toBe($common);
});

it('carries the sample mark of a sample doctor to the card and the profile, with the number as given', function (): void {
    $sample = $this->doctors->has('Sample Doctor');
    $real = $this->doctors->has('Real Doctor', ['isSample' => false, 'bmdcNumber' => 'A-12345']);

    $list = array_column(SiteFixturesDoctors::props($this->get('/bn/doctors'))['doctors'], 'doctor');
    $profile = fn (string $id): array => SiteFixturesDoctors::props($this->get("/bn/doctors/{$id}"))['doctor'];

    expect(array_column($list, 'isSample', 'bmdcNumber'))->toBe(['SAMPLE-0001' => true, 'A-12345' => false])
        ->and([$profile($sample)['isSample'], $profile($sample)['bmdcNumber']])->toBe([true, 'SAMPLE-0001'])
        ->and([$profile($real)['isSample'], $profile($real)['bmdcNumber']])->toBe([false, 'A-12345']);
});

it('says the sex of a doctor nowhere, and never offers "other"', function (): void {
    $id = $this->doctors->has('Rahima Khatun', ['sex' => 'other']);
    $this->doctors->has('Anis Rahman', ['sex' => 'male']);

    $list = $this->get('/bn/doctors');
    $profile = $this->get("/bn/doctors/{$id}");
    $props = SiteFixturesDoctors::props($list);

    expect(SiteFixturesDoctors::names($props))->toBe(['Rahima Khatun', 'Anis Rahman'])
        ->and($props['options']['sexes'])->toBe(['male'])
        ->and($props['doctors'][0]['doctor'])->not->toHaveKey('sex')
        ->and(SiteFixturesDoctors::props($profile)['doctor'])->not->toHaveKey('sex')
        ->and($list->getContent().$profile->getContent())->not->toMatch('/\bother\b/');
});

it('keeps the bio, the number, the fees, the photo and the free time of a doctor out of the head', function (): void {
    siteDoctorsOpen();
    $id = $this->doctors->has('Rahima Khatun', [
        'specialities' => ['Heart Care', 'Second Field'], 'bio' => 'MARK-BIO', 'bmdcNumber' => 'MARK-NUMBER', 'qualificationLine' => 'MARK-DEGREE',
        'photoUrl' => '/doctor-media/MARK-PHOTO', 'photoSmallUrl' => '/doctor-media/MARK-SMALL', 'feeFromTaka' => 987651, 'nextFreeAt' => $this->clock->now()->setDate(2027, 2, 3),
        'fees' => [new DoctorFee('Heart Care', 'scheduled', 'video', 987652)],
    ]);

    foreach (['/en/doctors', "/en/doctors/{$id}"] as $address) {
        $answer = $this->get($address)->assertOk();
        $props = SiteFixturesDoctors::props($answer);
        $head = (string) preg_replace('#<script\b(?![^>]*ld\+json).*?</script>#s', '', explode('</head>', (string) $answer->getContent())[0]);

        // A real plant: the page itself has all of it.
        expect(json_encode($props))->toContain('MARK-NUMBER')->toContain('987651')->toContain('2027-02-03');
        foreach ([(string) json_encode($props['seo'], JSON_UNESCAPED_SLASHES), $head] as $text) {
            expect($text)->toContain($address)->not->toContain('MARK')->not->toContain('98765')->not->toContain('2027')->not->toContain('Second Field');
        }
        expect($props['seo']['structuredData'])->toBeNull()
            ->and($props['seo']['ogImage'])->toBe(SiteFixtures::PUBLIC_URL.'/brand/og-default.png');
    }
    expect($props['seo']['title'])->toBe('Dr. Rahima Khatun, Heart Care');
});

it('names a doctor without a title or a speciality in the head as far as it is known', function (array $over, string $title): void {
    $id = $this->doctors->has('Rahima Khatun', $over);

    $seo = SiteFixturesDoctors::props($this->get("/en/doctors/{$id}"))['seo'];

    expect($seo['title'])->toBe($title)->and($seo['description'])->toStartWith($title);
})->with([
    'no title' => [['title' => null], 'Rahima Khatun, Medicine'],
    'no speciality' => [['specialities' => []], 'Dr. Rahima Khatun'],
    'the name alone' => [['title' => ' ', 'specialities' => []], 'Rahima Khatun'],
]);

it('has nothing on any page that the contract does not carry', function (): void {
    $shown = $this->doctors->has('Rahima Khatun', ['bio' => 'Public words.']);
    $hidden = $this->doctors->has('Mark Hiddenname', ['bio' => 'MARK-HIDDEN-BIO', 'specialities' => ['Hidden Field'], 'languages' => ['ar']], public: false);
    $this->doctors->private = [$shown => ['contact_phone' => '01799000111', 'pending_bio' => 'MARK-PENDING'], $hidden => ['contact_phone' => '01799000222', 'pending_bio' => 'MARK-PENDING-2']];
    $marks = ['Hiddenname', $hidden, 'Hidden Field', ...array_merge(...array_map(array_values(...), array_values($this->doctors->private)))];

    foreach (['/bn/doctors', '/bn/doctors?q=rahima', '/bn/doctors?filter[speciality]=hidden-field', '/en/doctors?filter[sex]=female', "/bn/doctors/{$shown}", "/en/doctors/{$shown}"] as $address) {
        $body = (string) $this->get($address)->assertOk()->getContent();
        foreach ($marks as $mark) {
            expect(str_contains($body, $mark))->toBeFalse("{$mark} on {$address}");
        }
        expect($body)->not->toContain('MARK-HIDDEN');
    }
    expect((string) $this->get("/bn/doctors/{$hidden}")->assertNotFound()->getContent())->not->toContain('Hiddenname')->not->toContain('MARK');
});

it('reads the menu and nothing else beside the contract, however many doctors there are', function (): void {
    foreach (range(1, 12) as $number) {
        $id = $this->doctors->has("Doctor {$number}");
    }

    expect(siteDoctorsReads('/bn/doctors'))->toHaveCount(3)
        ->and($this->doctors->called())->toBe(['options', 'list'])
        ->and(siteDoctorsReads("/bn/doctors/{$id}"))->toHaveCount(3)
        ->and($this->doctors->called())->toBe(['options', 'list', 'find']);
});
