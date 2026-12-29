<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Prescriptions\Actions\Medicines\AskAboutContent;
use Illuminate\Support\Facades\DB;
use Tests\Support\RxFixtures;

/*
 * The first schedule of the Narcotics Control Act 2018 was read twice, by two readers who did not see each other's list (plan-WP-17,
 * order of work, step 1). The first reading is database/data/never-remote.php, which the migration writes into every database. The
 * second one is tests/Fixtures/prescriptions/names-of-the-law.csv, with the printing mistakes of the law as they stand. Both are compared
 * here, each way, and every line of the second one has an answer: forbidden, or left out with the reason below.
 */

/** A chemical name that the law prints beside the short name of the same substance: `long name => the name that is forbidden`. */
const LAW_LONG_NAMES = [
    '4-cyano-2-dimethyl-amino-4, 4-diphenyl butane' => 'methadone intermediate',
    '1-methyl-4-phenyl-4-piperidinol propionate (ester)' => 'mppp',
    '1-phenethyl-4-phenyl-4-piperidinol acetate (ester)' => 'pepap',
    '3-{2-(diethylamino) ethyl}indole' => 'det',
    '(²)-2, 5 dimethoxy-alpha-methylphenethylamine' => 'dma',
    '3-(1,2-dimethylheptyl)-7,8,9,10-tetrahydro-6,6,9-trimethyl-6 h-dibenzo {b,d}pyran-1-ol' => 'dmhp',
    '3-{2-(dimethylamino) ryhyl}indole' => 'dmt',
    '(²)-4-ethyl-2,5 dimethoxy-alpha-methylphenethylamine' => 'doet',
    'n-ethyl-1phenylcyclohexylamine' => 'pce',
    '(²)-n,alpha-dimethyl-3,4-(methylphenedioxy) phenethylamine' => 'mdma',
    'alpha-methyl-4-methylthiophenethylamine' => '4-mta',
    'para-methoxy-alpha-methylphenethylamine' => 'pma',
    '2, 5-dimethoxy-alpha, 4-dimethylphenethylamine' => 'dom',
    '(²)-3,4,5-trimethoxy-alpha-methylphenethylamine' => 'tma',
];

const A_DRINK = 'a drink, no content of a medicine; the plain word stands in good advice ("no beer") and in harmless names ("mouth wash")';
const A_SOLVENT = 'alcohol stands in many harmless medicines as a solvent or for the skin; the law means what is drunk to get drunk';

/** Lines of the second reading that are not forbidden here: `name => why`. */
const LAW_LEFT_OUT = [
    'other pentavalent nitrogen morphine derivatives' => 'a sentence; it holds "morphine" and is forbidden by it, see the test',
    'any plant usable as a source of intoxication' => 'a sentence without a name',
    'ethyl alcohol' => A_SOLVENT, 'ethanol' => A_SOLVENT, 'absolute alcohol' => A_SOLVENT, 'rectified spirit' => A_SOLVENT,
    'any liquid or medicine prepared with alcohol' => A_SOLVENT, 'any intoxicating substance containing alcohol' => A_SOLVENT,
    'denatured spirit' => A_SOLVENT, 'methylated spirit' => A_SOLVENT, 'soap spirit' => A_SOLVENT,
    'any commercial spirit' => A_SOLVENT, 'all other alcohols' => A_SOLVENT.'; cetyl alcohol and benzyl alcohol are such ones',
    'wine' => A_DRINK, 'beer' => A_DRINK, 'wash' => A_DRINK, 'jawa' => A_DRINK, 'cholai liquor' => A_DRINK, 'any kind of liquor' => A_DRINK,
    'toddy' => A_DRINK, 'pachwai' => A_DRINK,
    'caffeine' => 'only a liquid drink with more than 0.145 percent; an ordinary headache tablet with caffeine is not meant',
    'shisha' => 'a tobacco to be smoked, no content of a medicine; nicotine to stop smoking is not meant',
];

