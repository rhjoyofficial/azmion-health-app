<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Prescriptions\Actions\Medicines\LoadMedicineList;
use App\Modules\Prescriptions\Actions\Medicines\LoadPairs;
use App\Modules\Prescriptions\Actions\Medicines\PublishMedicineList;
use App\Modules\Prescriptions\Actions\Medicines\SearchMedicines;
use App\Modules\Prescriptions\Models\IngredientDecision;
use App\Modules\Prescriptions\Models\Medicine;
use App\Modules\Prescriptions\Models\MedicineImportBatch;
use App\Modules\Prescriptions\Models\MedicineInteraction;
use App\Modules\Prescriptions\Support\RxProblem;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Tests\Support\RxFixtures;

/*
 * The medicine list and the pairs from outside (plan-WP-17 decisions 10, 14 and 17): read whole or not at all, brought by one person and
 * put in use by another, and what a doctor finds in it.
 */

beforeEach(function (): void {
    $this->clock = RxFixtures::bootWithRoles();
    IngredientFactory::named('paracetamol, caffeine, ibuprofen, warfarin');
    [$this->one, $this->two] = User::factory()->kind('staff')->count(2)->create()->all();
    $this->file = function (array $lines, array $columns = LoadMedicineList::COLUMNS): string {
        $path = tempnam(sys_get_temp_dir(), 'rx');
        file_put_contents($path, "\u{FEFF}".implode("\n", [implode(',', $columns), ...$lines])."\n");

        return $path;
    };
    $this->load = fn (string ...$lines): array => app(LoadMedicineList::class)->handle($this->one, ($this->file)($lines), 'dgda');
    $this->publish = fn (MedicineImportBatch $batch, ?User $by = null): MedicineImportBatch => app(PublishMedicineList::class)->handle($by ?? $this->two, $batch->id, 'Checked against the paper list');
    $this->found = fn (string $words): array => array_column(app(SearchMedicines::class)->handle($words)['medicines'], 'name');
});

it('loads a list that nobody can find until another person publishes it', function (): void {
    $done = ($this->load)('Napa,Paracetamol,500 mg,Tablet,Maker One,123', 'Napa Extra,Paracetamol + Caffeine,500 mg + 65 mg,Tablet,Maker One,124');

    expect($done['wrong'])->toBe([])->and($done['new'])->toBe(2)->and(($this->found)('napa'))->toBe([])
        ->and(fn () => ($this->publish)($done['batch'], $this->one))->toThrow(RxProblem::class, 'second_person');

    ($this->publish)($done['batch']);
    expect(($this->found)('napa'))->toBe(['NAPA', 'NAPA EXTRA'])
        ->and(Medicine::query()->where('brand_name', 'Napa Extra')->sole()->ingredients()->count())->toBe(2)
        ->and(DB::table('medicine_ingredients as x')->join('ingredients as i', 'i.id', '=', 'x.ingredient_id')->where('i.name', 'caffeine')->value('x.strength'))->toBe('65 mg')
        ->and(fn () => ($this->publish)($done['batch']))->toThrow(RxProblem::class, 'list_not_loaded');
});

it('keeps the id of a medicine that stands in the next list too, and hides the one that does not', function (): void {
    ($this->publish)(($this->load)('Napa,paracetamol,500 mg,tablet,Maker One,123', 'Brufen,ibuprofen,400 mg,tablet,Maker Two,')['batch']);
    $id = Medicine::query()->where('brand_name', 'Napa')->value('id');

    $next = ($this->load)('Napa,paracetamol,500 mg,tablet,Maker One,123', 'Napa,paracetamol,665 mg,tablet,Maker One,125');
    expect($next['new'])->toBe(1)->and(($this->found)('brufen'))->toBe(['BRUFEN']);
    ($this->publish)($next['batch']);

    expect(($this->found)('napa'))->toBe(['NAPA', 'NAPA'])->and(($this->found)('brufen'))->toBe([])
        ->and(Medicine::query()->where('brand_name', 'Napa')->where('strength', '500 mg')->sole()->id)->toBe($id)
        ->and(MedicineImportBatch::query()->pluck('status')->countBy()->all())->toEqual(['active' => 1, 'replaced' => 1]);
});

