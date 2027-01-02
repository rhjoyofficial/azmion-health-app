<?php

declare(strict_types=1);

namespace App\Modules\Vault\Reads;

use App\Models\User;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonReads;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\ShownValue;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultPermissions;
use App\Modules\Vault\Support\VaultRight;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * The values of a person that came with a report, for the helper of the patients (FR-AIP-03, plan-WP-21 point 18). Who sees what is the rule of
 * the vault, asked at each reading; nothing of a report that its lab took back, and nothing measured at home.
 */
final readonly class OwnReportValues
{
    private const array SOURCES = ['report', 'ocr', 'partner_lab'];

    /** More kinds than a person has. A technical end. */
    private const int KINDS = 30;

    public function __construct(private VaultAccess $access, private PersonReads $reads) {}

    /** @return list<array{id: string, nameBn: string, nameEn: string, at: string}> the newest of each kind, the newest first */
    public function all(User $reader, string $personId): array
    {
        $newest = $this->seen($reader, $personId)->selectRaw('DISTINCT ON (observations.code, observations.unit) observations.id')
            ->orderBy('observations.code')->orderBy('observations.unit')->orderByDesc('observations.observed_at')->orderByDesc('observations.id');
        $rows = Observation::query()->whereIn('id', $newest)->orderByDesc('observed_at')->orderBy('code')->orderBy('id')->limit(self::KINDS)->get();

        return array_map(static fn (ShownValue $one): array => ['id' => $one->row->id, 'nameBn' => $one->name['bn'], 'nameEn' => $one->name['en'],
            'at' => $one->row->observed_at->toIso8601ZuluString()], $this->shown($reader, $personId, $rows));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, ShownValue> by id; missing: not there, not from a report, or this reader may not see it (any more)
     */
    public function of(User $reader, string $personId, array $ids): array
    {
        $ids = array_values(array_filter($ids, Str::isUuid(...)));
        $found = $ids === [] ? [] : $this->shown($reader, $personId, $this->seen($reader, $personId)->whereKey($ids)->get());

        return array_column(array_map(static fn (ShownValue $one): array => [$one->row->id, $one], $found), 1, 0);
    }

    /** @return Builder<Observation> */
    private function seen(User $reader, string $personId): Builder
    {
        return $this->access->values($reader, $personId)->unless(Gate::forUser($reader)->allows(VaultPermissions::READ), static fn (Builder $none) => $none->whereRaw('false'))
            ->whereIn('observations.source', self::SOURCES)
            ->whereNotIn('observations.id', Observation::query()->select('id')->where('person_id', $personId)
                ->whereIn('vault_item_id', VaultItem::query()->select('id')->where('person_id', $personId)->whereNotNull('withdrawn_at')));
    }

    /**
     * @param  iterable<Observation>  $rows
     * @return list<ShownValue>
     */
    private function shown(User $reader, string $personId, iterable $rows): array
    {
        $found = ShownValue::of($rows);
        $basis = $found === [] ? null : $this->access->basis($reader, $personId, VaultRight::Read);
        if ($basis instanceof PersonBasis) {
            $this->reads->wasRead($personId, $basis);
        }

        return $found;
    }
}
