<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Directory\DoctorFilters;
use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Payments\Support\FeeRows;
use App\Modules\Payments\Support\PublicFees;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * The one public read of doctors (plan-WP-11 decision 48), behind the website contract (DoctorDirectoryAdapter) and behind
 * the API. A guest sees the doctors of ListedDoctors and nobody else, and only the columns named in COLUMNS: never the contact
 * phone, a pending profile change, a status or anything of a document.
 *
 * The order is made from the free times as they are now. One probe of `slots_open_index` per listed doctor finds the first
 * one; the fee is worked out for the page alone, unless the list is sorted or filtered by it. Then the rows of the page cost
 * one query per relation. Nothing here is cached.
 */
final class DoctorDirectoryQuery
{
    public const array SORTS = ['free', 'fee', 'name'];

    private const string COLUMNS = "d.id, d.full_name, d.title, d.photo_file_id, d.bmdc_number, to_json(d.languages) AS languages, d.sex, d.is_sample,
        d.bio_en, d.bio_bn, to_char(nf.starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') AS next_free_at, fee.taka AS fee_from_taka";

    /** What each sort orders by before the name and the id; `none` stands for a doctor who has no such value. */
    private const array KEYS = [
        'free' => ['sql' => "coalesce(nf.starts_at, 'infinity'::timestamptz)", 'type' => 'timestamptz', 'none' => 'infinity'],
        'fee' => ['sql' => 'coalesce(fee.taka, 9223372036854775807)', 'type' => 'bigint', 'none' => '9223372036854775807'],
        'name' => ['sql' => '0::int', 'type' => 'int', 'none' => '0'],
    ];

    public function __construct(
        private readonly Clock $clock,
        private readonly SettingsService $settings,
        private readonly PublicFees $fees,
        private readonly ListedDoctors $listed,
        private readonly FreeSlots $slots,
    ) {}

    /**
     * @param  'free'|'fee'|'name'  $sort
     * @param  string|null  $mode  only doctors with a free time by `video` or `audio`, and that time counts
     * @return array{rows: list<stdClass>, next: string|null, prev: string|null}
     *
     * @throws InvalidArgumentException a limit outside 1 to 48
     */
    public function page(DoctorFilters $filters, ?string $cursor, int $limit, string $sort = 'free', ?string $mode = null): array
    {
        if ($limit < PublicDoctorDirectory::MIN_LIMIT || $limit > PublicDoctorDirectory::MAX_LIMIT) {
            throw new InvalidArgumentException('The public list of doctors takes a limit of '.PublicDoctorDirectory::MIN_LIMIT.' to '.PublicDoctorDirectory::MAX_LIMIT.", got {$limit}.");
        }
        $place = DirectoryCursor::decode($cursor, $sort);
        $rows = $this->rows($filters, $place, $limit + 1, $sort, $mode);
        if ($rows === [] && $place?->isBackward === true) {
            // The doctors before this place are gone: that is the first page now.
            $place = null;
            $rows = $this->rows($filters, null, $limit + 1, $sort, $mode);
        }

        $isMore = count($rows) > $limit;
        $shown = array_slice($rows, 0, $limit);
        $isBackward = $place !== null && $place->isBackward;
        if ($isBackward) {
            $shown = array_reverse($shown);
        }
        $at = fn (stdClass $row, bool $backward): string => (new DirectoryCursor($sort,
            match ($sort) {
                'free' => $row->next_free_at, 'fee' => $row->fee_from_taka, 'name' => null,
            }, $row->full_name, $row->id, $backward))->encode();

        return [
            'rows' => $shown,
            'next' => $shown !== [] && ($isBackward || $isMore) ? $at($shown[count($shown) - 1], false) : null,
            'prev' => $shown !== [] && ($isBackward ? $isMore : $place !== null) ? $at($shown[0], true) : null,
        ];
    }

    /** One listed doctor; null for everything else, with no query for what can not be an id. */
    public function one(string $id): ?stdClass
    {
        if (! DirectoryCursor::isId($id)) {
            return null;
        }
        $now = $this->clock->now();
        [$fee, $feeValues] = PublicFees::lowestScheduled($now);
        [$listed, $listedValues] = $this->listed->rule();

        return DB::selectOne('SELECT '.self::COLUMNS.' FROM doctors d '.$this->firstFree(null)." {$fee} WHERE {$listed} AND d.id = ?::uuid",
            [FeeRows::text($this->slots->earliestStart($now)), FeeRows::text($this->until($now)), ...$feeValues, ...$listedValues, $id]);
    }

    /**
     * What hangs on the doctors of one page, by doctor id: one query each.
     *
     * @param  list<stdClass>  $rows
     * @return array{specialities: array<string, list<stdClass>>, qualifications: array<string, list<stdClass>>}
     */
    public function details(array $rows): array
    {
        $ids = array_column($rows, 'id');

        return [
            'specialities' => self::byDoctor(DB::table('doctor_specialities as l')->join('specialities as s', 's.id', '=', 'l.speciality_id')
                ->whereIn('l.doctor_id', $ids)->where('s.is_active', true)
                ->orderByDesc('l.is_primary')->orderBy('s.sort')->orderBy('s.name_en')->orderBy('s.id')
                ->get(['l.doctor_id', 's.id', 's.slug', 's.name_bn', 's.name_en'])->all()),
            'qualifications' => self::byDoctor(DB::table('doctor_qualifications')->whereIn('doctor_id', $ids)
                ->orderBy('sort')->orderBy('id')->get(['doctor_id', 'degree', 'institute', 'year'])->all()),
        ];
    }

    /** @return list<stdClass> every price in force of one doctor */
    public function feesOf(string $doctorId): array
    {
        return $this->fees->of([$doctorId], $this->clock->now());
    }

    /**
     * The first free time of each mode, for the doctors of one page. A mode without one is not there.
     *
     * @param  list<stdClass>  $rows
     * @return array<string, array<string, string>> doctor id => mode => "Y-m-d H:i:s.u" in UTC
     */
    public function nextFreeByMode(array $rows): array
    {
        $now = $this->clock->now();
        $found = DB::select("SELECT d.id, m.mode, to_char(nf.starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') AS next_free_at
              FROM unnest(?::uuid[]) AS d(id) CROSS JOIN (VALUES ('video', 1), ('audio', 2)) AS m(mode, sort)
              JOIN LATERAL (SELECT s.starts_at FROM slots s WHERE s.doctor_id = d.id AND s.status = 'open' AND s.starts_at > ?::timestamptz AND s.starts_at < ?::timestamptz
                AND s.modes @> ARRAY[m.mode] ORDER BY s.starts_at LIMIT 1) nf ON true
             ORDER BY d.id, m.sort", ['{'.implode(',', array_column($rows, 'id')).'}', FeeRows::text($this->slots->earliestStart($now)), FeeRows::text($this->until($now))]);

        $times = [];
        foreach ($found as $row) {
            $times[$row->id][$row->mode] = $row->next_free_at;
        }

        return $times;
    }

    /** @return list<stdClass> in the order of the walk: backwards for a cursor that goes back */
    private function rows(DoctorFilters $filters, ?DirectoryCursor $place, int $limit, string $sort, ?string $mode): array
    {
        $now = $this->clock->now();
        $until = $this->until($now);
        // A time that could not be booked any more is not the next free one; a day that is asked begins with its first minute.
        $first = $this->slots->earliestStart($now);
        $from = $filters->availableFrom !== null && $filters->availableFrom > $first ? $filters->availableFrom->subMicrosecond() : $first;
        if ($from >= $until) {
            return [];
        }

        // The rows of the page are chosen first, with no more than the choice needs; only they are read in full.
        $free = $this->firstFree($mode);
        $freeValues = [FeeRows::text($from), FeeRows::text($until), ...($mode === null ? [] : [$mode])];
        [$fee, $feeValues] = PublicFees::lowestScheduled($now);
        $asksFree = $sort === 'free' || $filters->availableFrom !== null || $mode !== null;
        $asksFee = $sort === 'fee' || $filters->feeMinTaka !== null || $filters->feeMaxTaka !== null;
        [$listed, $listedValues] = $this->listed->rule();
        $values = [...($asksFree ? $freeValues : []), ...($asksFee ? $feeValues : []), ...$listedValues];
        $where = [$listed];
        $ask = function (string $sql, string|int ...$given) use (&$where, &$values): void {
            $where[] = $sql;
            array_push($values, ...$given);
        };
        if ($filters->q !== null) {
            $ask("d.full_name ILIKE ? ESCAPE '\\'", '%'.addcslashes($filters->q, '%_\\').'%');
        }
        if ($filters->speciality !== null) {
            $ask('EXISTS (SELECT 1 FROM doctor_specialities fl JOIN specialities fs ON fs.id = fl.speciality_id WHERE fl.doctor_id = d.id AND fs.is_active AND fs.slug = ?)', $filters->speciality);
        }
        if ($filters->language !== null) {
            $ask('d.languages @> ARRAY[?]::text[]', $filters->language);
        }
        if ($filters->sex !== null) {
            // `other` is on no filter: asking for it finds nobody.
            $ask("d.sex = ? AND d.sex IN ('female', 'male')", $filters->sex);
        }
        if ($filters->feeMinTaka !== null) {
            $ask('fee.taka >= ?', $filters->feeMinTaka);
        }
        if ($filters->feeMaxTaka !== null) {
            $ask('fee.taka <= ?', $filters->feeMaxTaka);
        }
        if ($filters->availableFrom !== null || $mode !== null) {
            $ask('nf.starts_at IS NOT NULL');
        }

        ['sql' => $key, 'type' => $type, 'none' => $none] = self::KEYS[$sort];
        if ($place !== null) {
            $value = $place->key === null ? $none : ($sort === 'free' ? $place->key.'+00' : $place->key);
            $ask("({$key}, d.full_name, d.id) ".($place->isBackward ? '<' : '>')." (?::{$type}, ?::text, ?::uuid)", $value, $place->name, $place->id);
        }
        $way = $place?->isBackward === true ? 'DESC' : 'ASC';
        $order = "ORDER BY {$key} {$way}, d.full_name {$way}, d.id {$way}";
        $page = 'SELECT d.id FROM doctors d '.($asksFree ? $free : '').' '.($asksFee ? $fee : '').' WHERE '.implode(' AND ', $where)." {$order} LIMIT {$limit}";

        return array_values(DB::select('SELECT '.self::COLUMNS." FROM ({$page}) page JOIN doctors d ON d.id = page.id {$free} {$fee} {$order}",
            [...$values, ...$freeValues, ...$feeValues]));
    }

    /** One probe of slots_open_index; needs the two ends of the time and the mode, if one is asked. */
    private function firstFree(?string $mode): string
    {
        return "LEFT JOIN LATERAL (SELECT s.starts_at FROM slots s WHERE s.doctor_id = d.id AND s.status = 'open'
                AND s.starts_at > ?::timestamptz AND s.starts_at < ?::timestamptz".($mode === null ? '' : ' AND s.modes @> ARRAY[?]::text[]').'
                ORDER BY s.starts_at LIMIT 1) nf ON true';
    }

    /** The end of the last day that can be booked. */
    private function until(CarbonImmutable $now): CarbonImmutable
    {
        return DhakaTime::dayEnd(DhakaTime::toDhaka($now)->addDays($this->settings->int('booking.max_days_ahead'))->format('Y-m-d'));
    }

    /**
     * @param  array<int, stdClass>  $rows
     * @return array<string, list<stdClass>>
     */
    private static function byDoctor(array $rows): array
    {
        $by = [];
        foreach ($rows as $row) {
            $by[(string) $row->doctor_id][] = $row;
        }

        return $by;
    }
}
