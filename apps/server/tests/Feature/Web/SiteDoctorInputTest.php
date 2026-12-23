<?php

declare(strict_types=1);

use App\Core\Directory\DoctorFilters;
use Illuminate\Testing\TestResponse;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesDoctors;

/*
 * Everything the address of the doctor list may hold (plan-WP-10 decisions 8, 28 and 40, lead decisions T2 and T7): each
 * parameter accepted, refused with the one redirect, or ignored. The contract never sees a value this page did not check.
 * Today is 15 January 2027 in Dhaka.
 */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
    $this->doctors = SiteFixturesDoctors::bind();
    $this->doctors->has('Rahima Khatun', ['specialities' => ['Heart Care'], 'languages' => ['bn', 'en'], 'feeFromTaka' => 800]);
    $this->doctors->has('Anis Rahman', ['sex' => 'male', 'feeFromTaka' => 500, 'nextFreeAt' => null]);
    $this->doctors->has('Third Person', ['sex' => 'other', 'feeFromTaka' => null, 'nextFreeAt' => null]);
});

/** Asks the list with these parameters, as a full load or as an in-page visit. */
function siteDoctorAsk(array|string $query, bool $inPage = false): TestResponse
{
    return test()->withHeaders($inPage ? SiteFixtures::visit() : [])->get('/bn/doctors?'.(is_array($query) ? http_build_query($query) : $query));
}

it('hands a good value to the contract, and to the form', function (array $query, DoctorFilters $asked, array $shown, array $names): void {
    $props = SiteFixturesDoctors::props(siteDoctorAsk($query));
    $none = ['q' => null, 'speciality' => null, 'language' => null, 'sex' => null, 'feeMinTaka' => null, 'feeMaxTaka' => null, 'availableFrom' => null];

    expect($this->doctors->asked())->toEqual($asked)
        ->and($props['filters'])->toBe([...$none, ...$shown])
        ->and(SiteFixturesDoctors::names($props))->toBe($names);
})->with([
    'a name' => fn () => [['q' => 'rahima'], new DoctorFilters(q: 'rahima'), ['q' => 'rahima'], ['Rahima Khatun']],
    'a name with spaces around it' => fn () => [['q' => '  rahima '], new DoctorFilters(q: 'rahima'), ['q' => 'rahima'], ['Rahima Khatun']],
    'the shortest name' => fn () => [['q' => 'ra'], new DoctorFilters(q: 'ra'), ['q' => 'ra'], ['Rahima Khatun', 'Anis Rahman']],
    'the longest name, 60 Bangla letters' => fn () => [['q' => str_repeat('ক', 60)], new DoctorFilters(q: str_repeat('ক', 60)), ['q' => str_repeat('ক', 60)], []],
    'a Bangla name with a joiner inside' => fn () => [['q' => "র\u{200D}্যাব"], new DoctorFilters(q: "র\u{200D}্যাব"), ['q' => "র\u{200D}্যাব"], []],
    'the signs of a pattern, as text' => fn () => [['q' => '%_\\'], new DoctorFilters(q: '%_\\'), ['q' => '%_\\'], []],
    'a speciality' => fn () => [['filter' => ['speciality' => 'heart-care']], new DoctorFilters(speciality: 'heart-care'), ['speciality' => 'heart-care'], ['Rahima Khatun']],
    'a speciality no doctor has' => fn () => [['filter' => ['speciality' => str_repeat('a', 80)]], new DoctorFilters(speciality: str_repeat('a', 80)), ['speciality' => str_repeat('a', 80)], []],
    'a language' => fn () => [['filter' => ['language' => 'en']], new DoctorFilters(language: 'en'), ['language' => 'en'], ['Rahima Khatun']],
    'a sex' => fn () => [['filter' => ['sex' => 'male']], new DoctorFilters(sex: 'male'), ['sex' => 'male'], ['Anis Rahman']],
    'the lowest fee' => fn () => [['filter' => ['fee_min' => '0']], new DoctorFilters(feeMinTaka: 0), ['feeMinTaka' => 0], ['Rahima Khatun', 'Anis Rahman']],
    'the highest fee' => fn () => [['filter' => ['fee_max' => '1000000']], new DoctorFilters(feeMaxTaka: 1000000), ['feeMaxTaka' => 1000000], ['Rahima Khatun', 'Anis Rahman']],
    'one fee, both ends' => fn () => [['filter' => ['fee_min' => '500', 'fee_max' => '500']], new DoctorFilters(feeMinTaka: 500, feeMaxTaka: 500), ['feeMinTaka' => 500, 'feeMaxTaka' => 500], ['Anis Rahman']],
    'from today' => fn () => [['filter' => ['available_from' => '2027-01-15']], new DoctorFilters(availableFrom: SiteFixturesDoctors::dhakaMidnight('2027-01-15')), ['availableFrom' => '2027-01-15'], ['Rahima Khatun']],
    'from the last day' => fn () => [['filter' => ['available_from' => '2027-02-14']], new DoctorFilters(availableFrom: SiteFixturesDoctors::dhakaMidnight('2027-02-14')), ['availableFrom' => '2027-02-14'], []],
    'all together' => fn () => [
        ['q' => 'khatun', 'filter' => ['speciality' => 'heart-care', 'language' => 'bn', 'sex' => 'female', 'fee_min' => '100', 'fee_max' => '900', 'available_from' => '2027-01-15']],
        new DoctorFilters('khatun', 'heart-care', 'bn', 'female', 100, 900, SiteFixturesDoctors::dhakaMidnight('2027-01-15')),
        ['q' => 'khatun', 'speciality' => 'heart-care', 'language' => 'bn', 'sex' => 'female', 'feeMinTaka' => 100, 'feeMaxTaka' => 900, 'availableFrom' => '2027-01-15'],
        ['Rahima Khatun'],
    ],
]);

