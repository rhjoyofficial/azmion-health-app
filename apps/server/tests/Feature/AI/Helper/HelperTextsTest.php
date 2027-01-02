<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Prescriptions\Models\Ingredient;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\RuleDataFixtures;

/*
 * The approved texts of the patient helper (plan-WP-21 decisions 7 and 11), as the office writes them: the topics and what a medicine
 * is for. They go the way of all rule data; here stand only the rules of these two lists.
 */

beforeEach(function (): void {
    RuleDataFixtures::boot();
    RuleDataFixtures::signIn(RuleDataFixtures::staff(['ML']), stepUp: true);
    $this->rules = app(RuleSetService::class);
    $this->draft = fn (RuleSetKind $kind) => $this->rules->createDraft($kind, 'Texts', 'Test list');
    $this->refused = function (Closure $write): array {
        try {
            $write();
        } catch (ValidationException $refused) {
            return array_keys($refused->errors());
        }

        throw new RuntimeException('the write passed');
    };
});

it('keeps a topic with its phrases and the kind of doctor, and gives the cells back', function (): void {
    $heart = Speciality::factory()->create(['slug' => 'heart-care']);
    $draft = ($this->draft)(RuleSetKind::HelperTopics);
    $id = $this->rules->writeEntry($draft, null, RuleDataFixtures::validEntry(RuleSetKind::HelperTopics, ['phrases_en' => 'fever | | high temperature ', 'speciality' => 'heart-care']));

    $handler = $this->rules->entries(RuleSetKind::HelperTopics);
    expect(DB::table('helper_topics')->where('id', $id)->first(['speciality_id', 'phrases_en', 'sort']))->toEqual((object) ['speciality_id' => $heart->id, 'phrases_en' => '{fever,"high temperature"}', 'sort' => 1])
        ->and($handler->rows($draft)[0])->toMatchArray(['code' => 'fever', 'phrases_en' => 'fever | high temperature', 'speciality' => 'heart-care', 'source' => 'Test'])
        ->and(array_keys($handler->columnTypes()))->toBe($handler->columns())
        ->and($handler->ordered())->toBeTrue()
        ->and($handler->validateForPublish($draft))->toBe([]);
});

it('refuses a topic outside the rules, naming the field', function (array $values, string $field): void {
    $draft = ($this->draft)(RuleSetKind::HelperTopics);
    $this->rules->writeEntry($draft, null, RuleDataFixtures::validEntry(RuleSetKind::HelperTopics, ['code' => 'first']));
    expect(($this->refused)(fn () => $this->rules->writeEntry($draft, null, RuleDataFixtures::validEntry(RuleSetKind::HelperTopics, $values))))->toContain($field);
})->with([
    'a code twice' => [['code' => 'first'], 'code'],
    'a code with a space' => [['code' => 'high fever'], 'code'],
    'no Bangla text' => [['body_bn' => ' '], 'body_bn'],
    'a text without end' => [['body_en' => str_repeat('a', 4001)], 'body_en'],
    'no phrase in any language' => [['phrases_bn' => null, 'phrases_en' => ' | '], 'phrases_en'],
    'a kind of doctor that is not there' => [['speciality' => 'nobody'], 'speciality'],
    'no source' => [['source' => ''], 'source'],
]);

it('keeps what a medicine is for by its content, also when the office writes its other name', function (): void {
    $content = Ingredient::factory()->create(['name' => 'paracetamol']);
    DB::table('ingredient_names')->insert(['name' => 'acetaminophen', 'ingredient_id' => $content->id, 'is_sample' => true]);
    $draft = ($this->draft)(RuleSetKind::MedicineExplanations);
    $id = $this->rules->writeEntry($draft, null, RuleDataFixtures::validEntry(RuleSetKind::MedicineExplanations, ['content' => ' Acetaminophen ']));

    $handler = $this->rules->entries(RuleSetKind::MedicineExplanations);
    expect(DB::table('medicine_explanations')->where('id', $id)->value('ingredient_id'))->toBe($content->id)
        ->and($handler->rows($draft)[0])->toMatchArray(['content' => 'paracetamol', 'used_for_en' => 'Sample: what it is for.'])
        ->and(array_keys($handler->columnTypes()))->toBe($handler->columns())
        ->and($handler->ordered())->toBeFalse()
        ->and($handler->validateForPublish($draft))->toBe([]);
});

it('refuses an explanation outside the rules, naming the field', function (array $values, string $field): void {
    foreach (['paracetamol', 'cetirizine'] as $name) {
        Ingredient::factory()->create(['name' => $name]);
    }
    $draft = ($this->draft)(RuleSetKind::MedicineExplanations);
    $this->rules->writeEntry($draft, null, RuleDataFixtures::validEntry(RuleSetKind::MedicineExplanations));
    expect(($this->refused)(fn () => $this->rules->writeEntry($draft, null, RuleDataFixtures::validEntry(RuleSetKind::MedicineExplanations, $values))))->toContain($field);
})->with([
    'the same content twice' => [[], 'content'],
    'a content nobody knows' => [['content' => 'nokhoj'], 'content'],
    'no caution' => [['content' => 'cetirizine', 'cautions_bn' => null], 'cautions_bn'],
    'no source' => [['content' => 'cetirizine', 'source' => null], 'source'],
]);
