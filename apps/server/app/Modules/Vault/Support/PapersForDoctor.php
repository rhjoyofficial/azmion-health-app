<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Models\User;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Policies\VaultItemPolicy;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The earlier prescriptions in the records of a patient that a doctor can open now, for "the doctor has seen an earlier prescription"
 * (plan-WP-17 decision 12), as plain values: only the Vault module uses its own models. A hidden one is simply not there, and nothing
 * says so.
 */
final readonly class PapersForDoctor
{
    private const int MOST = 20;

    public function __construct(private DoctorShares $shares, private VaultItemPolicy $policy) {}

    /** @return list<array{id: string, title: string, on: string, url: string}> the newest first */
    public function prescriptionsOf(User $doctor, string $personId): array
    {
        /** @var Collection<int, VaultItem> $papers */
        $papers = VaultItem::query()->where('vault_items.person_id', $personId)->where('vault_items.status', 'active')
            ->where('vault_items.kind', VaultItemKind::Prescription->value)->whereNull('vault_items.prescription_version_id')
            ->whereRaw(DoctorShares::liveSql('vault_items.person_id', 'vault_items.id'), $this->shares->liveValues($doctor))
            ->withoutHiddenFor($doctor, $personId)
            ->orderByDesc('occurred_on')->orderByDesc('id')->limit(self::MOST)->get();

        return array_values($papers->map(static fn (VaultItem $paper): array => [
            'id' => $paper->id, 'title' => $paper->title, 'on' => $paper->occurred_on->format('Y-m-d'),
            'url' => "/console/shared-records/{$personId}/items/{$paper->id}",
        ])->all());
    }

    /** May this doctor open this paper of this patient now? */
    public function mayOpen(User $doctor, string $personId, string $paperId): bool
    {
        $paper = Str::isUuid($paperId) ? VaultItem::query()->whereKey($paperId)->where('person_id', $personId)->first() : null;

        return $paper !== null && $this->policy->viewAsDoctor($doctor, $paper)->allowed();
    }
}