it('takes an empty field for one that was not asked, as a sent form has them', function (): void {
    $props = SiteFixturesDoctors::props(siteDoctorAsk('q=&filter[speciality]=&filter[language]=&filter[sex]=&filter[fee_min]=&filter[fee_max]=&filter[available_from]=&cursor='));

    expect($this->doctors->asked())->toEqual(new DoctorFilters)
        ->and(array_filter($props['filters'], fn (mixed $value): bool => $value !== null))->toBe([])
        ->and($props['doctors'])->toHaveCount(3);
});

dataset('refused doctor filters', [
    'one letter' => ['q=k', 'q'],
    '61 letters' => ['q='.str_repeat('a', 61), 'q'],
    'a control character' => ['q=ra%07hima', 'q'],
    'a zero byte' => ['q=ra%00hima', 'q'],
    'a line break' => ['q=ra%0Ahima', 'q'],
    'bytes that are no text' => ['q=ra%C3%28hima', 'q'],
    'a list as the name' => ['q[]=rahima', 'q'],
    'a map as the name' => ['q[x][y]=rahima', 'q'],
    'a speciality in capitals' => ['filter[speciality]=Heart-Care', 'speciality'],
    'a speciality with a space' => ['filter[speciality]=heart%20care', 'speciality'],
    'a speciality with a hanging hyphen' => ['filter[speciality]=heart-', 'speciality'],
    'a speciality of 81 letters' => ['filter[speciality]='.str_repeat('a', 81), 'speciality'],
    'a list of specialities' => ['filter[speciality][]=heart-care', 'speciality'],
    'a language nobody speaks' => ['filter[language]=fr', 'language'],
    'a list of languages' => ['filter[language][]=en', 'language'],
    'a sex that is not offered, with such a doctor in the list' => ['filter[sex]=other', 'sex'],
    'an unknown sex' => ['filter[sex]=x', 'sex'],
    'a list of sexes' => ['filter[sex][]=female', 'sex'],
    'a fee below 0' => ['filter[fee_min]=-1', 'fee_min'],
    'a fee above the top' => ['filter[fee_max]=1000001', 'fee_max'],
    'a fee too large for a number' => ['filter[fee_max]=99999999999999999999999', 'fee_max'],
    'a broken fee' => ['filter[fee_min]=5.5', 'fee_min'],
    'a fee with a sign' => ['filter[fee_min]=%2B5', 'fee_min'],
    'a fee as a power' => ['filter[fee_min]=1e3', 'fee_min'],
    'a fee in Bangla digits' => ['filter[fee_min]=%E0%A7%AB%E0%A7%A6%E0%A7%A6', 'fee_min'],
    'a list of fees' => ['filter[fee_max][]=5', 'fee_max'],
    'yesterday' => ['filter[available_from]=2027-01-14', 'available_from'],
    'a day past the last' => ['filter[available_from]=2027-02-15', 'available_from'],
    'a day that does not exist' => ['filter[available_from]=2027-01-32', 'available_from'],
    'a day in the order of Bangladesh' => ['filter[available_from]=20/01/2027', 'available_from'],
    'a word for a day' => ['filter[available_from]=tomorrow', 'available_from'],
    'a list of days' => ['filter[available_from][]=2027-01-20', 'available_from'],
]);