it('makes a question of every unknown content and loads nothing', function (): void {
    $done = ($this->load)('Napa,paracetamol,500 mg,tablet,,', 'Newo,novumab,10 mg,injection,,', 'Newo Plus,novumab + codeine phosphate X,,injection,,');

    expect($done['batch'])->toBeNull()->and($done['asked'])->toBe(['novumab', 'codeine phosphate x'])
        ->and(MedicineImportBatch::query()->count())->toBe(0)
        ->and(IngredientDecision::query()->where('kind', 'new_content')->orderBy('name')->pluck('holds_forbidden_name', 'name')->all())->toBe(['codeine phosphate x' => true, 'novumab' => false]);
});

it('says every wrong line and loads nothing', function (string $line, string $why): void {
    $done = ($this->load)('Napa,paracetamol,500 mg,tablet,,', $line);

    expect($done['batch'])->toBeNull()->and($done['wrong'])->toBe(["line 3: {$why}"])->and(Medicine::query()->count())->toBe(0);
})->with([
    'no contents' => ['Napa,,500 mg,tablet,,', 'has no contents'],
    'too few cells' => ['Napa,paracetamol', 'has 2 cells instead of 6'],
    'twice' => ['Napa,Paracetamol,500 mg,Tablet,,', 'stands twice, first in line 2'],
    'one content twice' => ['Napa X,paracetamol + paracetamol,,tablet,,', 'contents must be different names with a + between them'],
]);

it('refuses a file with other columns', function (): void {
    expect(app(LoadMedicineList::class)->handle($this->one, ($this->file)(['Napa,x'], ['brand', 'contents']), 'dgda')['wrong'][0])->toStartWith('line 1: the columns must be brand_name,');
});

it('shows what looks alike with other contents, and what is never written', function (): void {
    IngredientFactory::named('codeine');
    ($this->publish)(($this->load)('Lorix,paracetamol,,tablet,,', 'Loric,ibuprofen,,tablet,,', 'Codex,codeine,,syrup,,')['batch']);

    $hits = app(SearchMedicines::class)->handle('lorix')['medicines'];
    expect($hits)->toHaveCount(1)->and($hits[0]['looksLike'])->toBe(['Loric'])->and($hits[0]['never'])->toBeFalse()
        ->and(app(SearchMedicines::class)->handle('codex')['medicines'][0]['never'])->toBeTrue()
        ->and(app(SearchMedicines::class)->handle('l'))->toBe(['medicines' => [], 'contents' => []])
        ->and(($this->found)('100%'))->toBe([]);
});

it('takes pairs of two people, ends a changed one and leaves the same one alone', function (): void {
    $load = fn (string $severity): array => app(LoadPairs::class)->handle($this->one, $this->two, ($this->file)(["Warfarin,ibuprofen,{$severity},They bleed."], LoadPairs::COLUMNS));

    expect($load('major'))->toBe(['new' => 1, 'changed' => 0, 'same' => 0, 'wrong' => []])
        ->and($load('major')['same'])->toBe(1)->and($load('moderate')['changed'])->toBe(1)
        ->and(MedicineInteraction::query()->whereNull('ended_by')->sole()->only(['generic_a', 'generic_b', 'severity']))->toBe(['generic_a' => 'ibuprofen', 'generic_b' => 'warfarin', 'severity' => 'moderate'])
        ->and(fn () => app(LoadPairs::class)->handle($this->one, $this->one, ($this->file)([], LoadPairs::COLUMNS)))->toThrow(RxProblem::class, 'second_person')
        ->and($load('deadly')['wrong'])->toBe(['line 2: severity must be one of minor, moderate, major']);
});

it('works from the command line, for a person who may edit the lists only', function (): void {
    $path = ($this->file)(['Napa,paracetamol,500 mg,tablet,,']);
    $this->artisan('medicines:import', ['file' => $path, '--source' => 'dgda', '--by' => $this->one->email])->expectsOutputToContain('no active staff account that may edit')->assertExitCode(2);
    $this->artisan('medicines:import', ['file' => $path, '--source' => 'paper', '--by' => $this->one->email])->assertExitCode(2);
    expect(MedicineImportBatch::query()->count())->toBe(0);
});
