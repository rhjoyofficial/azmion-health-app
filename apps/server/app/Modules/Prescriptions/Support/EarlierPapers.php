<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Models\User;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\VaultItemKind;
use Illuminate\Support\Collection;

/**
 * The earlier prescriptions in the records of a patient that this doctor can open now, for "the doctor has seen an earlier prescription"
 * (plan-WP-17 decision 12). A hidden one is simply not there, and nothing says so.
 */
final readonly class EarlierPapers
{
    private const int MOST = 20;

    public function __construct(private DoctorShares $shares) {}

    /** @return list<array{id: string, title: string, on: string, url: string}> the newest first */
    public function of(User $doctor, string $personId): array
    {
        /** @var Collection<int, VaultItem> $papers */
        $papers = VaultItem::query()->where('vault_items.person_id', $personId)->where('vault_items.status', 'active')
            ->where('vault_items.kind', VaultItemKind::Prescription->value)
            ->whereRaw(DoctorShares::liveSql('vault_items.person_id', 'vault_items.id'), $this->shares->liveValues($doctor))
            ->withoutHiddenFor($doctor, $personId)
            ->orderByDesc('occurred_on')->orderByDesc('id')->limit(self::MOST)->get();

        return array_values($papers->map(static fn (VaultItem $paper): array => [
            'id' => $paper->id, 'title' => $paper->title, 'on' => $paper->occurred_on->format('Y-m-d'),
            'url' => "/console/shared-records/{$personId}/items/{$paper->id}",
        ])->all());
    }
}