/** @return list<array{class: string, item: string, name: string, condition: string}> */
function secondReading(): array
{
    $handle = fopen(base_path('tests/Fixtures/prescriptions/names-of-the-law.csv'), 'r') ?: throw new RuntimeException('the second reading is missing');
    expect(fgetcsv($handle, escape: ''))->toBe(['class', 'item', 'name', 'condition']);
    $rows = [];
    while (($row = fgetcsv($handle, escape: '')) !== false) {
        $rows[] = ['class' => (string) $row[0], 'item' => (string) $row[1], 'name' => (string) $row[2], 'condition' => (string) $row[3]];
    }
    fclose($handle);

    return $rows;
}

function forbiddenIn(string $name): ?string
{
    $hit = DB::scalar('SELECT rx_forbidden_in(?)', [$name]);

    return is_string($hit) ? $hit : null;
}

it('has an answer for every line that the second reader found in the law', function (): void {
    $open = [];
    foreach (secondReading() as $row) {
        $name = $row['name'];
        $answered = forbiddenIn($name) !== null || array_key_exists($name, LAW_LEFT_OUT) || forbiddenIn(LAW_LONG_NAMES[$name] ?? '') !== null;
        if (! $answered) {
            $open[] = "{$row['class']} {$row['item']}: {$name} ({$row['condition']})";
        }
    }

    expect(secondReading())->toHaveCount(385)->and($open)->toBe([]);
});

it('leaves nothing out that is forbidden, or that the law does not name', function (): void {
    $printed = array_column(secondReading(), 'name');
    $left = array_keys(array_diff_key(LAW_LEFT_OUT, ['other pentavalent nitrogen morphine derivatives' => true]));

    expect(array_values(array_diff([...array_keys(LAW_LEFT_OUT), ...array_keys(LAW_LONG_NAMES)], $printed)))->toBe([])
        ->and(array_values(array_filter($left, static fn (string $name): bool => forbiddenIn($name) !== null)))->toBe([]);
});

it('forbids every substance by its own name, not only as a part of another one', function (): void {
    $known = DB::table('ingredients')->where('never_remote', true)->pluck('name')->merge(DB::table('ingredient_names as n')
        ->join('ingredients as i', 'i.id', '=', 'n.ingredient_id')->where('i.never_remote', true)->pluck('n.name'))->flip()->all();
    $sentences = ['opium poppy plant', 'opium poppy fruit', 'opium poppy seed', 'cocaine derivatives', 'any substance containing cocaine', 'any alkali of cocaine',
        'sticky substance from the opium fruit', 'any substance made with opium', 'other pentavalent nitrogen morphine derivatives', 'ganja plant', 'bhang plant',
        'any substance prepared with ganja or bhang', 'any liquid chemical mixed with methanol',
        // Other ways to write one that stands there: with a blank for the sign, a plus before it, a comma that a name cannot have.
        'acetyl methadol', '+lysergide', '3, 4-methylenedioxyphenyl-2-propanone',
        '5-methoxy-alpha-methyl-3,4-(methylenedioxy) phenethylamine', 'alpha-methyl-3,4-(methylenedioxy)phenethylamine'];
    $only = array_values(array_filter(array_column(secondReading(), 'name'), static fn (string $name): bool => ! isset($known[$name])
        && ! array_key_exists($name, LAW_LEFT_OUT) && ! array_key_exists($name, LAW_LONG_NAMES)));

    expect(array_values(array_diff($only, $sentences)))->toBe([]);
});

