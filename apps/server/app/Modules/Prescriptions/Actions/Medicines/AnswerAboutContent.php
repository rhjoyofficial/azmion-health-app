<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Medicines;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\IngredientDecision;
use App\Modules\Prescriptions\Models\IngredientGroup;
use App\Modules\Prescriptions\Support\RxProblem;
use Illuminate\Support\Facades\DB;

/** The second person answers; a yes is carried out in the same transaction and is used up by it (plan-WP-17 decision 10). The database holds "another person". */
final class AnswerAboutContent
{
    public function __construct(private readonly StillSignedIn $signedIn, private readonly AuditLogger $audit, private readonly Clock $clock) {}

    /** @throws RxProblem second_person, answered_already, name_known */
    public function handle(User $by, string $questionId, bool $yes, string $reason): IngredientDecision
    {
        return DB::transaction(function () use ($by, $questionId, $yes, $reason): IngredientDecision {
            $this->signedIn->assert($by->id);
            DB::update('UPDATE ingredient_decisions SET updated_at = updated_at WHERE id = ? AND answer IS NULL', [$questionId]);
            $question = IngredientDecision::query()->findOrFail($questionId);
            if ($question->answer !== null) {
                throw new RxProblem('answered_already');
            }
            if ($question->asked_by === $by->id || DB::scalar('SELECT users_same_person(?, ?)', [$question->asked_by, $by->id]) === true) {
                throw new RxProblem('second_person', 403);
            }
            $question->update(['decided_by' => $by->id, 'decided_at' => $this->clock->now(), 'answer' => $yes ? 'yes' : 'no']);
            if ($yes) {
                $this->carryOut($question);
            }
            $this->audit->audit('content.answered', $question, after: ['kind' => $question->kind, 'name' => $question->name, 'group_name' => $question->group_name, 'answer' => $question->answer], reason: $reason);

            return $question->refresh();
        }, 3);
    }

    private function carryOut(IngredientDecision $question): void
    {
        if (in_array($question->kind, ['new_content', 'other_name'], true) && (Ingredient::query()->where('name', $question->name)->exists()
            || DB::table('ingredient_names')->where('name', $question->name)->exists())) {
            throw new RxProblem('name_known');
        }
        match ($question->kind) {
            'new_content' => Ingredient::query()->create(['name' => $question->name, 'decision_id' => $question->id]),
            'other_name' => DB::table('ingredient_names')->insert(['name' => $question->name, 'ingredient_id' => $question->ingredient_id, 'decision_id' => $question->id]),
            'take_off' => Ingredient::query()->findOrFail($question->ingredient_id)->update(['never_remote' => false, 'never_remote_source' => null, 'decision_id' => $question->id]),
            'group_add' => IngredientGroup::query()->create(['group_name' => $question->group_name, 'ingredient_id' => $question->ingredient_id, 'source' => $question->source, 'decision_id' => $question->id]),
            default => IngredientGroup::query()->where('group_name', $question->group_name)->where('ingredient_id', $question->ingredient_id)->whereNull('end_decision_id')->firstOrFail()
                ->update(['end_decision_id' => $question->id]),
        };
    }
}
