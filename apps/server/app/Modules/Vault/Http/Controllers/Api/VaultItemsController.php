<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Api;

use App\Core\Http\ETag;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Vault\Actions\Items\CreateVaultItem;
use App\Modules\Vault\Actions\Items\DeleteVaultItem;
use App\Modules\Vault\Actions\Items\ListVaultItems;
use App\Modules\Vault\Actions\Items\ShowVaultItem;
use App\Modules\Vault\Actions\Items\UpdateVaultItem;
use App\Modules\Vault\Http\Requests\CreateItemRequest;
use App\Modules\Vault\Http\Requests\UpdateItemRequest;
use App\Modules\Vault\Http\Resources\VaultItemResource;
use App\Modules\Vault\Support\ItemPages;
use App\Modules\Vault\Support\OpenedPaper;
use App\Modules\Vault\Support\SearchWord;
use App\Modules\Vault\Support\VaultListQuery;
use App\Modules\Vault\Support\VaultPages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The patient app twin of VaultController: the schemas VaultItem, VaultItemOwn and VaultItemPage. */
final class VaultItemsController
{
    private const string FILE_ROUTE = 'api.vault.files.show';

    public function __construct(
        private readonly ShowVaultItem $show,
        private readonly ItemPages $pages,
    ) {}

    public function index(Request $request, ListVaultItems $list): JsonResponse
    {
        $items = $list->handle(VaultPages::user($request), BindPerson::person($request)->id, VaultListQuery::from($request), SearchWord::from($request))
            ->through(fn (array $row): array => VaultItemResource::row($row['item'], $row['pages']));
        VaultPages::logRead($request);

        return response()->json($items->toArray())->header('Cache-Control', 'no-store');
    }

    public function store(CreateItemRequest $request, CreateVaultItem $create): JsonResponse
    {
        $item = $create->handle(VaultPages::user($request), BindPerson::person($request)->id, $request->uploadId(), $request->kind(), $request->title(), $request->occurredOn());

        return $this->answerRead($request, $item->id, 201);
    }

    public function show(Request $request): JsonResponse
    {
        return $this->answerRead($request, self::itemId($request));
    }

    public function update(UpdateItemRequest $request, UpdateVaultItem $update): JsonResponse
    {
        $item = $update->handle(VaultPages::user($request), BindPerson::person($request)->id, self::itemId($request), $request->changes(), ETag::sent($request));

        return $this->answerRead($request, $item->id);
    }

    public function destroy(Request $request, DeleteVaultItem $delete): Response
    {
        $delete->handle(VaultPages::user($request), BindPerson::person($request)->id, self::itemId($request), ETag::sent($request));

        return response()->noContent();
    }

    public function pages(Request $request): JsonResponse
    {
        $paper = $this->open($request, self::itemId($request));
        VaultPages::logRead($request, $paper->item);

        return response()->json(['data' => $this->pages->links($paper->item, self::FILE_ROUTE)])->header('Cache-Control', 'no-store');
    }

    private function open(Request $request, string $itemId): OpenedPaper
    {
        return $this->show->handle(VaultPages::user($request), BindPerson::person($request)->id, $itemId);
    }

    /** The whole paper as the answer. After a save or an edit too that is a read, so it is logged like one. */
    private function answerRead(Request $request, string $itemId, int $status = 200): JsonResponse
    {
        $paper = $this->open($request, $itemId);
        VaultPages::logRead($request, $paper->item);

        return $this->answer($request, $paper, $status);
    }

    /** The version goes to the own side only: it would tell anybody else of a change. */
    private function answer(Request $request, OpenedPaper $paper, int $status): JsonResponse
    {
        $own = $paper->isOwnSide() ? $this->show->own(VaultPages::user($request), $paper->item, self::FILE_ROUTE) : null;
        $answer = response()->json(VaultItemResource::opened($paper, $this->pages->links($paper->item, self::FILE_ROUTE), $own), $status)->header('Cache-Control', 'no-store');

        return $own === null ? $answer : $answer->header('ETag', $paper->version);
    }

    private static function itemId(Request $request): string
    {
        return strtolower((string) $request->route('item'));
    }
}
