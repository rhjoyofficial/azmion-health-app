<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Prescriptions\Actions\Medicines\AnswerAboutContent;
use App\Modules\Prescriptions\Actions\Medicines\AskAboutContent;
use App\Modules\Prescriptions\Actions\Medicines\ForbidContent;
use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\IngredientDecision;
use App\Modules\Prescriptions\Support\RxProblem;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Tests\Support\RxFixtures;

/*
 * The list of contents (plan-WP-17 decision 10): one clinician forbids at once and takes every salt along; everything else needs a
 * second person, and a yes is used up by what it did.
 */

beforeEach(function (): void {
    $this->clock = RxFixtures::boot();
    [$this->one, $this->two] = User::factory()->kind('staff')->count(2)->create()->all();
    $this->ask = fn (string $kind, ?string $name = null, ?string $content = null, ?string $group = null): IngredientDecision => app(AskAboutContent::class)->handle($this->one, $kind, $name, $content, $group, 'For a test', 'A book');
    $this->answer = fn (IngredientDecision $question, bool $yes = true, ?User $by = null): IngredientDecision => app(AnswerAboutContent::class)->handle($by ?? $this->two, $question->id, $yes, 'Looked at');
    $this->refusal = function (Closure $do): string {
        try {
            $do();
        } catch (RxProblem $problem) {
            return $problem->problem;
        }

        return 'nothing';
    };
});

it('forbids a content together with every salt and other name that holds it', function (): void {
    IngredientFactory::named('alphadol, alphadol hydrochloride, deep alphadol hydrochloride, betadol');
    $id = (string) Ingredient::query()->where('name', 'alphadol')->value('id');

    expect(array_map(static fn (Ingredient $one): string => $one->name, app(ForbidContent::class)->goesAlong($id)))->toBe(['alphadol hydrochloride', 'deep alphadol hydrochloride']);
    $names = app(ForbidContent::class)->handle($this->one, $id, 'A new gazette', 'It is on the list now');

    expect($names)->toHaveCount(3)->and(end($names))->toBe('alphadol')
        ->and(Ingredient::query()->where('never_remote', false)->where('name', 'like', '%adol%')->pluck('name')->all())->toBe(['betadol'])
        ->and(DB::table('audit_logs')->where('action', 'content.forbidden')->count())->toBe(3)
        ->and(app(ForbidContent::class)->handle($this->one, $id, 'A new gazette', 'Once more'))->toBe([]);
});

it('changes nothing until another person says yes, and does it then', function (): void {
    $question = ($this->ask)('new_content', '  Gammacillin  Sodium ');
    expect(Ingredient::query()->where('name', 'gammacillin sodium')->exists())->toBeFalse()
        ->and(($this->ask)('new_content', 'gammacillin sodium')->id)->toBe($question->id)
        ->and(($this->refusal)(fn () => ($this->answer)($question, by: $this->one)))->toBe('second_person');

    ($this->answer)($question);
    $content = Ingredient::query()->where('name', 'gammacillin sodium')->sole();
    expect($content->decision_id)->toBe($question->id)->and($content->never_remote)->toBeFalse()
        ->and(($this->refusal)(fn () => ($this->answer)($question)))->toBe('answered_already');

    ($this->answer)(($this->ask)('other_name', 'gammacillin', $content->id));
    expect(DB::table('ingredient_names')->where('name', 'gammacillin')->value('ingredient_id'))->toBe($content->id)
        ->and(($this->refusal)(fn () => ($this->answer)(($this->ask)('new_content', 'gammacillin'))))->toBe('name_known');
});

it('does nothing after a no', function (): void {
    ($this->answer)(($this->ask)('new_content', 'gammacillin'), false);

    expect(Ingredient::query()->where('name', 'gammacillin')->exists())->toBeFalse();
});

it('takes a name off the list only with two people, and shows a new name that holds a forbidden one', function (): void {
    $codeine = Ingredient::query()->where('name', 'codeine')->sole();
    ($this->answer)(($this->ask)('take_off', content: $codeine->id));
    expect($codeine->refresh()->never_remote)->toBeFalse();

    expect(($this->ask)('new_content', 'diazepam rectal')->holds_forbidden_name)->toBeTrue()
        ->and(($this->ask)('new_content', 'gammacillin')->holds_forbidden_name)->toBeFalse();
});

it('puts a content into a group and out of it', function (): void {
    IngredientFactory::named('gammacillin');
    $id = (string) Ingredient::query()->where('name', 'gammacillin')->value('id');
    ($this->answer)(($this->ask)('group_add', content: $id, group: 'penicillins'));
    expect(DB::table('ingredient_groups')->where('ingredient_id', $id)->whereNull('end_decision_id')->value('group_name'))->toBe('penicillins');

    ($this->answer)(($this->ask)('group_end', content: $id, group: 'penicillins'));
    expect(DB::table('ingredient_groups')->where('ingredient_id', $id)->whereNull('end_decision_id')->exists())->toBeFalse();
});
