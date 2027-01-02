<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Items;

use App\Core\Auth\Contracts\DisplayNamesForKind;
use App\Core\Files\Bucket;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Accounts\Support\HiddenItemLists;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Vault\Contracts\PartnerOrderRight;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\ItemPages;
use App\Modules\Vault\Support\OpenedPaper;
use App\Modules\Vault\Support\OwnSideOfPaper;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultRight;
use Illuminate\Contracts\Container\Container;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** One paper for one reader, and what the own side learns beside it (plan-WP-18 decisions 7, 12, 14, 20 and 21). */
final class ShowVaultItem
{
    public function __construct(
        private readonly VaultAccess $access,
        private readonly ItemPages $pages,
        private readonly FileStore $files,
        private readonly HiddenItemLists $hidden,
        private readonly Container $container,
        private readonly PartnerOrderRight $orders,
    ) {}

    /** The paper, or 404 when this reader may not see it. */
    public function handle(User $viewer, string $personId, string $itemId): OpenedPaper
    {
        $version = ETag::of('vault_items', $itemId) ?? throw new NotFoundHttpException;
        $item = VaultItem::query()->where('person_id', $personId)->findOrFail($itemId);

        return new OpenedPaper($item, $this->access->authorizeItem($viewer, $item, VaultRight::Read), $version);
    }

    /** @param  string  $fileRoute  the file route of the reader's surface */
    public function own(User $viewer, VaultItem $item, string $fileRoute): OwnSideOfPaper
    {
        $this->access->authorizeItem($viewer, $item, VaultRight::Original);

        // A report comes from the lab, whoever of its people sent it.
        $from = $item->source === 'partner_lab' && $item->service_order_id !== null
            ? $this->orders->partnerNames([$item->service_order_id])[$item->service_order_id] ?? null
            : $this->nameOf($item->uploaded_by);

        return new OwnSideOfPaper($from, $this->original($item, $fileRoute), $this->duplicate($viewer, $item), $this->hiddenFromEveryone($item));
    }

    /** From the resolvers themselves: AccountDisplayName would fall back to a masked phone number. */
    private function nameOf(string $userId): ?string
    {
        $kind = User::query()->whereKey($userId)->value('account_kind');
        foreach ($this->container->tagged(DisplayNamesForKind::TAG) as $names) {
            if ($names instanceof DisplayNamesForKind && $names->kind() === $kind) {
                $name = trim($names->namesFor([$userId])[$userId] ?? '');

                return $name === '' ? null : $name;
            }
        }

        return null;
    }

    /** @return array{url: string|null, check?: string}|null */
    private function original(VaultItem $item, string $fileRoute): ?array
    {
        if ($item->original_file_id !== null) {
            return $this->pages->original($item, $fileRoute);
        }

        return UploadSession::query()->where('vault_item_id', $item->id)->where('from_pdf', true)->exists() ? ['url' => null] : null;
    }

    /** The oldest other paper of this person whose first page has the same bytes. */
    private function duplicate(User $viewer, VaultItem $item): ?VaultItem
    {
        $first = $item->file_id === null ? null : StoredFile::query()->find($item->file_id);
        if ($first === null) {
            return null;
        }
        $same = $this->files->duplicates($first->sha256, Bucket::Vault, $item->person_id)->pluck('id')->all();

        return $this->access->items($viewer, $item->person_id)->where('vault_items.id', '<>', $item->id)->whereIn('vault_items.file_id', $same)
            ->orderBy('vault_items.id')->first(['vault_items.id', 'vault_items.title']);
    }

    /** @return array{ruleId: string, unhideUrl: string}|null */
    private function hiddenFromEveryone(VaultItem $item): ?array
    {
        foreach ($this->hidden->of($item->person_id) as $rule) {
            if ($rule['itemType'] === HiddenItemType::VaultItem->value && $rule['itemId'] === $item->id && $rule['hiddenFrom'] === null) {
                return ['ruleId' => $rule['ruleId'], 'unhideUrl' => $rule['unhideUrl']];
            }
        }

        return null;
    }
}
