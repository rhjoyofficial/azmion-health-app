<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Directory\DirectoryOptions;
use App\Core\Directory\DoctorCard;
use App\Core\Directory\DoctorFilters;
use App\Core\Directory\DoctorPage;
use App\Core\Directory\DoctorProfile;
use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use JsonException;

/**
 * A PublicDoctorDirectory kept in memory, for tests only: the reference that proves DoctorDirectoryContract can be
 * passed, and a ready fake for page tests (bind it, add() the doctors a test needs). It keeps every rule of the
 * contract: only public doctors, the order, both cursors, a crafted or stale cursor = the first page, `q` as a literal.
 *
 *   $directory = new ArrayDoctorDirectory(app(Clock::class));
 *   $directory->add($profile);              // a doctor a guest may see
 *   $directory->add($other, public: false); // one a guest may not see
 *   app()->instance(PublicDoctorDirectory::class, $directory);
 *
 * Simpler than a real adapter in two ways, both stated: a doctor has ONE free time (its card's `nextFreeAt`; a time
 * before the clock's now counts as none), and options() offers the speciality names as their own slugs.
 */
final class ArrayDoctorDirectory implements PublicDoctorDirectory
{
    /** @var array<string, DoctorProfile> id => profile, public doctors only */
    private array $public = [];

    /** @var array<string, true> */
    private array $hidden = [];

    /** @var list<DoctorFilters> the filters of every list() call, oldest first */
    public array $received = [];

    public function __construct(private readonly Clock $clock) {}

    public function add(DoctorProfile $profile, bool $public = true): void
    {
        unset($this->public[$profile->card->id], $this->hidden[$profile->card->id]);
        if ($public) {
            $this->public[$profile->card->id] = $profile;
        } else {
            $this->hidden[$profile->card->id] = true;
        }
    }

    public function list(DoctorFilters $filters, string $locale, ?string $cursor, int $limit): DoctorPage
    {
        if ($limit < self::MIN_LIMIT || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('PublicDoctorDirectory: limit is '.self::MIN_LIMIT.' to '.self::MAX_LIMIT.", got {$limit}.");
        }
        $this->received[] = $filters;

        $rows = [];
        foreach ($this->public as $profile) {
            $key = $this->sortKey($profile->card, $filters);
            if ($this->passes($profile->card, $filters, $key)) {
                $rows[] = ['key' => $key, 'card' => $this->shown($profile->card, $key)];
            }
        }
        usort($rows, fn (array $a, array $b): int => $a['key'] <=> $b['key']);

        $position = $this->readCursor($cursor);
        $start = 0;
        if ($position !== null) {
            $after = count(array_filter($rows, fn (array $row): bool => $row['key'] <= $position['key']));
            $before = count(array_filter($rows, fn (array $row): bool => $row['key'] < $position['key']));
            $start = $position['direction'] === 'next' ? $after : max(0, $before - $limit);
            // A stale cursor that has nothing left on its side answers the first page.
            if ($start >= count($rows)) {
                $start = 0;
            }
        }

        $slice = array_slice($rows, $start, $limit);
        $last = $slice === [] ? null : $slice[count($slice) - 1];
        $first = $slice === [] ? null : $slice[0];

        return new DoctorPage(
            array_map(fn (array $row): DoctorCard => $row['card'], $slice),
            $last !== null && $start + count($slice) < count($rows) ? self::writeCursor($last['key'], 'next') : null,
            $first !== null && $start > 0 ? self::writeCursor($first['key'], 'prev') : null,
        );
    }

    public function find(string $idOrSlug, string $locale): ?DoctorProfile
    {
        return $this->public[$idOrSlug] ?? null;
    }

