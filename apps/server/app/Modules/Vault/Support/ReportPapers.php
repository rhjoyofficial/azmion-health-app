<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Models\User;
use App\Modules\Vault\Actions\Shares\PaperToShare;
use App\Modules\Vault\Http\Resources\ShareResource;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Policies\VaultItemPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** The papers of the record that go to a doctor as a report after a consult (plan-WP-17 decision 39), as plain values. */
final readonly class ReportPapers
{
    public function __construct(private VaultItemPolicy $policy) {}

    /**
     * The papers this reader can choose from, the newest first. The caller has asked whether they may send any.
     *
     * @return Paginated<array{id: string, kind: string, title: string, occurredOn: string}>
     */
    public function toChoose(User $reader, string $personId, ListQuery $query): Paginated
    {
        /** @var Builder<VaultItem> $papers */
        $papers = PaperToShare::of($personId)->withoutHiddenFor($reader, $personId);

        return $query->defaultSort('-occurred_on')->cursor($papers)->through(ShareResource::paper(...));
    }

    /**
     * @param  list<string>  $itemIds
     * @return list<string> the file of each paper that can be sent, in the order of the ids; one that cannot is not there
     */
    public function filesOf(string $personId, array $itemIds): array
    {
        $files = PaperToShare::of($personId)->whereIn('vault_items.id', $itemIds)->pluck('file_id', 'id')->all();

        return array_values(array_filter(array_map(static fn (string $id): ?string => $files[$id] ?? null, $itemIds)));
    }

    /**
     * What the patient's side may see of these. A paper that is gone, or hidden from this reader, is not there.
     *
     * @param  list<string>  $fileIds
     * @return array<string, array{title: string, url: string}> by file
     */
    public function forSide(User $reader, string $personId, array $fileIds): array
    {
        /** @var Collection<int, VaultItem> $papers */
        $papers = VaultItem::query()->where('vault_items.person_id', $personId)->where('vault_items.status', 'active')->whereIn('vault_items.file_id', $fileIds)
            ->withoutHiddenFor($reader, $personId)->get();

        return $papers->mapWithKeys(static fn (VaultItem $paper): array => [$paper->file_id => ['title' => $paper->title, 'url' => VaultAddress::item($personId, $paper->id)]])->all();
    }

    /**
     * What this doctor can open now: a share that has ended, a deleted and a hidden paper are not there.
     *
     * @param  list<string>  $fileIds
     * @return array<string, array{title: string, url: string}> by file
     */
    public function forDoctor(User $doctor, string $personId, array $fileIds): array
    {
        $papers = VaultItem::query()->where('person_id', $personId)->whereIn('file_id', $fileIds)->get()
            ->filter(fn (VaultItem $paper): bool => $this->policy->viewAsDoctor($doctor, $paper)->allowed());

        return $papers->mapWithKeys(static fn (VaultItem $paper): array => [$paper->file_id => ['title' => $paper->title, 'url' => "/console/shared-records/{$personId}/items/{$paper->id}"]])->all();
    }
}
