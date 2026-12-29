<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\RuleSets\RuleSetKind;
use App\Models\User;
use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\IngredientDecision;
use App\Modules\Prescriptions\Models\IngredientGroup;
use App\Modules\Prescriptions\Models\Medicine;
use App\Modules\Prescriptions\Models\MedicineImportBatch;
use App\Modules\Prescriptions\Models\MedicineInteraction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\RuleSetFixtures;

/*
 * What the database itself holds about contents (plan-WP-17, migration 2026_12_29_017000): the names of the law are there and win,
 * two people for everything that makes a content free, medicines and pairs that never change.
 */

function lawContent(string $name): Ingredient
{
    return Ingredient::query()->where('name', $name)->firstOrFail();
}

/** Asks and has a second person say yes. */
function secondYes(array $question): IngredientDecision
{
    return IngredientDecision::factory()->answered()->create($question)->refresh();
}

describe('the names of the law', function (): void {
    it('puts them into every database, with their other spellings', function (string $name): void {
        $id = Ingredient::query()->where('name', $name)->value('id') ?? DB::table('ingredient_names')->where('name', $name)->value('ingredient_id');

        expect($id)->not->toBeNull()
            ->and(Ingredient::query()->findOrFail($id)->never_remote)->toBeTrue()
            ->and(Ingredient::query()->findOrFail($id)->never_remote_source)->not->toBeEmpty();
    })->with(['morphine', 'codeine', 'diazepam', 'pethidine', 'tapentadol', 'clonazepam', 'pseudoephedrine', 'noscapine', 'naloxone']);

    it('does not forbid a name that stands under a condition', function (): void {
        expect(Ingredient::query()->where('name', 'caffeine')->exists())->toBeFalse();
    });

    it('takes one name for one content', function (string $name, string $constraint): void {
        schemaRefuses(fn () => Ingredient::factory()->create(['name' => $name]), $constraint);
    })->with([
        'plus' => ['paracetamol + ibuprofen', 'ingredients_name_check'],
        'comma' => ['paracetamol,ibuprofen', 'ingredients_name_check'],
        'slash' => ['paracetamol/ibuprofen', 'ingredients_name_check'],
        'and' => ['paracetamol and ibuprofen', 'ingredients_name_check'],
        'capitals' => ['Paracetamol', 'ingredients_name_check'],
        'two blanks' => ['calcium  carbonate', 'ingredients_name_check'],
        'a salt of a forbidden one, marked as a sample' => ['codeine sulphate tablets', 'holds the forbidden name'],
        'a forbidden one again' => ['morphine', 'holds the forbidden name morphine'],
    ]);
});