    public function options(string $locale): DirectoryOptions
    {
        $specialities = $languages = $sexes = [];
        foreach ($this->public as $profile) {
            foreach ($profile->card->specialities as $name) {
                $specialities[$name] = ['slug' => $name, 'name' => $name];
            }
            foreach ($profile->card->languages as $code) {
                $languages[$code] = $code;
            }
            if (in_array($profile->card->sex, ['female', 'male'], true)) {
                $sexes[$profile->card->sex] = $profile->card->sex;
            }
        }
        ksort($specialities);
        sort($languages);
        sort($sexes);

        return new DirectoryOptions(array_values($specialities), $languages, $sexes);
    }

    /** @return list<string> */
    public function publicIds(): iterable
    {
        return array_keys($this->public);
    }

    /**
     * The sort key of the contract: [0 = has a free time, 1 = has none; the time; the name; the id].
     *
     * @return array{int, string, string, string}
     */
    private function sortKey(DoctorCard $card, DoctorFilters $filters): array
    {
        $from = $filters->availableFrom ?? CarbonImmutable::instance($this->clock->now())->utc();
        $free = $card->nextFreeAt !== null && $card->nextFreeAt->greaterThanOrEqualTo($from) ? $card->nextFreeAt : null;

        return [$free === null ? 1 : 0, $free?->format('Y-m-d\TH:i:s\Z') ?? '', $card->name, $card->id];
    }

    /** @param array{int, string, string, string} $key */
    private function passes(DoctorCard $card, DoctorFilters $filters, array $key): bool
    {
        return ($filters->q === null || mb_stripos($card->name, $filters->q) !== false)
            && ($filters->speciality === null || in_array($filters->speciality, $card->specialities, true))
            && ($filters->language === null || in_array($filters->language, $card->languages, true))
            && ($filters->sex === null || $card->sex === $filters->sex)
            && ($filters->feeMinTaka === null || ($card->feeFromTaka !== null && $card->feeFromTaka >= $filters->feeMinTaka))
            && ($filters->feeMaxTaka === null || ($card->feeFromTaka !== null && $card->feeFromTaka <= $filters->feeMaxTaka))
            && ($filters->availableFrom === null || $key[0] === 0);
    }

    /**
     * The card as the list shows it: a free time that is over reads as none.
     *
     * @param  array{int, string, string, string}  $key
     */
    private function shown(DoctorCard $card, array $key): DoctorCard
    {
        if ($key[0] === 0 || $card->nextFreeAt === null) {
            return $card;
        }

        return new DoctorCard($card->id, $card->name, $card->title, $card->photoUrl, $card->photoSmallUrl, $card->specialities,
            $card->qualificationLine, $card->bmdcNumber, $card->languages, $card->sex, $card->feeFromTaka, null, $card->isSample);
    }

    /** @param array{int, string, string, string} $key */
    private static function writeCursor(array $key, string $direction): string
    {
        return rtrim(strtr(base64_encode(json_encode([...$key, $direction], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /**
     * A cursor this class wrote, or null: anything else is "no cursor", which gives the first page.
     *
     * @return array{key: array{int, string, string, string}, direction: 'next'|'prev'}|null
     */
    private function readCursor(?string $cursor): ?array
    {
        if ($cursor === null || $cursor === '' || strlen($cursor) > 1024 || preg_match('/^[A-Za-z0-9_-]+$/', $cursor) !== 1) {
            return null;
        }
        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($json === false) {
            return null;
        }
        try {
            $parts = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (! is_array($parts) || ! array_is_list($parts) || count($parts) !== 5) {
            return null;
        }
        [$none, $time, $name, $id, $direction] = $parts;
        if (! in_array($none, [0, 1], true) || ! is_string($time) || ! is_string($name) || ! is_string($id)
            || mb_strlen($name) > 120 || ! in_array($direction, ['next', 'prev'], true)
            || preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $id) !== 1
            || ($none === 1 ? $time !== '' : preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $time) !== 1)) {
            return null;
        }

        return ['key' => [$none, $time, $name, $id], 'direction' => $direction];
    }
}
