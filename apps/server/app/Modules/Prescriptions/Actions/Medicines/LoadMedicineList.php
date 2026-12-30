<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Medicines;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Prescriptions\Models\Medicine;
use App\Modules\Prescriptions\Models\MedicineImportBatch;
use App\Modules\Prescriptions\Support\ContentsByName;
use App\Modules\Prescriptions\Support\CsvFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reads a medicine list and puts it beside the one in use (plan-WP-17 decision 10). Nothing of it can be found by a doctor until another
 * person publishes it. One unknown content stops the whole list: it becomes a question for two people.
 *
 * The same medicine (brand, contents, strength, form, maker, registration) is taken again and keeps its id, so rules and old
 * prescriptions go on pointing at it. A correction is a new medicine.
 */
final class LoadMedicineList
{
    public const array COLUMNS = ['brand_name', 'contents', 'strength', 'form', 'manufacturer', 'dar_number'];

    private const int AT_ONCE = 500;

    public function __construct(
        private readonly ContentsByName $contents,
        private readonly AskAboutContent $ask,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  'dgda'|'licensed_db'  $source
     * @return array{batch: MedicineImportBatch|null, new: int, wrong: list<string>, asked: list<string>}
     */
    public function handle(User $by, string $path, string $source): array
    {
        ['rows' => $rows, 'wrong' => $wrong] = CsvFile::read($path, self::COLUMNS, ['brand_name', 'contents', 'form']);
        $medicines = [];
        foreach ($rows as $line => $row) {
            $names = array_map(AskAboutContent::plain(...), explode('+', $row['contents']));
            sort($names);
            if (in_array('', $names, true) || count(array_unique($names)) !== count($names)) {
                $wrong[] = "line {$line}: contents must be different names with a + between them";

                continue;
            }
            $medicine = [
                'brand_name' => $row['brand_name'], 'generic_name' => implode(' + ', $names), 'strength' => self::orNull($row['strength']),
                'form' => mb_strtolower($row['form']), 'manufacturer' => self::orNull($row['manufacturer']), 'dar_number' => self::orNull($row['dar_number']),
            ];
            $key = self::key($medicine);
            if (isset($medicines[$key])) {
                $wrong[] = "line {$line}: stands twice, first in line {$medicines[$key]['line']}";

                continue;
            }
            $medicines[$key] = ['line' => $line, 'row' => $medicine, 'names' => $names, 'strengths' => array_map(trim(...), explode('+', $row['strength'])),
                'order' => array_map(AskAboutContent::plain(...), explode('+', $row['contents']))];
        }
        if ($wrong !== [] || $medicines === []) {
            return ['batch' => null, 'new' => 0, 'wrong' => $wrong === [] ? ['the list is empty'] : $wrong, 'asked' => []];
        }
        ['known' => $known, 'unknown' => $unknown] = $this->contents->of(array_merge(...array_column($medicines, 'names')));
        if ($unknown !== []) {
            foreach ($unknown as $name) {
                $this->ask->handle($by, 'new_content', $name, null, null, 'Stands in a medicine list and nobody has looked at it yet', "medicine list ({$source})");
            }

            return ['batch' => null, 'new' => 0, 'wrong' => [], 'asked' => $unknown];
        }
        $twice = array_filter($medicines, static fn (array $one): bool => count(array_unique(array_map(static fn (string $name): string => $known[$name], $one['names']))) !== count($one['names']));
        if ($twice !== []) {
            return ['batch' => null, 'new' => 0, 'wrong' => array_values(array_map(static fn (array $one): string => "line {$one['line']}: names one content twice, by two names", $twice)), 'asked' => []];
        }

        return DB::transaction(function () use ($by, $source, $medicines, $known): array {
            $batch = MedicineImportBatch::query()->create(['source' => $source, 'status' => 'loaded', 'row_count' => count($medicines), 'imported_by' => $by->id]);
            $new = 0;
            foreach (array_chunk($medicines, self::AT_ONCE, true) as $some) {
                $new += $this->write($batch, $some, $known);
            }
            $this->audit->audit('medicines.loaded', $batch, after: ['source' => $source, 'row_count' => count($medicines), 'new' => $new]);

            return ['batch' => $batch, 'new' => $new, 'wrong' => [], 'asked' => []];
        });
    }

    /**
     * @param  array<string, array{line: int, row: array<string, string|null>, names: list<string>, strengths: list<string>, order: list<string>}>  $some
     * @param  array<string, string>  $known
     */
    private function write(MedicineImportBatch $batch, array $some, array $known): int
    {
        $now = $this->clock->now();
        $there = [];
        foreach (Medicine::query()->where('is_sample', false)->whereNotNull('contents_closed_at')->whereIn('brand_name', array_values(array_unique(array_column(array_column($some, 'row'), 'brand_name'))))->get() as $one) {
            $there[self::key($one->only(['brand_name', 'generic_name', 'strength', 'form', 'manufacturer', 'dar_number']))] = $one->id;
        }
        $medicines = $contents = $members = [];
        foreach ($some as $key => $one) {
            $id = $there[$key] ?? (string) Str::uuid7();
            $members[] = ['batch_id' => $batch->id, 'medicine_id' => $id];
            if (isset($there[$key])) {
                continue;
            }
            $medicines[] = [...$one['row'], 'id' => $id, 'import_batch_id' => $batch->id, 'is_active' => false, 'is_sample' => false, 'created_at' => $now, 'updated_at' => $now];
            // "500 mg + 8 mg" belongs to the contents one by one; anything else stays with the medicine alone.
            $each = count($one['strengths']) === count($one['order']) ? array_combine($one['order'], $one['strengths']) : [];
            foreach ($one['names'] as $name) {
                $contents[] = ['medicine_id' => $id, 'ingredient_id' => $known[$name], 'strength' => self::orNull($each[$name] ?? '')];
            }
        }
        DB::table('medicines')->insert($medicines);
        DB::table('medicine_ingredients')->insert($contents);
        DB::table('medicines')->whereIn('id', array_column($medicines, 'id'))->update(['contents_closed_at' => $now]);
        DB::table('medicine_batch_members')->insert($members);

        return count($medicines);
    }

    /** @param  array<string, string|null>  $medicine */
    private static function key(array $medicine): string
    {
        return implode("\x1f", array_map(static fn (string $column): string => (string) $medicine[$column], ['brand_name', 'generic_name', 'strength', 'form', 'manufacturer', 'dar_number']));
    }

    private static function orNull(string $cell): ?string
    {
        return $cell === '' ? null : $cell;
    }
}
