<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Values;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Models\User;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\ObservationType;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\ShownValue;
use App\Modules\Vault\Support\ValueSource;
use App\Modules\Vault\Support\VaultAccess;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The values of a person for one reader (plan-WP-18 decision 29): the latest of each kind, one kind through time, those of one paper. */
final readonly class ListValues
{
    /** More numbers than a paper holds; the page of a paper is no list. */
    private const int OF_PAPER = 100;

    public function __construct(private VaultAccess $access, private PrivacyFilter $privacy) {}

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
     * The numbers of a paper for a reader of the patient's side. One number can be hidden while the paper is open, and nothing says so.
     *
     * @return list<ShownValue>
     */
    public function ofPaper(User $viewer, VaultItem $paper): array
    {
        return self::numbersOf($this->access->values($viewer, $paper->person_id), $paper);
    }

    /**
     * The same for a doctor whom a share or a consult lets read the paper: the caller has asked for that. The family's query would give
     * them nothing at all, because a doctor has no basis in PersonAccess.
     *
     * @return list<ShownValue>
     */
    public function ofPaperForDoctor(User $doctor, VaultItem $paper): array
    {
        return self::numbersOf(Observation::query()->whereNull('observations.deleted_at')->where('observations.person_id', $paper->person_id)
            ->whereNotIn('observations.id', $this->privacy->hiddenFromDoctor($doctor->id, $paper->person_id, HiddenItemType::Observation)), $paper);
    }

    /**
     * @param  Builder<Observation>  $seen
     * @return list<ShownValue>
     */
    private static function numbersOf(Builder $seen, VaultItem $paper): array
    {
        return ShownValue::of($seen->where('observations.vault_item_id', $paper->id)->orderByDesc('observations.observed_at')->orderBy('observations.id')->limit(self::OF_PAPER)->get());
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