it('sends a bad value on to the list without it, keeping what passed', function (string $bad, string $name, bool $inPage): void {
    $good = ['q' => 'rahima', 'filter' => ['speciality' => 'heart-care', 'language' => 'bn', 'sex' => 'female', 'fee_min' => '100', 'fee_max' => '900', 'available_from' => '2027-01-20']];
    if ($name === 'q') {
        unset($good['q']);
    } else {
        unset($good['filter'][$name]);
    }

    $kept = SiteFixturesDoctors::sentOnWith(siteDoctorAsk(http_build_query($good)."&{$bad}", $inPage));

    expect($kept)->toBe($good)
        // The contract was never asked with it.
        ->and($this->doctors->called())->not->toContain('list')
        // The next step is a page: the redirect never comes back to itself.
        ->and(siteDoctorAsk($kept, $inPage)->getStatusCode())->toBe(200);
})->with('refused doctor filters')->with(['a full load' => false, 'an in-page visit' => true]);

it('sends a bad value alone on to the bare list', function (string $bad): void {
    expect(SiteFixturesDoctors::sentOnWith(siteDoctorAsk($bad)))->toBe([]);
})->with([
    'the name' => 'q=k', 'a filter' => 'filter[sex]=other', 'a word for all filters' => 'filter=x', 'an unreadable cursor' => 'cursor=a.b',
    'everything at once' => 'q[]=x&filter=y&cursor[]=z',
]);

it('drops both fees when the lowest is above the highest', function (): void {
    expect(SiteFixturesDoctors::sentOnWith(siteDoctorAsk('q=rahima&filter[fee_min]=900&filter[fee_max]=100')))->toBe(['q' => 'rahima']);
});

it('offers no language and no sex while there is no doctor to have one', function (string $query): void {
    SiteFixturesDoctors::bind();

    expect(SiteFixturesDoctors::sentOnWith(siteDoctorAsk($query)))->toBe([]);
})->with(['filter[language]=bn', 'filter[sex]=female']);

it('counts the days of Dhaka, as many as the setting says', function (): void {
    // 01:00 of the 16th in Dhaka, still the 15th in UTC.
    $this->clock->set('2027-01-15 19:00:00');
    SiteFixtures::setting('booking.max_days_ahead', 3);

    expect(SiteFixturesDoctors::props(siteDoctorAsk('filter[available_from]=2027-01-16'))['availableDays'])->toBe(['first' => '2027-01-16', 'last' => '2027-01-19'])
        ->and(SiteFixturesDoctors::props(siteDoctorAsk('filter[available_from]=2027-01-19'))['filters']['availableFrom'])->toBe('2027-01-19')
        ->and(SiteFixturesDoctors::sentOnWith(siteDoctorAsk('filter[available_from]=2027-01-15')))->toBe([])
        ->and(SiteFixturesDoctors::sentOnWith(siteDoctorAsk('filter[available_from]=2027-01-20')))->toBe([]);
});