describe('two people', function (): void {
    it('refuses a new free content and a new free name without the second yes', function (): void {
        $content = Ingredient::factory()->create();

        schemaRefuses(fn () => Ingredient::factory()->create(['is_sample' => false]), 'this needs the yes of a second person');
        schemaRefuses(fn () => DB::table('ingredient_names')->insert(['name' => 'xyzol', 'ingredient_id' => $content->id]), 'this needs the yes of a second person');
        schemaAccepts(fn () => Ingredient::factory()->create(['name' => 'newdrug', 'is_sample' => false, 'decision_id' => secondYes(['name' => 'newdrug'])->id]));
        schemaRefuses(fn () => Ingredient::factory()->create(['name' => 'otherdrug', 'is_sample' => false, 'decision_id' => secondYes(['name' => 'thirddrug'])->id]), 'this needs the yes of a second person');
    });

    it('lets one person add a name to something forbidden, never to something free that would hide it', function (): void {
        schemaAccepts(fn () => DB::table('ingredient_names')->insert(['name' => 'morphia', 'ingredient_id' => lawContent('morphine')->id]));
        $free = Ingredient::factory()->create();
        schemaRefuses(fn () => DB::table('ingredient_names')->insert([
            'name' => 'morphine drops', 'ingredient_id' => $free->id, 'decision_id' => secondYes(['kind' => 'other_name', 'name' => 'morphine drops', 'ingredient_id' => $free->id])->id,
        ]), 'holds the forbidden name');
        schemaRefuses(fn () => DB::table('ingredient_names')->insert(['name' => 'morphine', 'ingredient_id' => $free->id]), 'is a content itself');
    });

    it('takes a name off the list only with a yes, and one yes serves once for ever', function (): void {
        $morphine = lawContent('morphine');
        $off = ['never_remote' => false, 'never_remote_source' => null, 'law_group' => null];
        schemaRefuses(fn () => DB::table('ingredients')->where('id', $morphine->id)->update($off), 'this needs the yes of a second person');

        $open = IngredientDecision::factory()->create(['kind' => 'take_off', 'name' => null, 'ingredient_id' => $morphine->id]);
        schemaRefuses(fn () => DB::table('ingredients')->where('id', $morphine->id)->update([...$off, 'decision_id' => $open->id]), 'this needs the yes of a second person');

        $yes = secondYes(['kind' => 'take_off', 'name' => null, 'ingredient_id' => $morphine->id]);
        schemaRefuses(fn () => DB::table('ingredients')->where('id', lawContent('codeine')->id)->update([...$off, 'decision_id' => $yes->id]), 'this needs the yes of a second person');
        schemaAccepts(fn () => DB::table('ingredients')->where('id', $morphine->id)->update([...$off, 'decision_id' => $yes->id]));
        expect($yes->fresh()?->used_at)->not->toBeNull();

        // Back on the list by one person, and the old yes does not open it again.
        schemaAccepts(fn () => DB::table('ingredients')->where('id', $morphine->id)->update(['never_remote' => true, 'never_remote_source' => 'again']));
        schemaRefuses(fn () => DB::table('ingredients')->where('id', $morphine->id)->update([...$off, 'decision_id' => $yes->id]), 'this yes was used already');
    });

    it('refuses the answer of the one who asked, also with a second login', function (): void {
        $question = IngredientDecision::factory()->create();
        $asker = User::query()->findOrFail($question->asked_by);
        $answer = fn (string $by): array => ['answer' => 'yes', 'decided_at' => CarbonImmutable::now(), 'decided_by' => $by];
        schemaRefuses(fn () => DB::table('ingredient_decisions')->where('id', $question->id)->update($answer($asker->id)), 'ingredient_decisions_two_people_check');
        // The same person as staff and as a patient: two logins with one phone number.
        $twin = User::factory()->kind('patient')->create();
        $phone = ['phone_enc' => '+8801712345678', 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801712345678')];
        $asker->forceFill($phone)->save();
        $twin->forceFill($phone)->save();
        schemaRefuses(fn () => DB::table('ingredient_decisions')->where('id', $question->id)->update($answer($twin->id)), 'another login of the same person is no second person');
        schemaRefuses(fn () => IngredientDecision::factory()->create($answer(User::factory()->kind('staff')->create()->id)), 'a question is born without an answer');

        $answered = secondYes([]);
        schemaRefuses(fn () => DB::table('ingredient_decisions')->where('id', $answered->id)->update(['answer' => 'no']), 'its answer never changes');
        schemaRefuses(fn () => DB::table('ingredient_decisions')->where('id', $answered->id)->delete(), 'a question is never deleted');
        schemaRefuses(fn () => DB::table('ingredient_decisions')->where('id', $question->id)->update(['reason' => 'other']), 'only the answer is written');
    });

    it('forbids a name only when everything that holds it is forbidden first', function (): void {
        $salt = Ingredient::factory()->create(['name' => 'sampledrug hydrochloride']);
        $base = Ingredient::factory()->create(['name' => 'sampledrug']);
        $forbid = fn (Ingredient $content) => DB::table('ingredients')->where('id', $content->id)->update(['never_remote' => true, 'never_remote_source' => 'a new gazette']);

        schemaRefuses(fn () => $forbid($base), 'sampledrug hydrochloride holds this name and is still free');
        schemaAccepts(function () use ($forbid, $salt, $base): void {
            $forbid($salt);
            $forbid($base);
        });
        schemaRefuses(fn () => Ingredient::factory()->create(['name' => 'sampledrug sodium']), 'holds the forbidden name sampledrug');
    });

    it('keeps names and real rows for ever', function (): void {
        $content = Ingredient::factory()->create(['name' => 'fixed name']);
        schemaRefuses(fn () => $content->update(['name' => 'another']), 'the name never changes');
        schemaRefuses(fn () => lawContent('morphine')->delete(), 'never deleted');
        schemaAccepts(fn () => $content->fresh()?->delete());
        schemaRefuses(fn () => DB::statement('TRUNCATE ingredients CASCADE'), 'TRUNCATE refused');
    });

    it('takes a content into a group and out of it with two people each time', function (): void {
        $content = Ingredient::factory()->create();
        $member = ['group_name' => 'nsaid', 'ingredient_id' => $content->id, 'is_sample' => false];
        schemaRefuses(fn () => IngredientGroup::factory()->create($member), 'this needs the yes of a second person');

        $in = secondYes(['kind' => 'group_add', 'name' => null, 'ingredient_id' => $content->id, 'group_name' => 'nsaid']);
        $row = IngredientGroup::factory()->create([...$member, 'decision_id' => $in->id]);
        schemaRefuses(fn () => IngredientGroup::factory()->create([...$member, 'is_sample' => true]), 'ingredient_groups_live_unique');
        schemaRefuses(fn () => $row->fresh()?->delete(), 'a member is ended, not deleted');
        schemaRefuses(fn () => $row->fresh()?->update(['group_name' => 'other']), 'a member never changes');

        $out = secondYes(['kind' => 'group_end', 'name' => null, 'ingredient_id' => $content->id, 'group_name' => 'nsaid']);
        schemaAccepts(fn () => $row->fresh()?->update(['end_decision_id' => $out->id]));
        schemaRefuses(fn () => $row->fresh()?->update(['end_decision_id' => null]), 'a member never changes');
    });
});

describe('medicines', function (): void {
    it('never changes a medicine, only whether it is on the list', function (): void {
        $medicine = Medicine::factory()->create();

        schemaRefuses(fn () => DB::table('medicines')->where('id', $medicine->id)->update(['brand_name' => 'Other']), 'a medicine of the list never changes');
        schemaRefuses(fn () => DB::table('medicines')->where('id', $medicine->id)->update(['contents_closed_at' => null]), 'a medicine of the list never changes');
        schemaAccepts(fn () => DB::table('medicines')->where('id', $medicine->id)->update(['is_active' => false]));
        schemaAccepts(fn () => DB::table('medicines')->where('id', $medicine->id)->delete());
        schemaRefuses(fn () => Medicine::factory()->create(['is_sample' => false])->delete(), 'never deleted');
    });

    it('closes the contents once, never empty, and nothing changes afterwards', function (): void {
        $medicine = Medicine::factory()->create();
        $other = Ingredient::factory()->create();
        $row = fn () => DB::table('medicine_ingredients')->where('medicine_id', $medicine->id);

        schemaRefuses(fn () => DB::table('medicine_ingredients')->insert(['medicine_id' => $medicine->id, 'ingredient_id' => $other->id]), 'its contents never change');
        schemaRefuses(fn () => $row()->update(['strength' => '1 g']), 'its contents never change');
        schemaRefuses(fn () => $row()->delete(), 'its contents never change');

        $batch = MedicineImportBatch::factory()->create();
        $empty = ['brand_name' => 'Empty', 'generic_name' => 'x', 'form' => 'tablet', 'import_batch_id' => $batch->id];
        schemaRefuses(fn () => DB::table('medicines')->insert([...$empty, 'contents_closed_at' => CarbonImmutable::now()]), 'born with open contents');
        schemaRefuses(function () use ($empty): void {
            DB::table('medicines')->insert($empty);
            DB::table('medicines')->where('brand_name', 'Empty')->update(['contents_closed_at' => CarbonImmutable::now()]);
        }, 'has no contents');
    });

    it('refuses a list that would lose a medicine a rule in force names', function (): void {
        $medicine = Medicine::factory()->create();
        RuleSetFixtures::activeSet(RuleSetKind::MedicineRules, [['match_type' => 'medicine', 'generic_name' => null, 'medicine_id' => $medicine->id]]);
        $new = MedicineImportBatch::factory()->create();

        schemaRefuses(fn () => $new->update(['status' => 'active']), 'rules in force name medicines that would go: '.$medicine->brand_name);
        DB::table('medicine_batch_members')->insert(['batch_id' => $new->id, 'medicine_id' => $medicine->id]);
        schemaAccepts(fn () => $new->fresh()?->update(['status' => 'active']));
    });
});

describe('pairs', function (): void {
    it('needs two people for a real pair, in and out, and never changes', function (): void {
        [$first, $second, $third, $fourth] = User::factory()->kind('staff')->count(4)->create()->modelKeys();
        schemaRefuses(fn () => MedicineInteraction::factory()->create(['is_sample' => false]), 'medicine_interactions_two_people_check');
        schemaRefuses(fn () => MedicineInteraction::factory()->create(['is_sample' => false, 'entered_by' => $first, 'confirmed_by' => $first]), 'medicine_interactions_two_people_check');
        $pair = MedicineInteraction::factory()->create(['is_sample' => false, 'entered_by' => $first, 'confirmed_by' => $second, 'generic_a' => 'a-drug', 'generic_b' => 'b-drug']);

        schemaRefuses(fn () => $pair->fresh()?->update(['severity' => 'minor']), 'never changes, it is ended and written anew');
        schemaRefuses(fn () => $pair->fresh()?->update(['ended_by' => $third]), 'medicine_interactions_end_check');
        schemaRefuses(fn () => $pair->fresh()?->delete(), 'never deleted');
        schemaRefuses(fn () => MedicineInteraction::factory()->create(['generic_a' => 'a-drug', 'generic_b' => 'b-drug']), 'medicine_interactions_live_unique');
        schemaAccepts(fn () => $pair->fresh()?->update(['ended_by' => $third, 'end_confirmed_by' => $fourth]));
        schemaRefuses(fn () => $pair->fresh()?->update(['ended_by' => null, 'end_confirmed_by' => null]), 'never changes');
        schemaAccepts(fn () => MedicineInteraction::factory()->create(['generic_a' => 'a-drug', 'generic_b' => 'b-drug']));
    });
});

it('reads words as a person does: numbers and signs do not hide a name', function (string $text, string $part, bool $holds): void {
    expect((bool) DB::selectOne('SELECT rx_holds(?, ?) AS holds', [$text, $part])->holds)->toBe($holds);
})->with([
    ['DIAZEPAM5MG', 'diazepam', true], ['Codeine-Phosphate Syrup', 'codeine phosphate', true], ['PARACODEINE', 'codeine', false], ['Insulin Glargine Pen', 'insulin', true],
]);
