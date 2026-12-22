<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Directory\DirectoryOptions;
use App\Core\Directory\DoctorCard;
use App\Core\Directory\DoctorFilters;
use App\Core\Directory\DoctorPage;
use App\Core\Directory\DoctorProfile;
use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Http\InvalidListQuery;
use App\Core\Time\TestClock;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * The contract test of App\Core\Directory\PublicDoctorDirectory (shared base of WP-10 and WP-11; plan-WP-10
 * decision 27): one reusable set that runs against any binding. Call it at the top level of a Pest file; its tests
 * become tests of that file.
 *
 *   // a binding that can hold doctors (the Doctors module's adapter, or the reference ArrayDoctorDirectory):
 *   DoctorDirectoryContract::run('the adapter', fn (): DoctorDirectoryWorld => new MyWorld);
 *
 *   // a binding that never holds a doctor (the empty default):
 *   DoctorDirectoryContract::runWithoutDoctors('the default', fn (): PublicDoctorDirectory => app(PublicDoctorDirectory::class));
 *
 * Where a rule needs doctors, the caller gives them through its DoctorDirectoryWorld; this file seeds none. The
 * clock is TestClock at NOW in every test of the set, and every free time the set asks for lies after it.
 *
 * Rules covered: who is public (BR-03), in the options too; the sexes on offer (`female` and `male` only); null for hidden and unknown, with no difference and no exception; the
 * order (soonest free time, then name, then id; no free time last); both cursors; a crafted cursor never raising
 * anything but InvalidListQuery; `q` with `%` and `_` as literals; the limit 1 to 48; no query per row.
 */
final class DoctorDirectoryContract
{
    public const string NOW = '2027-01-15 06:00:00';

    /** Values a visitor can put where a doctor id belongs. None is the id of a doctor. */
    private const array NOT_A_DOCTOR = [
        'an unknown id' => '0195b3c6-7f00-7000-8000-00000000dead',
        'a slug' => 'dr-rahim-uddin',
        'an empty string' => '',
        'a number' => '42',
        'an id cut short' => '0195b3c6-7f00-7000-8000',
        'an id with a tail' => '0195b3c6-7f00-7000-8000-00000000dead-x',
        'SQL in the value' => "' OR 1=1 --",
        'a wildcard' => '%',
        'a path' => '../../etc/passwd',
        'a null byte' => "0195b3c6-7f00-7000-8000-00000000dea\0",
        'bytes that are not UTF-8' => "\xff\xfe\xfd",
        'a very long value' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    ];

    /** The whole set: every rule, with the doctors of the caller's world. */
    public static function run(string $name, Closure $world): void
    {
        self::runWithoutDoctors($name, fn (): PublicDoctorDirectory => $world()->directory());
        self::runWithDoctors($name, $world);
    }

    /**
     * The rules that hold with no doctor at all: every binding passes them, the empty default too.
     *
     * @param  Closure(): PublicDoctorDirectory  $directory
     */
    public static function runWithoutDoctors(string $name, Closure $directory): void
    {
        it("[doctor contract: {$name}] answers null, and never an error, for a value that is not a public doctor's id", function (string $value) use ($directory): void {
            TestClock::install(DoctorDirectoryContract::NOW);

            foreach (['bn', 'en'] as $locale) {
                expect($directory()->find($value, $locale))->toBeNull();
            }
        })->with(self::NOT_A_DOCTOR);

        it("[doctor contract: {$name}] answers a crafted cursor with a first page or with InvalidListQuery, never anything else", function (string $cursor) use ($directory): void {
            TestClock::install(DoctorDirectoryContract::NOW);

            $outcome = DoctorDirectoryContract::listOutcome($directory(), new DoctorFilters, $cursor, 12);
            $first = DoctorDirectoryContract::listOutcome($directory(), new DoctorFilters, null, 12);

            expect($first)->toBeArray('the first page itself must not fail')
                ->and($outcome === InvalidListQuery::class || $outcome === $first)
                ->toBeTrue('a crafted cursor gave neither the first page nor InvalidListQuery: '.json_encode($outcome, JSON_PARTIAL_OUTPUT_ON_ERROR));
        })->with(self::craftedCursors());

        it("[doctor contract: {$name}] takes a limit of 1 to 48 and refuses any other as a mistake of the caller", function () use ($directory): void {
            TestClock::install(DoctorDirectoryContract::NOW);

            expect(PublicDoctorDirectory::MIN_LIMIT)->toBe(1)->and(PublicDoctorDirectory::MAX_LIMIT)->toBe(48);

            foreach ([1, 48] as $limit) {
                expect($directory()->list(new DoctorFilters, 'en', null, $limit))->toBeInstanceOf(DoctorPage::class);
            }
            foreach ([0, -1, 49, 1000, PHP_INT_MAX] as $limit) {
                expect(fn () => $directory()->list(new DoctorFilters, 'en', null, $limit))
                    ->toThrow(InvalidArgumentException::class);
            }
        });

        it("[doctor contract: {$name}] gives its four answers in the contract's own types, in both languages", function () use ($directory): void {
            TestClock::install(DoctorDirectoryContract::NOW);

            foreach (['bn', 'en'] as $locale) {
                $page = $directory()->list(new DoctorFilters, $locale, null, 12);
                $options = $directory()->options($locale);

                expect($page)->toBeInstanceOf(DoctorPage::class)
                    ->and($page->prevCursor)->toBeNull('the first page has no page before it')
                    ->and($options)->toBeInstanceOf(DirectoryOptions::class);
                foreach ($page->items as $item) {
                    expect($item)->toBeInstanceOf(DoctorCard::class);
                }
            }
            foreach ($directory()->publicIds() as $id) {
                expect($id)->toBeString()->not->toBe('');
            }
        });
    }

