<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Support;

use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Ui\Contracts\AuditActorLabels;
use App\Models\User;
use App\Modules\Prescriptions\Actions\Medicines\ForbidContent;
use App\Modules\Prescriptions\Http\Controllers\Admin\ContentsController;
use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\IngredientDecision;
use App\Modules\Prescriptions\Models\IngredientGroup;
use App\Modules\Prescriptions\Support\SigningReady;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** What the page of the contents shows (plan-WP-17 decision 10). Contents only, no patient and no prescription. */
final readonly class ContentsPage
{
    /** Questions wait for a person: more than this and somebody has not looked for weeks. */
    private const int QUESTIONS = 50;

    public function __construct(private ForbidContent $forbid, private AuditActorLabels $people, private SigningReady $signing) {}

    /** @return array<string, mixed> */
    public function props(User $viewer, ListQuery $list, mixed $open): array
    {
        return [
            'contents' => fn () => $this->contents($list),
            'questions' => fn (): array => $this->questions($viewer),
            'moreQuestions' => fn (): bool => IngredientDecision::query()->whereNull('answer')->count() > self::QUESTIONS,
            'opened' => fn (): ?array => $this->opened($open),
            // Which condition keeps the doctors from signing on this website; empty when they can.
            'signingWaitsFor' => $this->signing->missing(),
            'actions' => ['ask' => PublicUrl::to('/admin/content-questions')],
        ];
    }

    /** @return array<string, mixed> */
    private function contents(ListQuery $list): array
    {
        $page = $list->filters([
            'q' => static function (Builder $contents, string $words): void {
                $like = '%'.addcslashes(mb_strtolower(trim($words)), '%_\\').'%';
                $contents->where(static fn (Builder $q) => $q->where('name', 'like', $like)
                    ->orWhereIn('id', DB::table('ingredient_names')->where('name', 'like', $like)->select('ingredient_id')));
            },
            'never' => static fn (Builder $contents, string $value) => $contents->where('never_remote', $value === 'yes'),
        ])->sorts()->defaultSort('name')->pages(Ingredient::query());
        $ids = array_map(static fn (Ingredient $one): string => $one->id, $page->data);
        $names = DB::table('ingredient_names')->whereIn('ingredient_id', $ids)->orderBy('name')->get(['ingredient_id', 'name'])->groupBy('ingredient_id');
        $groups = IngredientGroup::query()->whereIn('ingredient_id', $ids)->whereNull('end_decision_id')->orderBy('group_name')->get(['ingredient_id', 'group_name'])->groupBy('ingredient_id');

        return $page->through(static fn (Ingredient $one): array => [
            'id' => $one->id,
            'name' => $one->name,
            'otherNames' => array_values(($names[$one->id] ?? collect())->pluck('name')->all()),
            'groups' => array_values(($groups[$one->id] ?? collect())->pluck('group_name')->all()),
            'neverRemote' => $one->never_remote,
            'source' => $one->never_remote_source,
            // The page says so before somebody asks to take it off: then the law must have changed.
            'ofTheLaw' => $one->law_group !== null,
            'openUrl' => PublicUrl::to(ContentsController::PAGE.'?open='.$one->id),
        ])->toArray();
    }

    /**
     * The content somebody wants to forbid, with everything that goes along because it holds its name.
     *
     * @return array{id: string, name: string, goesAlong: list<string>, forbidUrl: string}|null
     */
    private function opened(mixed $open): ?array
    {
        $one = is_string($open) && preg_match('/\A[0-9a-f-]{36}\z/', $open) === 1 ? Ingredient::query()->where('never_remote', false)->find($open) : null;

        return $one === null ? null : [
            'id' => $one->id,
            'name' => $one->name,
            'goesAlong' => array_map(static fn (Ingredient $holder): string => $holder->name, $this->forbid->goesAlong($one->id)),
            'forbidUrl' => PublicUrl::to(ContentsController::PAGE."/{$one->id}/forbid"),
        ];
    }

    /** @return list<array<string, mixed>> the oldest first */
    private function questions(User $viewer): array
    {
        $rows = IngredientDecision::query()->with('ingredient:id,name')->whereNull('answer')->orderBy('asked_at')->orderBy('id')->limit(self::QUESTIONS)->get()->all();
        $names = $this->people->labels(array_map(static fn (IngredientDecision $one): array => ['user_id' => $one->asked_by, 'role' => null], array_values($rows)));

        return array_map(static fn (IngredientDecision $one, ?string $asker): array => [
            'id' => $one->id,
            'kind' => $one->kind,
            'name' => $one->name,
            'content' => $one->ingredient?->name,
            'group' => $one->group_name,
            'holdsForbiddenName' => $one->holds_forbidden_name,
            'reason' => $one->reason,
            'source' => $one->source,
            'askedBy' => $asker,
            'askedAt' => $one->asked_at->toIso8601ZuluString(),
            'mine' => $one->asked_by === $viewer->id,
            'answerUrl' => PublicUrl::to("/admin/content-questions/{$one->id}/answer"),
        ], array_values($rows), $names);
    }
}
