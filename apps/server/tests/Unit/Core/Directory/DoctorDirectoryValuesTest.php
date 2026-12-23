<?php

declare(strict_types=1);

use App\Core\Directory\DirectoryOptions;
use App\Core\Directory\DoctorCard;
use App\Core\Directory\DoctorFee;
use App\Core\Directory\DoctorFilters;
use App\Core\Directory\DoctorPage;
use App\Core\Directory\DoctorProfile;
use App\Core\Directory\PublicDoctorDirectory;
use Carbon\CarbonImmutable;

/*
 * Shared base of WP-10 and WP-11 (plan-WP-10 decision 27 and "Interfaces with WP-11" item 5): the read contract of
 * public doctors and its six value objects. Two work packages build against these names; a renamed field here is a
 * broken page there, so the names are pinned.
 */

const DIRECTORY_VALUE_FIELDS = [
    DoctorFilters::class => ['q', 'speciality', 'language', 'sex', 'feeMinTaka', 'feeMaxTaka', 'availableFrom'],
    DoctorCard::class => ['id', 'name', 'title', 'photoUrl', 'photoSmallUrl', 'specialities', 'qualificationLine', 'bmdcNumber', 'languages', 'sex', 'feeFromTaka', 'nextFreeAt', 'isSample'],
    DoctorProfile::class => ['card', 'bio', 'qualifications', 'fees'],
    DoctorFee::class => ['speciality', 'kind', 'mode', 'taka'],
    DoctorPage::class => ['items', 'nextCursor', 'prevCursor'],
    DirectoryOptions::class => ['specialities', 'languages', 'sexes'],
];

/** A card with every field filled; $with replaces fields by name. */
function directoryCard(array $with = []): DoctorCard
{
    return new DoctorCard(...[
        'id' => '0195b3c6-7f00-7000-8000-000000000001',
        'name' => 'Rahima Akter',
        'title' => 'Dr.',
        'photoUrl' => '/media/doctors/0195b3c6/photo.webp',
        'photoSmallUrl' => '/media/doctors/0195b3c6/photo-160.webp',
        'specialities' => ['Medicine', 'Cardiology'],
        'qualificationLine' => 'MBBS, FCPS (Medicine)',
        'bmdcNumber' => 'SAMPLE-A-00001',
        'languages' => ['bn', 'en'],
        'sex' => 'female',
        'feeFromTaka' => 600,
        'nextFreeAt' => CarbonImmutable::parse('2027-01-15 09:30:00', 'UTC'),
        'isSample' => true,
        ...$with,
    ]);
}

it('keeps the six value objects read-only and final, with exactly the fields of the contract, in its order', function (string $class, array $fields): void {
    $reflection = new ReflectionClass($class);
    $public = array_map(fn (ReflectionProperty $property): string => $property->getName(), $reflection->getProperties(ReflectionProperty::IS_PUBLIC));
    $parameters = array_map(fn (ReflectionParameter $parameter): string => $parameter->getName(), $reflection->getConstructor()?->getParameters() ?? []);

    expect($reflection->isFinal())->toBeTrue()
        ->and($reflection->isReadOnly())->toBeTrue()
        ->and($parameters)->toBe($fields)
        ->and(collect($public)->sort()->values()->all())->toBe(collect($fields)->sort()->values()->all())
        ->and($reflection->getProperties(ReflectionProperty::IS_PRIVATE | ReflectionProperty::IS_PROTECTED))->toBe([]);
})->with(collect(DIRECTORY_VALUE_FIELDS)->map(fn (array $fields, string $class): array => [$class, $fields])->values()->all());

it('holds nothing a guest must never see: no phone, credential fact, status, history or document field anywhere', function (): void {
    $names = collect(DIRECTORY_VALUE_FIELDS)->flatten()->all();
    $forbidden = '/phone|mobile|contact|email|nid|credential|licen|expir|status|histor|document|file|address|birth|pending|note/i';

    expect(array_values(array_filter($names, fn (string $name): bool => preg_match($forbidden, $name) === 1)))->toBe([])
        ->and(array_keys(directoryCard()->toArray()))->toBe(array_values(array_diff(DIRECTORY_VALUE_FIELDS[DoctorCard::class], ['sex'])));
});

