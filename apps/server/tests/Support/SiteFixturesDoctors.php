<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Directory\DirectoryOptions;
use App\Core\Directory\DoctorCard;
use App\Core\Directory\DoctorFee;
use App\Core\Directory\DoctorFilters;
use App\Core\Directory\DoctorPage;
use App\Core\Directory\DoctorProfile;
use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Http\InvalidListQuery;
use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;

/**
 * The doctors behind the public doctor pages (plan-WP-10 round 2, group B): ArrayDoctorDirectory with what these tests
 * need more of. It notes every call as the page made it, gives a speciality its slug as the doctors module does
 * ("Heart Care" is `heart-care`), and with $refusesCursors it answers a cursor it cannot read with InvalidListQuery, the
 * second of the two answers the contract allows.
 *
 *   $doctors = SiteFixturesDoctors::bind();
 *   $doctors->has('Rahima Khatun', ['sex' => 'female']);
 *   $this->get('/bn/doctors?q=rahima');
 *   $doctors->calls;   // [['options', 'bn'], ['list', DoctorFilters, 'bn', null, 12]]
 */
final class SiteFixturesDoctors implements PublicDoctorDirectory
{
    /** @var list<list<mixed>> every call: the method and what it was given */
    public array $calls = [];

    public bool $refusesCursors = false;

    /** @var array<string, array<string, string>> id => what the doctors module knows of a doctor and the contract does not carry */
    public array $private = [];

    /** @var array<string, string> slug => name, of every speciality given to a doctor */
    private array $specialities = [];

    private int $made = 0;

    private function __construct(private readonly ArrayDoctorDirectory $doctors) {}

    /** A directory with no doctor in it, bound for the pages. */
    public static function bind(): self
    {
        $directory = new self(new ArrayDoctorDirectory(app(Clock::class)));
        app()->instance(PublicDoctorDirectory::class, $directory);

        return $directory;
    }

    /**
     * Adds a doctor and gives the id. Each is free one hour after the one before, so the order made is the order shown.
     *
     * @param  array<string, mixed>  $over  a field of DoctorCard or DoctorProfile => its value
     */
    public function has(string $name, array $over = [], bool $public = true): string
    {
        $number = ++$this->made;
        $field = fn (string $key, mixed $default): mixed => array_key_exists($key, $over) ? $over[$key] : $default;
        $profile = new DoctorProfile(
            new DoctorCard(
                id: $field('id', SiteFixtures::doctorId($number)),
                name: $name,
                title: $field('title', 'Dr.'),
                photoUrl: $field('photoUrl', null),
                photoSmallUrl: $field('photoSmallUrl', null),
                specialities: $field('specialities', ['Medicine']),
                qualificationLine: $field('qualificationLine', 'MBBS'),
                bmdcNumber: $field('bmdcNumber', sprintf('SAMPLE-%04d', $number)),
                languages: $field('languages', ['bn']),
                sex: $field('sex', 'female'),
                feeFromTaka: $field('feeFromTaka', 500),
                nextFreeAt: $field('nextFreeAt', app(Clock::class)->now()->addHours($number)),
                isSample: $field('isSample', true),
            ),
            bio: $field('bio', null),
            qualifications: $field('qualifications', []),
            fees: $field('fees', [new DoctorFee('Medicine', 'scheduled', 'video', 500)]),
        );
        foreach ($profile->card->specialities as $speciality) {
            $this->specialities[self::slug($speciality)] = $speciality;
        }
        $this->doctors->add($profile, $public);

        return $profile->card->id;
    }

    public function list(DoctorFilters $filters, string $locale, ?string $cursor, int $limit): DoctorPage
    {
        $this->calls[] = ['list', $filters, $locale, $cursor, $limit];
        if ($this->refusesCursors && $cursor !== null) {
            throw InvalidListQuery::field('cursor', 'This cursor is not one of this list.');
        }

        // The array directory finds a speciality by its name.
        $speciality = $filters->speciality === null ? null : ($this->specialities[$filters->speciality] ?? '-');

        return $this->doctors->list(new DoctorFilters($filters->q, $speciality, $filters->language, $filters->sex,
            $filters->feeMinTaka, $filters->feeMaxTaka, $filters->availableFrom), $locale, $cursor, $limit);
    }

    /** Reads an id as the database does: the case of its letters does not count. */
    public function find(string $idOrSlug, string $locale): ?DoctorProfile
    {
        $this->calls[] = ['find', $idOrSlug, $locale];

        return $this->doctors->find(strtolower($idOrSlug), $locale);
    }

    public function options(string $locale): DirectoryOptions
    {
        $this->calls[] = ['options', $locale];
        $options = $this->doctors->options($locale);

        return new DirectoryOptions(
            array_map(fn (array $speciality): array => ['slug' => self::slug($speciality['name']), 'name' => $speciality['name']], $options->specialities),
            $options->languages,
            $options->sexes,
        );
    }

    /** @return iterable<string> */
    public function publicIds(): iterable
    {
        return $this->doctors->publicIds();
    }

    /** The filters of the last list() call. */
    public function asked(): DoctorFilters
    {
        $lists = array_values(array_filter($this->calls, fn (array $call): bool => $call[0] === 'list'));

        return $lists[count($lists) - 1][1];
    }

    /** @return list<string> the methods called, in order */
    public function called(): array
    {
        return array_column($this->calls, 0);
    }

    /**
     * The props of a page that answers 200, without the shared ones.
     *
     * @return array<string, mixed>
     */
    public static function props(TestResponse $answer): array
    {
        $props = SiteFixtures::page($answer->assertOk())['props'];

        return array_diff_key($props, array_flip(['errors', 'brand', 'prefs', 'auth', 'sampleMode']));
    }

    /**
     * The names on a list page, in order.
     *
     * @param  array<string, mixed>  $props
     * @return list<string>
     */
    public static function names(array $props): array
    {
        return array_map(fn (array $item): string => $item['doctor']['name'], $props['doctors']);
    }

    /**
     * The parameters a refused address was sent on with: the answer is a 302 to the bare doctor list of the public
     * address, and brings nothing else along.
     *
     * @return array<array-key, mixed>
     */
    public static function sentOnWith(TestResponse $answer, string $locale = 'bn'): array
    {
        $answer->assertStatus(302);
        [$list, $query] = [...explode('?', (string) $answer->headers->get('Location'), 2), ''];
        expect($list)->toBe(SiteFixtures::PUBLIC_URL."/{$locale}/doctors")
            ->and($answer->headers->getCookies())->toBe([]);
        parse_str($query, $parameters);

        return $parameters;
    }

    /** The start of a Dhaka day as a UTC moment, written out here so that the page's own reckoning is held against it. */
    public static function dhakaMidnight(string $day): CarbonImmutable
    {
        return CarbonImmutable::parse("{$day} 00:00:00+06:00")->utc();
    }

    private static function slug(string $name): string
    {
        return str_replace(' ', '-', strtolower($name));
    }
}
