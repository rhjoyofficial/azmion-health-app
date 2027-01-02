<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Files\FileStore;
use App\Core\Files\FileUnavailable;
use App\Core\Files\Models\StoredFile;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Models\VaultItemPage;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The pictures of one uploaded item, and its kept original PDF, as short-lived signed links, and the answer to such a link
 * (plan-WP-18 decision 14). Whoever makes links has asked first whether the reader may see the item; serve() asks again on
 * every fetch, so a share that was stopped ends the picture too.
 *
 * The three routes, one per surface: `app.vault.files.show`, `console.vault.files.show`, `api.vault.files.show`.
 */
final class ItemPages
{
    public function __construct(private readonly FileStore $files) {}

    /** @return list<array{page: int, width: int, height: int, url: string}> in reading order */
    public function links(VaultItem $item, string $routeName): array
    {
        $pages = $item->pages()->get();
        $stored = StoredFile::query()->whereIn('id', $pages->pluck('file_id'))->whereNull('deleted_at')->get()->keyBy('id');
        $links = [];
        foreach ($pages as $page) {
            $file = $stored->get($page->file_id);
            if ($file !== null) {
                $links[] = ['page' => $page->page_no, 'width' => $page->width_px, 'height' => $page->height_px, 'url' => $this->files->link($file, $routeName)];
            }
        }

        return $links;
    }

    /**
     * The link to the kept original PDF, null when it is gone; `check` says that the scanner stands in the way. For the own side only
     * (VaultRight::Original).
     *
     * @return array{url: string|null, check?: string}
     */
    public function original(VaultItem $item, string $routeName): array
    {
        $file = $item->original_file_id === null ? null : StoredFile::query()->find($item->original_file_id);
        try {
            return $file === null ? ['url' => null] : $this->files->linkOrCheck($file, $routeName);
        } catch (FileUnavailable) {
            return ['url' => null];
        }
    }

    /**
     * Sends the file of a signed link.
     *
     * @param  Closure(VaultItem, bool): mixed  $mayRead  gets the item and whether the file is the original PDF; throws the 404 of a no
     */
    public function serve(Request $request, string $fileId, Closure $mayRead): StreamedResponse
    {
        $file = StoredFile::query()->findOrFail(strtolower($fileId));

        return $this->files->serve($request, $file, function (StoredFile $file) use ($mayRead): bool {
            [$item, $isOriginal] = self::itemOf($file->id) ?? throw new NotFoundHttpException;
            // The right is asked for the person of the item, so the file must be of the same person.
            if ($file->owner_person_id !== $item->person_id) {
                Log::error('Vault: an item points at a file that is not of its person; the file was not sent.', ['file_id' => $file->id, 'vault_item_id' => $item->id]);
                throw new NotFoundHttpException;
            }
            $mayRead($item, $isOriginal);

            return true;
        });
    }

    /** @return array{0: VaultItem, 1: bool}|null the item and whether the file is its original PDF; null also for an open upload */
    private static function itemOf(string $fileId): ?array
    {
        $itemId = VaultItemPage::query()->where('file_id', $fileId)->value('vault_item_id');
        $item = $itemId === null
            ? VaultItem::query()->where('original_file_id', $fileId)->first()
            : VaultItem::query()->whereKey($itemId)->first();

        return $item === null ? null : [$item, $itemId === null];
    }
}
