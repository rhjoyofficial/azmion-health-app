<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Ui\Words;
use App\Modules\Admin\Models\Area;
use App\Modules\Admin\Support\CachedAreaTree;
use Illuminate\Support\Facades\DB;

/**
 * The BBS geocode import of AD-34 (plan-WP-09 decision 23; limits and the UTF-8 rule as decision 20). The file is a
 * CSV with the header `code,parent_code,level,name_en,name_bn` (a UTF-8 BOM is stripped), at most 1 MB (the Form
 * Request) and 5,000 rows. It only adds: a code that is not in the table yet is added below an existing parent, or
 * below a parent an earlier line of the same file adds, one level up (division under a country, district under a
 * division, upazila under a district). A code that exists keeps its row; when its names differ the difference is
 * reported and never written (a rename is a separate, reasoned edit). New areas start out of coverage: coverage is a
 * deliberate switch (decision 22), so a new upazila changes no flag above it.
 *
 * preview() writes nothing. apply() reads the file again inside one transaction under an advisory lock (two imports
 * never interleave), adds every new area or none, and writes one summary audit row. Any wrong line refuses the whole
 * file with the line numbers (InvalidAreaImport).
 */
final readonly class ImportAreas
{
    public const int MAX_ROWS = 5000;

    public const array HEADER = ['code', 'parent_code', 'level', 'name_en', 'name_bn'];

    /** The level each level sits under. */
    private const array PARENT_LEVEL = ['division' => 'country', 'district' => 'division', 'upazila' => 'district'];

    private const int MAX_NAME = 100;

    /** How many line problems one answer lists. */
    private const int MAX_PROBLEMS = 20;

    private const string LOCK = 'admin.areas.import';

    public function __construct(private AuditLogger $audit, private CachedAreaTree $areas) {}

    /** @throws InvalidAreaImport */
    public function preview(string $csv): AreaImportPlan
    {
        return $this->plan($csv);
    }

    /** @throws InvalidAreaImport */
    public function apply(string $csv): AreaImportPlan
    {
        return DB::transaction(function () use ($csv): AreaImportPlan {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [self::LOCK]);
            $plan = $this->plan($csv);
            if ($plan->added === []) {
                return $plan;
            }

            $ids = [];
            $first = null;
            foreach ($plan->added as $row) {
                $parentId = $ids[$row['parent_code']] ?? DB::table('areas')->where('code', $row['parent_code'])->value('id');
                $area = Area::query()->create([
                    'code' => $row['code'], 'parent_id' => $parentId, 'level' => $row['level'],
                    'name_en' => $row['name_en'], 'name_bn' => $row['name_bn'], 'in_coverage' => false, 'sort' => 0,
                ]);
                $ids[$row['code']] = $area->id;
                $first ??= $area;
            }

            $this->audit->audit('areas.imported', $first, [], [
                'added' => count($plan->added),
                'codes' => array_map(fn (array $row): string => $row['code'], $plan->added),
            ]);
            $this->areas->changing();

            return $plan;
        }, 2);
    }

    /** @throws InvalidAreaImport */
    private function plan(string $csv): AreaImportPlan
    {
        if (str_starts_with($csv, "\u{FEFF}")) {
            $csv = substr($csv, 3);
        }
        if (! mb_check_encoding($csv, 'UTF-8')) {
            throw new InvalidAreaImport([Words::get('admin_areas.import.error.encoding')]);
        }

        $lines = preg_split('/\r\n|\n|\r/', rtrim($csv, "\r\n")) ?: [];
        $header = array_map(fn (?string $cell): string => trim((string) $cell), str_getcsv((string) array_shift($lines), escape: ''));
        if ($header !== self::HEADER) {
            throw new InvalidAreaImport([Words::get('admin_areas.import.error.header', ['header' => implode(',', self::HEADER)])]);
        }
        if ($lines === [] || $lines === ['']) {
            throw new InvalidAreaImport([Words::get('admin_areas.import.error.empty')]);
        }
        if (count($lines) > self::MAX_ROWS) {
            throw new InvalidAreaImport([Words::get('admin_areas.import.error.rows', ['max' => self::MAX_ROWS])]);
        }

        $rows = [];
        foreach ($lines as $i => $line) {
            $rows[$i + 2] = array_map(fn (?string $cell): string => trim((string) $cell), str_getcsv($line, escape: ''));
        }
        $codes = array_values(array_filter(array_map(fn (array $cells): string => $cells[0], $rows)));
        $parentCodes = array_values(array_filter(array_map(fn (array $cells): string => (string) ($cells[1] ?? ''), $rows)));
        /** @var array<string, object{code: string, level: string, name_en: string, name_bn: string}> $known */
        $known = DB::table('areas')->whereIn('code', array_values(array_unique([...$codes, ...$parentCodes])))
            ->get(['code', 'level', 'name_en', 'name_bn'])->keyBy('code')->all();

        $added = [];
        $addedLevels = [];
        $differences = [];
        $problems = [];
        $seen = [];
        foreach ($rows as $number => $cells) {
            $problem = $this->lineProblem($cells, $seen, $known, $addedLevels);
            if ($problem !== null) {
                $problems[] = Words::get('admin_areas.import.error.line', ['line' => $number, 'problem' => $problem]);

                continue;
            }

            [$code, $parentCode, $level, $nameEn, $nameBn] = $cells;
            $seen[$code] = true;
            $existing = $known[$code] ?? null;
            if ($existing !== null) {
                if ($existing->name_en !== $nameEn || $existing->name_bn !== $nameBn) {
                    $differences[] = ['code' => $code, 'name_en' => $nameEn, 'name_bn' => $nameBn];
                }

                continue;
            }
            $added[] = ['code' => $code, 'parent_code' => $parentCode, 'level' => $level, 'name_en' => $nameEn, 'name_bn' => $nameBn];
            $addedLevels[$code] = $level;
        }

        if ($problems !== []) {
            throw new InvalidAreaImport(array_slice($problems, 0, self::MAX_PROBLEMS));
        }

        return new AreaImportPlan($added, $differences);
    }

    /**
     * @param  list<string>  $cells
     * @param  array<string, true>  $seen
     * @param  array<string, object{code: string, level: string, name_en: string, name_bn: string}>  $known
     * @param  array<string, string>  $addedLevels  code => level of the areas earlier lines add
     */
    private function lineProblem(array $cells, array $seen, array $known, array $addedLevels): ?string
    {
        if (count($cells) !== count(self::HEADER)) {
            return Words::get('admin_areas.import.problem.columns');
        }
        [$code, $parentCode, $level, $nameEn, $nameBn] = $cells;
        if (preg_match('/\A[A-Za-z0-9-]{1,20}\z/', $code) !== 1) {
            return Words::get('admin_areas.import.problem.code');
        }
        if (isset($seen[$code])) {
            return Words::get('admin_areas.import.problem.twice', ['code' => $code]);
        }
        if (! isset(self::PARENT_LEVEL[$level])) {
            return Words::get('admin_areas.import.problem.level');
        }
        foreach ([$nameEn, $nameBn] as $name) {
            if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
                return Words::get('admin_areas.import.problem.name', ['max' => self::MAX_NAME]);
            }
            if (preg_match('/[\x00-\x1F\x7F]/u', $name) === 1) {
                return Words::get('admin_areas.import.problem.control');
            }
        }

        $parentLevel = $addedLevels[$parentCode] ?? ($known[$parentCode] ?? null)?->level;
        if ($parentLevel === null) {
            return Words::get('admin_areas.import.problem.parent', ['code' => $parentCode]);
        }
        if ($parentLevel !== self::PARENT_LEVEL[$level]) {
            return Words::get('admin_areas.import.problem.parent_level', ['level' => $level, 'parent' => self::PARENT_LEVEL[$level]]);
        }

        return null;
    }
}
