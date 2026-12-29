<?php

declare(strict_types=1);

use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\IngredientDecision;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Tests\Support\AccessFixtures;
use Tests\Support\RxFixtures;

/*
 * The contents of medicines in the office (plan-WP-17 decision 10 and "Routes"): who may come in, what goes along when something is
 * forbidden, and that only another person makes the list weaker.
 */

beforeEach(function (): void {
    $this->withoutVite(); // no build is needed: here the props are what counts
    $this->clock = RxFixtures::bootWithRoles();
    [$this->alpha] = IngredientFactory::named('alphadol');
    [$this->salt] = IngredientFactory::named('alphadol sulphate');
    $this->person = AccessFixtures::actor(['ML']);
    $this->question = ['kind' => 'other_name', 'ingredientId' => $this->alpha, 'name' => 'Alfadol', 'source' => 'A book, page 12', 'reason' => 'The British spelling of it'];
});

it('lets in only who may change the rules of medicines, and asks the second step before a question and an answer', function (): void {
    $this->get('/admin/contents')->assertOk();
    foreach (['OPS', 'FIN'] as $role) {
        AccessFixtures::actor([$role]);
        $this->get('/admin/contents')->assertForbidden();
        $this->post("/admin/contents/{$this->alpha}/forbid", ['source' => 'A letter', 'reason' => 'The law has changed'])->assertForbidden();
        $this->post('/admin/content-questions', $this->question)->assertForbidden();
    }
    AccessFixtures::actor(['ML'], stepUp: false);
    $this->postJson('/admin/content-questions', $this->question)->assertForbidden();
    expect(IngredientDecision::query()->count())->toBe(0)->and(Ingredient::query()->findOrFail($this->alpha)->never_remote)->toBeFalse();
});

it('shows the list in pages, finds a content by another name, and says what goes along', function (): void {
    $this->post('/admin/content-questions', [...$this->question, 'name' => 'Zetamol'])->assertStatus(303);
    AccessFixtures::actor(['ML']);
    $this->post('/admin/content-questions/'.IngredientDecision::query()->sole()->id.'/answer', ['answer' => 'yes', 'reason' => 'It stands in the same book'])->assertStatus(303);

    $this->get('/admin/contents?limit=1')->assertInertia(fn (Page $page) => $page->component('admin/contents/index')->has('contents.data', 1)->where('contents.meta.limit', 1)->where('opened', null)->where('signingWaitsFor', []));
    $this->get('/admin/contents?filter[q]=zetam')->assertInertia(fn (Page $page) => $page->has('contents.data', 1)->where('contents.data.0.name', 'alphadol')->where('contents.data.0.otherNames', ['zetamol']));
    $this->get('/admin/contents?filter[never]=yes&filter[q]=alphadol')->assertInertia(fn (Page $page) => $page->has('contents.data', 0));
    $this->get("/admin/contents?open={$this->alpha}")->assertInertia(fn (Page $page) => $page->where('opened.goesAlong', ['alphadol sulphate']));
    $this->get('/admin/contents?open=nonsense')->assertInertia(fn (Page $page) => $page->where('opened', null));
});

it('forbids at once, with what holds the name, and a second press changes nothing', function (): void {
    $body = ['source' => 'S.R.O. of the test', 'reason' => 'The law has changed today'];
    $this->post("/admin/contents/{$this->alpha}/forbid", $body)->assertStatus(303);
    $this->post("/admin/contents/{$this->alpha}/forbid", $body)->assertStatus(303);

    expect(Ingredient::query()->whereIn('id', [$this->alpha, $this->salt])->where('never_remote', true)->pluck('never_remote_source')->all())->toBe(['S.R.O. of the test', 'S.R.O. of the test'])
        ->and(DB::table('audit_logs')->where('action', 'content.forbidden')->whereIn('subject_id', [$this->alpha, $this->salt])->count())->toBe(2);
});

it('changes nothing until another person says yes, and the same person cannot', function (): void {
    $this->post('/admin/content-questions', $this->question)->assertStatus(303);
    $this->post('/admin/content-questions', $this->question)->assertStatus(303);
    $question = IngredientDecision::query()->sole();
    $this->get('/admin/contents')->assertInertia(fn (Page $page) => $page->has('questions', 1)->where('questions.0.mine', true)->where('questions.0.content', 'alphadol')->where('moreQuestions', false));

    $answer = ['answer' => 'yes', 'reason' => 'It stands in the same book'];
    $this->postJson("/admin/content-questions/{$question->id}/answer", $answer)->assertForbidden()->assertJsonPath('code', 'second_person');
    expect(DB::table('ingredient_names')->where('name', 'alfadol')->exists())->toBeFalse();

    AccessFixtures::actor(['ML']);
    $this->get('/admin/contents')->assertInertia(fn (Page $page) => $page->where('questions.0.mine', false));
    $this->post("/admin/content-questions/{$question->id}/answer", $answer)->assertStatus(303);
    expect(DB::table('ingredient_names')->where('name', 'alfadol')->value('ingredient_id'))->toBe($this->alpha);
    $this->postJson("/admin/content-questions/{$question->id}/answer", $answer)->assertStatus(409)->assertJsonPath('code', 'answered_already');
});

it('refuses a question whose fields do not belong to its kind', function (array $over, string $field): void {
    $this->postJson('/admin/content-questions', [...$this->question, ...$over])->assertStatus(422)->assertJsonValidationErrors($field);
    expect(IngredientDecision::query()->count())->toBe(0);
})->with([
    'a kind we do not have' => [['kind' => 'allow_everything'], 'kind'],
    'a new content for an old one' => [['kind' => 'new_content'], 'ingredientId'],
    'another name without a name' => [['name' => null], 'name'],
    'a name in Bangla letters' => [['name' => 'আলফা'], 'name'],
    'a group for another name' => [['group' => 'penicillins'], 'group'],
    'to allow with a name' => [['kind' => 'take_off'], 'name'],
    'no place where it stands' => [['source' => ''], 'source'],
    'a content we do not have' => [['ingredientId' => '01890000-0000-7000-8000-000000000000'], 'ingredientId'],
]);
