<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Values;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Models\User;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\ObservationType;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\ShownValue;
use App\Modules\Vault\Support\ValueSource;
use App\Modules\Vault\Support\VaultAccess;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The values of a person for one reader (plan-WP-18 decision 29): the latest of each kind, one kind through time, those of one paper. */
final readonly class ListValues
{
    /** More numbers than a paper holds; the page of a paper is no list. */
    private const int OF_PAPER = 100;

    public function __construct(private VaultAccess $access) {}

    /** @return list<ShownValue> one row for each kind and unit, in the order of the form */
    public function latest(User $viewer, string $personId): array
    {
        $rows = $this->access->values($viewer, $personId)->selectRaw('DISTINCT ON (observations.code, observations.unit) observations.*')
            ->orderBy('observations.code')->orderBy('observations.unit')->orderByDesc('observations.observed_at')->orderByDesc('observations.id')->get();
        $order = array_flip(ObservationType::query()->orderBy('sort_order')->orderBy('id')->pluck('code')->unique()->values()->all());

        return ShownValue::of($rows->sortBy(fn (Observation $row): int => $order[$row->code] ?? PHP_INT_MAX));
    }

    /**
     * Newest first.
     *
     * @param  string|null  $code  one kind; null: all of them, for the app
     * @return Paginated<Observation>
     */
    public function history(User $viewer, string $personId, ListQuery $list, ?string $code = null): Paginated
    {
        if ($code !== null && ! ObservationType::query()->where('code', $code)->exists()) {
            throw new NotFoundHttpException;
        }

        return $list->defaultSort('-observed_at')->cursor($this->access->values($viewer, $personId)->when($code !== null, fn ($values) => $values->where('observations.code', $code)));
    }

    /**
     * Whoever may read the paper may read its numbers: the caller has asked.
     *
     * @return list<ShownValue>
     */
    public function ofPaper(VaultItem $paper): array
    {
        return ShownValue::of(Observation::query()->where('vault_item_id', $paper->id)->whereNull('deleted_at')->orderByDesc('observed_at')->orderBy('id')->limit(self::OF_PAPER)->get());
    }

    public function nameOf(string $code): string
    {
        return ObservationType::query()->where('code', $code)->orderByDesc('is_active')->orderBy('id')->firstOrFail()->label(app()->getLocale());
    }

    /** @return list<ObservationType> what may be typed, in the order of the form */
    public function kinds(): array
    {
        return array_values(ObservationType::query()->active()->get()->all());
    }

    /** @return list<ObservationType> */
    public function kindsFor(ValueSource $source): array
    {
        return array_values(array_filter($this->kinds(), fn (ObservationType $type): bool => $source->takes($type->value_group)));
    }
}