it('gives a readable cursor to the contract as it is', function (): void {
    $cursor = str_repeat('aZ09-_', 85).'ab';

    siteDoctorAsk(['q' => 'rahima', 'cursor' => $cursor])->assertOk();

    expect(strlen($cursor))->toBe(512)
        ->and($this->doctors->calls[1])->toEqual(['list', new DoctorFilters(q: 'rahima'), 'bn', $cursor, 12]);
});

it('sends a cursor that no page gave out on to the first page of the same search', function (string $cursor, bool $inPage): void {
    $this->doctors->refusesCursors = true;

    $kept = SiteFixturesDoctors::sentOnWith(siteDoctorAsk("q=rahima&filter[sex]=female&{$cursor}", $inPage));

    expect($kept)->toBe(['q' => 'rahima', 'filter' => ['sex' => 'female']])
        ->and(siteDoctorAsk($kept, $inPage)->getStatusCode())->toBe(200);
})->with([
    'one the contract refuses' => 'cursor=abc',
    'one with parts of the wrong type' => 'cursor='.rtrim(strtr(base64_encode('[0,[],{"a":1},null,"next"]'), '+/', '-_'), '='),
    'other letters' => 'cursor=a%2Bb%3D',
    'too long' => 'cursor='.str_repeat('a', 513),
    'a list' => 'cursor[]=abc',
])->with(['a full load' => false, 'an in-page visit' => true]);

it('starts again on the first page when a filter was refused: the cursor belongs to another list', function (): void {
    expect(SiteFixturesDoctors::sentOnWith(siteDoctorAsk('q=rahima&filter[sex]=other&cursor=abc')))->toBe(['q' => 'rahima']);
});

it('ignores every parameter it does not know: the page is the page without it', function (string $unknown): void {
    $bare = SiteFixtures::withoutUrl($this->get('/bn/doctors')->assertOk());

    expect(SiteFixtures::withoutUrl(siteDoctorAsk($unknown)->assertOk()))->toBe($bare);
})->with([
    'utm_source=marker', 'sort=fee&limit=9999&page=2', 'filter[mode]=video&filter[status]=hidden', 'filter[]=female', 'sex=male',
    'Q=rahima', 'x=%C3%28', 'locale=en&doctor=1',
]);

it('reads the address only, never a body sent along', function (): void {
    $answer = $this->call('GET', '/bn/doctors', server: ['CONTENT_TYPE' => 'application/json'], content: '{"q":"rahima","filter":{"sex":"other"},"cursor":"a.b"}');

    expect(SiteFixturesDoctors::props($answer)['filters']['q'])->toBeNull()
        ->and($this->doctors->asked())->toEqual(new DoctorFilters);
});

it('repeats the search text in the form and in no link, head or header', function (): void {
    $text = '"><script>alert(1)</script>';

    $answer = siteDoctorAsk(['q' => $text]);
    $props = SiteFixturesDoctors::props($answer);
    $head = explode('</head>', (string) $answer->getContent())[0];

    expect($props['filters']['q'])->toBe($text)
        ->and((string) json_encode([...$props, 'filters' => null]))->not->toContain('alert')
        ->and($head)->not->toContain('alert')
        ->and((string) $answer->getContent())->not->toContain('<script>alert')
        ->and((string) $answer->headers)->not->toContain('alert');
});

it('builds the redirect from its own address alone, and repeats nothing that was refused', function (bool $inPage): void {
    $answer = $this->withHeaders([...($inPage ? SiteFixtures::visit() : []), 'Referer' => 'https://evil.example/x'])
        ->get('http://evil.example/bn/doctors?filter[sex]=marker&utm_source=marker&q=rahima');

    expect(SiteFixturesDoctors::sentOnWith($answer))->toBe(['q' => 'rahima'])
        ->and($answer->headers.$answer->getContent())->not->toContain('evil')->not->toContain('marker');
})->with(['a full load' => false, 'an in-page visit' => true]);

it('keeps the language of the address in the redirect', function (): void {
    expect(SiteFixturesDoctors::sentOnWith($this->get('/en/doctors?q=k'), 'en'))->toBe([]);
});