it('has no substance that the second reader did not find, at the same place of the law', function (): void {
    /** @var array{items: list<array{class: string, item: int, names: array<string, list<string>>}>} $ours */
    $ours = require database_path('data/never-remote.php');
    $theirs = [];
    foreach (secondReading() as $row) {
        $theirs[$row['class'].' '.$row['item']][] = $row['name'];
    }
    $alone = [];
    foreach ($ours['items'] as $item) {
        $place = $item['class'].' '.$item['item'];
        foreach ($item['names'] as $name => $others) {
            $stands = false;
            foreach ([(string) $name, ...$others] as $one) {
                $stands = $stands || in_array($one, $theirs[$place] ?? [], true)
                    || DB::scalar('SELECT bool_or(rx_holds(t, ?)) FROM jsonb_array_elements_text(?::jsonb) AS t', [$one, json_encode($theirs[$place] ?? [])]) === true;
            }
            if (! $stands) {
                $alone[] = "{$place}: {$name}";
            }
        }
    }

    expect($alone)->toBe([]);
});

// From the side of the doctor: the right name of what the law prints wrongly, the British and the American name, and the salts.
const NAMES_A_DOCTOR_WRITES = [
    'alfentanil', 'chlorocodide', 'etorphine', 'hydromorphone', 'acetorphine', 'methamphetamine', 'metamfetamine', 'meperidine', 'pethidine', 'naltrexone', 'naloxone',
    'psilocin', 'psilocybin', 'piperidine', 'pseudoephedrine', 'gamma-hydroxybutyric acid', 'sodium oxybate', 'noscapine', 'pentazocine', 'norcodeine', 'papaverine',
    'papaveretum', 'proheptazine', 'etryptamine', 'methylphenidate', 'tetrahydrocannabinol', 'phenobarbitone', 'phenobarbital', 'secobarbitone', 'amylobarbitone',
    'pentobarbitone', 'amfetamine', 'dexamfetamine', 'dextroamphetamine', 'diamorphine', 'diethylpropion', 'propoxyphene', 'ergonovine', 'phenylpropanolamine', 'demerol',
    'morphine sulfate', 'morphine sulphate', 'codeine phosphate', 'fentanyl citrate', 'pethidine hydrochloride', 'pethidine hcl', 'tramadol hydrochloride', 'ketamine hydrochloride',
    'buprenorphine hydrochloride', 'midazolam maleate', 'phenobarbital sodium', 'pseudoephedrine sulfate', 'ergometrine maleate', 'zolpidem tartrate', 'tapentadol hydrochloride',
];

it('forbids the names a doctor writes', function (): void {
    expect(array_values(array_filter(NAMES_A_DOCTOR_WRITES, static fn (string $name): bool => forbiddenIn($name) === null)))->toBe([]);
});

it('leaves ordinary medicines alone whose names only look alike', function (): void {
    $harmless = ['paracetamol', 'caffeine', 'paracetamol caffeine', 'ergocalciferol', 'domperidone', 'dextromethorphan', 'cetyl alcohol', 'benzyl alcohol', 'ethanol',
        'metformin', 'codergocrine', 'potassium chloride', 'chlorhexidine', 'salbutamol', 'diclofenac', 'nicotine', 'loperamide', 'pregabalin'];

    expect(array_values(array_filter($harmless, static fn (string $name): bool => forbiddenIn($name) !== null)))->toBe([]);
});

it('stops such a name as the brand of a typed line', function (string $name): void {
    RxFixtures::boot();
    RxFixtures::rules(['paracetamol']);
    $version = RxFixtures::draft(RxFixtures::ended());
    RxFixtures::typed($version, mb_strtoupper($name), 'paracetamol');

    expect(RxFixtures::check($version)->stops())->not->toBe([]);
})->with(['meperidine', 'metamfetamine', 'methylphenidate', 'morphine sulfate', 'codeine phosphate', 'fentanyl citrate', 'alfentanil', 'diamorphine']);

it('shows the second person that a new content holds a forbidden name', function (string $name): void {
    RxFixtures::boot();
    $question = app(AskAboutContent::class)->handle(User::factory()->kind('staff')->create(), 'new_content', $name, null, null, 'For a test', 'A book');

    expect($question->holds_forbidden_name)->toBeTrue()->and(DB::table('ingredients')->where('name', $name)->exists())->toBeFalse();
})->with(['fentanyl citrate', 'midazolam maleate', 'ergometrine maleate']);