// plan-WP-10 T9 (P3): nothing prints a doctor's sex, and `other` beside a full name can put a doctor in danger.
it('keeps the sex of a doctor for the filter and never sends it, in a card or in a profile', function (string $sex): void {
    $card = directoryCard(['sex' => $sex]);
    $profile = new DoctorProfile($card, null, [], []);

    expect($card->sex)->toBe($sex);
    foreach ([$card->toArray(), $profile->toArray()] as $sent) {
        expect($sent)->not->toHaveKey('sex')
            ->and(in_array($sex, $sent, true))->toBeFalse('the value travels under another name');
    }
})->with(['female', 'male', 'other']);

it('has exactly the four reads of the contract, with their parameters; there is no featured()', function (): void {
    $methods = [];
    foreach ((new ReflectionClass(PublicDoctorDirectory::class))->getMethods() as $method) {
        $methods[$method->getName()] = implode(', ', array_map(
            fn (ReflectionParameter $parameter): string => $parameter->getType().' $'.$parameter->getName(),
            $method->getParameters(),
        )).': '.$method->getReturnType();
    }

    expect($methods)->toBe([
        'list' => DoctorFilters::class.' $filters, string $locale, ?string $cursor, int $limit: '.DoctorPage::class,
        'find' => 'string $idOrSlug, string $locale: ?'.DoctorProfile::class,
        'options' => 'string $locale: '.DirectoryOptions::class,
        'publicIds' => ': iterable',
    ])
        ->and(PublicDoctorDirectory::MIN_LIMIT)->toBe(1)
        ->and(PublicDoctorDirectory::MAX_LIMIT)->toBe(48);
});

it('writes in the doc block of the contract every rule both work packages build on', function (string $rule): void {
    // As one line: the stars and the line breaks of the comment are gone.
    $lines = preg_replace('/^\s*\*/m', ' ', (string) (new ReflectionClass(PublicDoctorDirectory::class))->getDocComment());
    $doc = preg_replace('/\s+/', ' ', (string) $lines);

    expect($doc)->toContain($rule);
})->with([
    'BR-03', 'null', 'never aborts', 'no slug', 'Soonest free time first, then name, then id', 'no free time come last', 'availableFrom',
    'FRESH on every request', 'never from a cached id list', 'nextCursor', 'prevCursor', '1 to 48', 'InvalidListQuery', 'first page',
    'never a 500', 'AS A LITERAL', '`%`, `_` and the escape character are escaped', 'ANY speciality', 'Never a query per row',
    'whole taka', 'lowest scheduled fee', 'UTC', 'never an invented time', 'isSample', 'contact phone', 'status history', 'document',
    'same-origin', '`female` and `male` only', '`other` is never offered',
]);

it('makes every filter optional: an empty filter set asks for the whole directory', function (): void {
    $filters = new DoctorFilters;

    foreach (DIRECTORY_VALUE_FIELDS[DoctorFilters::class] as $field) {
        expect($filters->{$field})->toBeNull();
    }
    expect($filters->isEmpty())->toBeTrue()
        ->and((new DoctorFilters(q: 'Rahim'))->isEmpty())->toBeFalse()
        ->and((new DoctorFilters(feeMinTaka: 0))->isEmpty())->toBeFalse()
        ->and((new DoctorFilters(availableFrom: CarbonImmutable::parse('2027-01-16', 'UTC')))->isEmpty())->toBeFalse();
});

