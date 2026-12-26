<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Api;

use App\Core\Audit\AuditContext;
use App\Core\Http\ListQuery;
use App\Modules\Vault\Actions\Shares\ListSharedWithDoctor;
use App\Modules\Vault\Http\Resources\SharedRecordResource;
use App\Modules\Vault\Support\ItemPages;
use App\Modules\Vault\Support\VaultPages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The doctor app twin of SharedRecordsController. */
final class SharedWithMeController
{
    /** On the web SetActiveRole names the role for the access log; an app route of a doctor names it itself (decision 22). */
    public function __construct(private readonly ListSharedWithDoctor $shared, AuditContext $audit)
    {
        $audit->setActorRole('DOC');
    }

    public function index(Request $request): JsonResponse
    {
        return self::answer($this->shared->people(VaultPages::user($request), ListQuery::from($request))->through(SharedRecordResource::person(...))->toArray());
    }

    public function items(Request $request): JsonResponse
    {
        $papers = $this->shared->papers(VaultPages::user($request), strtolower((string) $request->route('person')), ListQuery::from($request));

        return self::answer($papers['items']->through(SharedRecordResource::item(...))->toArray());
    }

    public function item(Request $request, ItemPages $pages): JsonResponse
    {
        ['item' => $item] = $this->shared->paper(VaultPages::user($request), strtolower((string) $request->route('person')), strtolower((string) $request->route('item')));

        return self::answer([...SharedRecordResource::paper($item), 'pages' => $pages->links($item, 'api.vault.files.show')]);
    }

    /** @param  array<string, mixed>  $data */
    private static function answer(array $data): JsonResponse
    {
        return new JsonResponse($data, headers: ['Cache-Control' => 'no-store, private']);
    }
}
