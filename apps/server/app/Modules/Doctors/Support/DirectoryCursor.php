<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Directory\PublicDoctorDirectory;
use DateTimeImmutable;
use JsonException;

/**
 * A place in the public list of doctors: the sort key of the first or the last card a page SHOWED, never of a row it left out
 * (plan-WP-11 decision 48). It holds nothing that was not on that card.
 *
 * It comes back from an address anybody can type, so every part is checked here before it reaches SQL. Whatever is not
 * exactly a cursor of this sort is no cursor at all.
 */
final readonly class DirectoryCursor
{
    private const int NAME_MAX = 120;

    /**
     * @param  'free'|'fee'|'name'  $sort
     * @param  string|int|null  $key  free: the free time as "Y-m-d H:i:s.u" in UTC; fee: whole taka; null: has none
     */
    public function __construct(
        public string $sort,
        public string|int|null $key,
        public string $name,
        public string $id,
        public bool $isBackward,
    ) {}

    /** The name stays as it is written: as `\u....` the longest one would not fit into MAX_CURSOR. */
    public function encode(): string
    {
        $parts = [$this->sort, $this->key, $this->name, $this->id, $this->isBackward ? 'p' : 'n'];

        return rtrim(strtr(base64_encode(json_encode($parts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
    }

    /** @param  'free'|'fee'|'name'  $sort  the sort of the list that is asked now */
    public static function decode(?string $given, string $sort): ?self
    {
        if ($given === null || strlen($given) > PublicDoctorDirectory::MAX_CURSOR || preg_match('/\A[A-Za-z0-9_-]+\z/', $given) !== 1) {
            return null;
        }
        try {
            $parts = json_decode((string) base64_decode(strtr($given, '-_', '+/'), true), true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (! is_array($parts) || ! array_is_list($parts) || count($parts) !== 5) {
            return null;
        }
        [$itsSort, $key, $name, $id, $direction] = $parts;
        $isWhole = $itsSort === $sort && self::isKey($sort, $key)
            && is_string($name) && $name !== '' && mb_strlen($name) <= self::NAME_MAX && ! str_contains($name, "\0")
            && is_string($id) && self::isId($id) && in_array($direction, ['n', 'p'], true);

        return $isWhole ? new self($sort, $key, $name, $id, $direction === 'p') : null;
    }

    /** The one test of "can this be the id of a doctor", for an address too. */
    public static function isId(string $given): bool
    {
        return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $given) === 1;
    }

    private static function isKey(string $sort, mixed $key): bool
    {
        if ($key === null) {
            return true;
        }
        if ($sort === 'fee') {
            return is_int($key) && $key >= 0;
        }
        if ($sort !== 'free' || ! is_string($key) || preg_match('/\A[12]\d{3}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{6}\z/', $key) !== 1) {
            return false;
        }
        $time = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $key);

        return $time !== false && $time->format('Y-m-d H:i:s.u') === $key; // 30 February rolls over to March
    }
}