    /**
     * The rules that need doctors. The caller's world makes them.
     *
     * @param  Closure(): DoctorDirectoryWorld  $world
     */
    public static function runWithDoctors(string $name, Closure $world): void
    {
        it("[doctor contract: {$name}] shows only the doctors a guest may see: in the list, the id feed and by id (BR-03)", function () use ($world): void {
            TestClock::install(DoctorDirectoryContract::NOW);
            $world = $world();
            $public = [
                $world->publicDoctor('Aleya Khatun', DoctorDirectoryContract::at('+2 hours')),
                $world->publicDoctor('Bimal Roy', null),
            ];
            $hidden = $world->hiddenDoctors();
            $directory = $world->directory();

            expect($hidden)->not->toBeEmpty('the world must make at least one doctor a guest may not see');

            $listed = DoctorDirectoryContract::everyId($directory, new DoctorFilters, 48);
            $feed = DoctorDirectoryContract::feed($directory);

            expect($listed)->toBe($public)
                ->and(collect($feed)->sort()->values()->all())->toBe(collect($public)->sort()->values()->all());

            foreach ($public as $id) {
                $profile = $directory->find($id, 'en');
                expect($profile)->toBeInstanceOf(DoctorProfile::class)
                    ->and($profile?->card->id)->toBe($id);
            }
            foreach ($hidden as $why => $id) {
                expect($directory->find($id, 'en'))->toBeNull("find() must answer null for a doctor that is not public ({$why})")
                    ->and($directory->find($id, 'bn'))->toBeNull("find() must answer null for a doctor that is not public ({$why})")
                    ->and(in_array($id, $listed, true))->toBeFalse("the list shows a doctor that is not public ({$why})")
                    ->and(in_array($id, $feed, true))->toBeFalse("the id feed has a doctor that is not public ({$why})");
            }
        });

        it("[doctor contract: {$name}] offers nothing, lists nobody and feeds no id while every doctor is hidden", function () use ($world): void {
            TestClock::install(DoctorDirectoryContract::NOW);
            $world = $world();
            $world->hiddenDoctors();
            $directory = $world->directory();

            foreach (['bn', 'en'] as $locale) {
                $options = $directory->options($locale);
                expect([$options->specialities, $options->languages, $options->sexes])
                    ->toBe([[], [], []], 'the filters offer something only a hidden doctor has');
            }
            expect(DoctorDirectoryContract::everyId($directory, new DoctorFilters, 48))->toBe([])
                ->and(DoctorDirectoryContract::feed($directory))->toBe([]);
        });

        it("[doctor contract: {$name}] never offers `other` as a sex: that doctor stands in the plain list and by id, and no filter names it", function () use ($world): void {
            TestClock::install(DoctorDirectoryContract::NOW);
            $world = $world();
            $other = $world->publicDoctor('Aleya Khatun', DoctorDirectoryContract::at('+1 hour'), 'other');
            $directory = $world->directory();

            foreach (['bn', 'en'] as $locale) {
                expect($directory->options($locale)->sexes)->toBe([], 'the filter offers the sex of a doctor who is neither `female` nor `male`');
            }
            expect(DoctorDirectoryContract::everyId($directory, new DoctorFilters, 48))->toBe([$other])
                ->and($directory->find($other, 'en')?->card->id)->toBe($other)
                ->and(DoctorDirectoryContract::feed($directory))->toBe([$other]);
        });

        it("[doctor contract: {$name}] offers `female` and `male` when they are in use, and each finds only its own doctors", function () use ($world): void {
            TestClock::install(DoctorDirectoryContract::NOW);
            $world = $world();
            $other = $world->publicDoctor('Aleya Khatun', DoctorDirectoryContract::at('+1 hour'), 'other');
            $male = $world->publicDoctor('Bimal Roy', DoctorDirectoryContract::at('+2 hours'), 'male');
            $female = $world->publicDoctor('Chitra Das', DoctorDirectoryContract::at('+3 hours'), 'female');
            $directory = $world->directory();

            foreach (['bn', 'en'] as $locale) {
                expect(collect($directory->options($locale)->sexes)->sort()->values()->all())->toBe(['female', 'male']);
            }
            expect(DoctorDirectoryContract::everyId($directory, new DoctorFilters, 48))->toBe([$other, $male, $female])
                ->and(DoctorDirectoryContract::everyId($directory, new DoctorFilters(sex: 'female'), 48))->toBe([$female])
                ->and(DoctorDirectoryContract::everyId($directory, new DoctorFilters(sex: 'male'), 48))->toBe([$male]);
        });

        it("[doctor contract: {$name}] answers a hidden doctor exactly as it answers an unknown one: null, with no exception", function () use ($world): void {
            TestClock::install(DoctorDirectoryContract::NOW);
            $world = $world();
            $world->publicDoctor('Aleya Khatun', null);
            $directory = $world->directory();

            $unknown = DoctorDirectoryContract::findOutcome($directory, '0195b3c6-7f00-7000-8000-00000000dead');
            expect($unknown)->toBe('null');

            foreach ($world->hiddenDoctors() as $why => $id) {
                expect(DoctorDirectoryContract::findOutcome($directory, $id))->toBe($unknown, "a hidden doctor ({$why}) is answered differently from an unknown one");
            }
        });

        it("[doctor contract: {$name}] orders by the soonest free time, then the name, then the id, with no free time last", function () use ($world): void {
            TestClock::install(DoctorDirectoryContract::NOW);
            $world = $world();
            $soon = DoctorDirectoryContract::at('+1 hour');
            $later = DoctorDirectoryContract::at('+3 days');

            // Made in an order that is none of: the expected one, by name, by time.
            $noTimeDipa = $world->publicDoctor('Dipa Sen', null);
            $laterAleya = $world->publicDoctor('Aleya Khatun', $later);
            $soonChitra = $world->publicDoctor('Chitra Das', $soon);
            $twins = [$world->publicDoctor('Bimal Roy', $soon), $world->publicDoctor('Bimal Roy', $soon)];
            $noTimeTwins = [$world->publicDoctor('Aleya Khatun', null), $world->publicDoctor('Aleya Khatun', null)];
            sort($twins);
            sort($noTimeTwins);

            $page = $world->directory()->list(new DoctorFilters, 'en', null, 48);

            expect(array_map(fn (DoctorCard $card): string => $card->id, $page->items))
                ->toBe([...$twins, $soonChitra, $laterAleya, ...$noTimeTwins, $noTimeDipa]);

            $times = collect($page->items)->mapWithKeys(fn (DoctorCard $card): array => [$card->id => $card->nextFreeAt?->format('Y-m-d H:i:s P')]);
            expect($times[$soonChitra])->toBe($soon->format('Y-m-d H:i:s').' +00:00', 'nextFreeAt is the free time, in UTC')
                ->and($times[$laterAleya])->toBe($later->format('Y-m-d H:i:s').' +00:00')
                ->and($times[$noTimeDipa])->toBeNull('a doctor with no free time has nextFreeAt null, never an invented time');
        });

        it("[doctor contract: {$name}] pages by cursor in both directions and shows every doctor once", function () use ($world): void {
            TestClock::install(DoctorDirectoryContract::NOW);
            $world = $world();
            $expected = [
                $world->publicDoctor('Aleya Khatun', DoctorDirectoryContract::at('+1 hour')),
                $world->publicDoctor('Bimal Roy', DoctorDirectoryContract::at('+2 hours')),
                $world->publicDoctor('Chitra Das', DoctorDirectoryContract::at('+3 hours')),
                $world->publicDoctor('Dipa Sen', null),
                $world->publicDoctor('Emon Kabir', null),
            ];
            $directory = $world->directory();
            $ids = fn (DoctorPage $page): array => array_map(fn (DoctorCard $card): string => $card->id, $page->items);

            $first = $directory->list(new DoctorFilters, 'en', null, 2);
            expect($ids($first))->toBe([$expected[0], $expected[1]])
                ->and($first->prevCursor)->toBeNull('the first page has no page before it')
                ->and($first->nextCursor)->toBeString();

            $second = $directory->list(new DoctorFilters, 'en', $first->nextCursor, 2);
            expect($ids($second))->toBe([$expected[2], $expected[3]])
                ->and($second->prevCursor)->toBeString()
                ->and($second->nextCursor)->toBeString();

            $third = $directory->list(new DoctorFilters, 'en', $second->nextCursor, 2);
            expect($ids($third))->toBe([$expected[4]])
                ->and($third->nextCursor)->toBeNull('the last page has no page after it')
                ->and($third->prevCursor)->toBeString();

            // And back again: the same pages.
            $back = $directory->list(new DoctorFilters, 'en', $third->prevCursor, 2);
            expect($ids($back))->toBe($ids($second));

            $backToFirst = $directory->list(new DoctorFilters, 'en', $back->prevCursor, 2);
            expect($ids($backToFirst))->toBe($ids($first))
                ->and($backToFirst->prevCursor)->toBeNull();

            // A walk to the end meets every doctor once, in the order of one large page.
            expect(DoctorDirectoryContract::everyId($directory, new DoctorFilters, 2))->toBe($expected)
                ->and(DoctorDirectoryContract::everyId($directory, new DoctorFilters, 1))->toBe($expected)
                ->and(DoctorDirectoryContract::everyId($directory, new DoctorFilters, 48))->toBe($expected);

            // The page is full and nothing follows: no cursor is offered to an empty page.
            $all = $directory->list(new DoctorFilters, 'en', null, 5);
            expect($ids($all))->toBe($expected)->and($all->nextCursor)->toBeNull();
        });

        it("[doctor contract: {$name}] answers a crafted cursor with the true first page or with InvalidListQuery, with doctors in the list", function (string $cursor) use ($world): void {
            TestClock::install(DoctorDirectoryContract::NOW);
            $world = $world();
            $world->publicDoctor('Aleya Khatun', DoctorDirectoryContract::at('+1 hour'));
            $world->publicDoctor('Bimal Roy', DoctorDirectoryContract::at('+2 hours'));
            $world->publicDoctor('Chitra Das', null);
            $directory = $world->directory();

            $first = DoctorDirectoryContract::listOutcome($directory, new DoctorFilters, null, 2);
            $outcome = DoctorDirectoryContract::listOutcome($directory, new DoctorFilters, $cursor, 2);

            expect($first)->toBeArray()
                ->and($outcome === InvalidListQuery::class || $outcome === $first)
                ->toBeTrue('a crafted cursor gave neither the first page nor InvalidListQuery: '.json_encode($outcome, JSON_PARTIAL_OUTPUT_ON_ERROR));
        })->with(self::craftedCursors());

        it("[doctor contract: {$name}] reads % and _ in the name search as plain characters, never as wildcards", function () use ($world): void {
            TestClock::install(DoctorDirectoryContract::NOW);
            $world = $world();
            $percent = $world->publicDoctor('Rahim 100% Uddin', null);
            $world->publicDoctor('Rahim 100x Uddin', null);
            $underscore = $world->publicDoctor('Karim_Ali', null);
            $world->publicDoctor('KarimXAli', null);
            $directory = $world->directory();
            $found = fn (string $q): array => DoctorDirectoryContract::everyId($directory, new DoctorFilters(q: $q), 48);

            expect($found('0%'))->toBe([$percent], '"0%" must match only the name that holds a percent sign')
                ->and($found('m_'))->toBe([$underscore], '"m_" must match only the name that holds an underscore')
                ->and($found('%%'))->toBe([], 'no name holds two percent signs')
                ->and($found('__'))->toBe([], 'no name holds two underscores')
                ->and($found('m\\'))->toBe([], 'no name holds a backslash, and the escape character must not break the search')
                ->and($found('\\%'))->toBe([])
                ->and($found('Rahim 100'))->toHaveCount(2, 'a plain word still finds its names');
        });

        it("[doctor contract: {$name}] runs no query per row: a page of 12 costs no more queries than a page of 2", function () use ($world): void {
            TestClock::install(DoctorDirectoryContract::NOW);
            $world = $world();
            foreach (['Aleya', 'Bimal', 'Chitra', 'Dipa', 'Emon', 'Farida', 'Gopal', 'Hasina', 'Imran', 'Jahanara', 'Kamal', 'Laila'] as $index => $given) {
                $world->publicDoctor($given.' Rahman', $index % 3 === 0 ? null : DoctorDirectoryContract::at('+'.($index + 1).' hours'));
            }
            $directory = $world->directory();
            $queries = function (int $limit) use ($directory): int {
                DB::flushQueryLog();
                DB::enableQueryLog();
                $page = $directory->list(new DoctorFilters, 'en', null, $limit);
                $count = count(DB::getQueryLog());
                DB::disableQueryLog();
                DB::flushQueryLog();

                expect($page->items)->toHaveCount($limit);

                return $count;
            };

            $small = $queries(2);
            $large = $queries(12);

            expect($large)->toBeLessThanOrEqual($small, "a page of 12 ran {$large} queries, a page of 2 ran {$small}: something is queried once per row");
        });
    }

