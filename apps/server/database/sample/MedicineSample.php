<?php

declare(strict_types=1);

namespace Database\Sample;

use App\Core\Ids\SystemActor;
use App\Core\Sample\SampleTally;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Medicines (plan-WP-05 decision 27, fifth in tag order): one active `sample` import batch with 200 medicines from
 * database/sample/data/medicines.csv (real generic names, made-up brands "Sample ...", a made-up maker), and 20
 * interaction pairs. Placeholders only: the licensed medicine list replaces them before real use.
 *
 * Every sample medicine holds one content, the one its generic name says (plan-WP-17 decision 4). A content of the law's list is
 * there already (migration 017000); the others are sample contents.
 *
 * Reset (R8): a medicine that a published rule set pins (`medicine_rules.medicine_id`, RESTRICT), its content and its batch stay.
 */
final class MedicineSample extends SamplePart
{
    public const string CSV = __DIR__.'/data/medicines.csv';

    /** [generic, generic, severity, English text]; stored with the two names in alphabetical order. */
    public const array INTERACTIONS = [
        ['warfarin', 'aspirin', 'major', 'Sample: more bleeding risk.'],
        ['warfarin', 'ibuprofen', 'major', 'Sample: more bleeding risk.'],
        ['warfarin', 'clarithromycin', 'major', 'Sample: warfarin effect goes up.'],
        ['warfarin', 'metronidazole', 'major', 'Sample: warfarin effect goes up.'],
        ['clopidogrel', 'omeprazole', 'moderate', 'Sample: clopidogrel may work less well.'],
        ['clopidogrel', 'esomeprazole', 'moderate', 'Sample: clopidogrel may work less well.'],
        ['spironolactone', 'enalapril', 'major', 'Sample: potassium may rise too high.'],
        ['spironolactone', 'losartan', 'major', 'Sample: potassium may rise too high.'],
        ['digoxin', 'furosemide', 'moderate', 'Sample: low potassium raises digoxin risk.'],
        ['tramadol', 'sertraline', 'major', 'Sample: serotonin syndrome risk.'],
        ['tramadol', 'fluoxetine', 'major', 'Sample: serotonin syndrome risk.'],
        ['clonazepam', 'morphine', 'major', 'Sample: breathing may slow dangerously.'],
        ['diazepam', 'codeine', 'major', 'Sample: breathing may slow dangerously.'],
        ['ciprofloxacin', 'theophylline', 'major', 'Sample: theophylline level goes up.'],
        ['ciprofloxacin', 'calcium carbonate', 'minor', 'Sample: take two hours apart.'],
        ['levothyroxine', 'calcium carbonate', 'minor', 'Sample: take four hours apart.'],
        ['ferrous sulfate', 'calcium carbonate', 'minor', 'Sample: take two hours apart.'],
        ['carbamazepine', 'clarithromycin', 'major', 'Sample: carbamazepine level goes up.'],
        ['metformin', 'furosemide', 'minor', 'Sample: check blood sugar.'],
        ['atorvastatin', 'clarithromycin', 'major', 'Sample: muscle damage risk.'],
    ];

    protected function write(SampleTally $tally): void
    {
        $rows = self::rows();
        $batch = DB::table('medicine_import_batches')->where('source', 'sample')->where('status', 'active')->value('id');
        $batch = is_string($batch) ? $batch : $this->ensure($tally, 'medicine_import_batches', ['source' => 'sample', 'status' => 'active'], [
            'row_count' => count($rows), 'imported_by' => SystemActor::ID,
        ]);

        foreach ($rows as $row) {
            $medicine = $this->ensure($tally, 'medicines', ['brand_name' => $row['brand_name'], 'strength' => $row['strength'], 'is_sample' => true], [
                'generic_name' => $row['generic_name'], 'form' => $row['form'], 'manufacturer' => $row['manufacturer'],
                'import_batch_id' => $batch, 'is_active' => true,
            ]);
            if (DB::table('medicines')->where('id', $medicine)->whereNull('contents_closed_at')->exists()) {
                $this->ensureKeyed($tally, 'medicine_ingredients', ['medicine_id' => $medicine, 'ingredient_id' => $this->content($tally, $row['generic_name'])], ['strength' => $row['strength']]);
                DB::table('medicines')->where('id', $medicine)->update(['contents_closed_at' => $this->clock->now()]);
            }
            $this->ensureKeyed($tally, 'medicine_batch_members', ['batch_id' => $batch, 'medicine_id' => $medicine]);
        }

        foreach (self::INTERACTIONS as [$a, $b, $severity, $text]) {
            [$first, $second] = strcmp($a, $b) < 0 ? [$a, $b] : [$b, $a];
            $this->ensure($tally, 'medicine_interactions', ['generic_a' => $first, 'generic_b' => $second], [
                'severity' => $severity, 'text_en' => $text, 'is_sample' => true,
            ]);
        }
    }

    /** The content with this name, itself or by another name; else a new sample content. */
    private function content(SampleTally $tally, string $name): string
    {
        $other = DB::table('ingredient_names')->where('name', $name)->value('ingredient_id');

        return is_string($other) ? $other : $this->ensure($tally, 'ingredients', ['name' => $name], ['is_sample' => true]);
    }

    protected function remove(SampleTally $tally): void
    {
        $this->delete($tally, 'medicine_interactions', fn (Builder $q) => $q->where('is_sample', true));
        $this->delete($tally, 'medicines', fn (Builder $q) => $q->where('is_sample', true)
            ->whereNotExists(fn (Builder $r) => $r->from('medicine_rules')->whereColumn('medicine_rules.medicine_id', 'medicines.id')));
        $this->delete($tally, 'ingredients', fn (Builder $q) => $q->where('is_sample', true)
            ->whereNotExists(fn (Builder $m) => $m->from('medicine_ingredients')->whereColumn('medicine_ingredients.ingredient_id', 'ingredients.id'))
            ->whereNotExists(fn (Builder $l) => $l->from('prescription_item_ingredients')->whereColumn('prescription_item_ingredients.ingredient_id', 'ingredients.id'))
            // A version of the explanations that was published is never deleted.
            ->whereNotExists(fn (Builder $e) => $e->from('medicine_explanations')->whereColumn('medicine_explanations.ingredient_id', 'ingredients.id')));
        $this->delete($tally, 'medicine_import_batches', fn (Builder $q) => $q->where('source', 'sample')
            ->whereNotExists(fn (Builder $m) => $m->from('medicines')->whereColumn('medicines.import_batch_id', 'medicine_import_batches.id')));
    }

    /** @return list<array{generic_name: string, brand_name: string, strength: string, form: string, manufacturer: string}> */
    public static function rows(): array
    {
        $handle = fopen(self::CSV, 'r');
        if ($handle === false) {
            throw new RuntimeException('Cannot read '.self::CSV);
        }
        $header = fgetcsv($handle, escape: '');
        $rows = [];
        while (($line = fgetcsv($handle, escape: '')) !== false) {
            if ($header === false || count($line) !== count($header)) {
                continue;
            }
            /** @var array{generic_name: string, brand_name: string, strength: string, form: string, manufacturer: string} $row */
            $row = array_combine($header, $line);
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }
}