it('carries times as UTC moments, whatever zone the caller used', function (): void {
    $dhaka = CarbonImmutable::parse('2027-01-16 00:00:00', 'Asia/Dhaka');
    $mutable = Carbon\Carbon::parse('2027-01-15 15:30:00', 'Asia/Dhaka');

    $filters = new DoctorFilters(availableFrom: $dhaka);
    $card = directoryCard(['nextFreeAt' => $mutable]);
    $mutable->addYear();

    expect($filters->availableFrom)->toBeInstanceOf(CarbonImmutable::class)
        ->and($filters->availableFrom?->format('Y-m-d H:i:s e'))->toBe('2027-01-15 18:00:00 UTC')
        ->and($card->nextFreeAt)->toBeInstanceOf(CarbonImmutable::class)
        ->and($card->nextFreeAt?->format('Y-m-d H:i:s e'))->toBe('2027-01-15 09:30:00 UTC', 'a later change of the caller\'s object must not reach the card')
        ->and($card->toArray()['nextFreeAt'])->toBe('2027-01-15T09:30:00Z')
        ->and(directoryCard(['nextFreeAt' => null])->nextFreeAt)->toBeNull()
        ->and(directoryCard(['nextFreeAt' => null])->toArray()['nextFreeAt'])->toBeNull();
});