    /** A free time the set asks for: NOW plus the offset, as a UTC moment. */
    public static function at(string $offset): CarbonImmutable
    {
        return CarbonImmutable::parse(self::NOW, 'UTC')->modify($offset);
    }

    /**
     * The ids of the whole list, walked page by page with nextCursor (at most 60 pages, so a cursor that loops
     * fails the test instead of hanging it).
     *
     * @return list<string>
     */
    public static function everyId(PublicDoctorDirectory $directory, DoctorFilters $filters, int $limit): array
    {
        $ids = [];
        $cursor = null;
        for ($pages = 0; $pages < 60; $pages++) {
            $page = $directory->list($filters, 'en', $cursor, $limit);
            foreach ($page->items as $card) {
                $ids[] = $card->id;
            }
            if ($page->nextCursor === null) {
                return $ids;
            }
            $cursor = $page->nextCursor;
        }

        throw new InvalidArgumentException('DoctorDirectoryContract: the list did not end after 60 pages; nextCursor loops.');
    }

    /** @return list<string> */
    public static function feed(PublicDoctorDirectory $directory): array
    {
        $ids = [];
        foreach ($directory->publicIds() as $id) {
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * What list() did: the page as plain values, or the class name of what it threw.
     *
     * @return array{ids: list<string>, next: bool, prev: bool}|class-string<Throwable>
     */
    public static function listOutcome(PublicDoctorDirectory $directory, DoctorFilters $filters, ?string $cursor, int $limit): array|string
    {
        try {
            $page = $directory->list($filters, 'en', $cursor, $limit);
        } catch (Throwable $thrown) {
            return $thrown::class;
        }

        return [
            'ids' => array_map(fn (DoctorCard $card): string => $card->id, $page->items),
            'next' => $page->nextCursor !== null,
            'prev' => $page->prevCursor !== null,
        ];
    }

    /** What find() did: "null", "profile", or the class name of what it threw. */
    public static function findOutcome(PublicDoctorDirectory $directory, string $id): string
    {
        try {
            return $directory->find($id, 'en') === null ? 'null' : 'profile';
        } catch (Throwable $thrown) {
            return $thrown::class;
        }
    }

    /**
     * Cursors a visitor can type: not ours, cut short, of another shape, or hostile.
     *
     * @return array<string, array{string}>
     */
    private static function craftedCursors(): array
    {
        $encode = fn (mixed $value): string => rtrim(strtr(base64_encode((string) json_encode($value)), '+/', '-_'), '=');

        return [
            'an empty string' => [''],
            'one letter' => ['x'],
            'not base64' => ['!!!***!!!'],
            'wildcards' => ['%_%'],
            'SQL' => ["' OR 1=1 --"],
            'a null byte' => ["abc\0def"],
            'bytes that are not UTF-8' => ["\xff\xfe\xfd"],
            'base64 of plain text' => [$encode('hello')],
            'base64 of an empty list' => [$encode([])],
            'base64 of a number' => [$encode(42)],
            'a key of the wrong types' => [$encode([['an array'], 12, null, 'sideways'])],
            'a key with a time that is not a time' => [$encode(['not-a-time', 'Aleya Khatun', '0195b3c6-7f00-7000-8000-00000000dead', 'next'])],
            'a key with an id that is not an id' => [$encode(['2027-01-15T07:00:00Z', 'Aleya Khatun', "'; DROP TABLE doctors; --", 'next'])],
            'a key with a name of 5000 letters' => [$encode([null, str_repeat('a', 5000), '0195b3c6-7f00-7000-8000-00000000dead', 'next'])],
            'a key with a direction nobody offers' => [$encode([null, 'Aleya Khatun', '0195b3c6-7f00-7000-8000-00000000dead', 'sideways'])],
            'a laravel cursor of another list' => [$encode(['id' => '0195b3c6-7f00-7000-8000-00000000dead', '_pointsToNextItems' => true])],
            'a value of 20000 letters' => [str_repeat('A', 20000)],
        ];
    }
}