it('keeps money as whole taka: an int everywhere, never below 0', function (): void {
    $type = fn (string $class, string $field): string => (string) (new ReflectionProperty($class, $field))->getType();

    expect($type(DoctorCard::class, 'feeFromTaka'))->toBe('?int')
        ->and($type(DoctorFee::class, 'taka'))->toBe('int')
        ->and($type(DoctorFilters::class, 'feeMinTaka'))->toBe('?int')
        ->and($type(DoctorFilters::class, 'feeMaxTaka'))->toBe('?int')
        ->and(directoryCard(['feeFromTaka' => null])->feeFromTaka)->toBeNull()
        ->and(directoryCard(['feeFromTaka' => 0])->feeFromTaka)->toBe(0)
        ->and(fn () => directoryCard(['feeFromTaka' => -1]))->toThrow(InvalidArgumentException::class, 'feeFromTaka')
        ->and(fn () => new DoctorFee('Medicine', 'new', 'video', -1))->toThrow(InvalidArgumentException::class, 'taka')
        ->and(fn () => new DoctorFilters(feeMinTaka: -1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new DoctorFilters(feeMaxTaka: -1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new DoctorFilters(feeMinTaka: 900, feeMaxTaka: 100))->toThrow(InvalidArgumentException::class, 'feeMinTaka')
        ->and((new DoctorFilters(feeMinTaka: 500, feeMaxTaka: 500))->feeMaxTaka)->toBe(500);
});

it('takes a photo address only as a path of this server, or null', function (?string $address, bool $accepted): void {
    foreach (['photoUrl', 'photoSmallUrl'] as $field) {
        if ($accepted) {
            expect(directoryCard([$field => $address])->{$field})->toBe($address);
        } else {
            expect(fn () => directoryCard([$field => $address]))->toThrow(InvalidArgumentException::class, 'same-origin');
        }
    }
})->with([
    'no photo' => [null, true],
    'a path' => ['/media/doctors/0195b3c6/photo-480.webp', true],
    'a path with a query' => ['/media/doctors/0195b3c6/photo.webp?v=3', true],
    'another site' => ['https://evil.example/photo.webp', false],
    'another site without a scheme' => ['//evil.example/photo.webp', false],
    'a backslash after the slash' => ['/\\evil.example/photo.webp', false],
    'a backslash inside' => ['/media\\..\\photo.webp', false],
    'a script' => ['javascript:alert(1)', false],
    'a data address' => ['data:image/png;base64,AAAA', false],
    'a relative path' => ['media/photo.webp', false],
    'an empty string' => ['', false],
    'a path with a space' => ['/media/a photo.webp', false],
    'a path with a line break' => ["/media/photo.webp\nSet-Cookie: x=1", false],
    'a path that ends in a line break' => ["/media/photo.webp\n", false],
]);

it('gives the card and the profile as page props under the names of the contract', function (): void {
    $card = directoryCard();
    $profile = new DoctorProfile(
        $card,
        bio: 'Sees adults with heart and blood pressure problems.',
        qualifications: [
            ['degree' => 'MBBS', 'institute' => 'Dhaka Medical College', 'year' => 2010],
            ['degree' => 'FCPS (Medicine)', 'institute' => null, 'year' => null],
        ],
        fees: [new DoctorFee('Medicine', 'new', 'video', 600), new DoctorFee('Cardiology', 'follow_up', 'audio', 400)],
    );

    expect($card->toArray())->toBe([
        'id' => '0195b3c6-7f00-7000-8000-000000000001',
        'name' => 'Rahima Akter',
        'title' => 'Dr.',
        'photoUrl' => '/media/doctors/0195b3c6/photo.webp',
        'photoSmallUrl' => '/media/doctors/0195b3c6/photo-160.webp',
        'specialities' => ['Medicine', 'Cardiology'],
        'qualificationLine' => 'MBBS, FCPS (Medicine)',
        'bmdcNumber' => 'SAMPLE-A-00001',
        'languages' => ['bn', 'en'],
        'feeFromTaka' => 600,
        'nextFreeAt' => '2027-01-15T09:30:00Z',
        'isSample' => true,
    ])
        ->and($profile->toArray())->toBe([
            ...$card->toArray(),
            'bio' => 'Sees adults with heart and blood pressure problems.',
            'qualifications' => [
                ['degree' => 'MBBS', 'institute' => 'Dhaka Medical College', 'year' => 2010],
                ['degree' => 'FCPS (Medicine)', 'institute' => null, 'year' => null],
            ],
            'fees' => [
                ['speciality' => 'Medicine', 'kind' => 'new', 'mode' => 'video', 'taka' => 600],
                ['speciality' => 'Cardiology', 'kind' => 'follow_up', 'mode' => 'audio', 'taka' => 400],
            ],
        ])
        ->and((new DoctorProfile($card, null, [], []))->toArray()['bio'])->toBeNull();
});

it('refuses a profile, a page or a set of options of another shape (a mistake in an adapter shows at once)', function (): void {
    $card = directoryCard();

    expect(fn () => new DoctorProfile($card, null, [['degree' => 'MBBS', 'institute' => null]], []))->toThrow(InvalidArgumentException::class, 'degree, institute, year')
        ->and(fn () => new DoctorProfile($card, null, [['degree' => 'MBBS', 'institute' => null, 'year' => 2010, 'document' => 'x']], []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new DoctorProfile($card, null, [], [['speciality' => 'Medicine', 'kind' => 'new', 'mode' => 'video', 'taka' => 600]]))->toThrow(InvalidArgumentException::class, 'DoctorFee')
        ->and(fn () => new DoctorPage([$card->toArray()], null, null))->toThrow(InvalidArgumentException::class, 'DoctorCard')
        ->and(fn () => new DoctorPage(array_fill(0, 49, $card), null, null))->toThrow(InvalidArgumentException::class, '48')
        ->and(fn () => new DoctorPage([$card], '', null))->toThrow(InvalidArgumentException::class, 'cursor')
        ->and(fn () => new DoctorPage([$card], null, ''))->toThrow(InvalidArgumentException::class, 'cursor')
        ->and((new DoctorPage(array_fill(0, 48, $card), 'next', 'prev'))->items)->toHaveCount(48)
        ->and(fn () => new DirectoryOptions([['slug' => 'cardiology']], [], []))->toThrow(InvalidArgumentException::class, 'slug, name')
        ->and(fn () => new DirectoryOptions([['name' => 'Cardiology', 'slug' => 'cardiology', 'doctors' => 4]], [], []))->toThrow(InvalidArgumentException::class);
});

it('has an empty page and empty options ready for a directory with no doctor', function (): void {
    $page = DoctorPage::empty();
    $options = DirectoryOptions::none();

    expect([$page->items, $page->nextCursor, $page->prevCursor])->toBe([[], null, null])
        ->and([$options->specialities, $options->languages, $options->sexes])->toBe([[], [], []]);
});
