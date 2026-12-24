<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Console;

use App\Core\Http\ListQuery;
use App\Core\Settings\SettingsService;
use App\Modules\Vault\Actions\Shares\ListSharedWithDoctor;
use App\Modules\Vault\Http\Resources\SharedRecordResource;
use App\Modules\Vault\Support\ItemPages;
use App\Modules\Vault\Support\VaultPages;
use Illuminate\Http\Request;
use Inertia\Response;

/** Shared with me, for a doctor (plan-WP-18 decision 42): the patients, the papers of one, one paper. */
final class SharedRecordsController
{
    private const string BASE = '/console/shared-records';

    public function __construct(private readonly ListSharedWithDoctor $shared) {}

    public function index(Request $request): Response
    {
        $people = $this->shared->people(VaultPages::user($request), ListQuery::from($request));

        return VaultPages::console('shared-records/index', ['people' => $people->through(SharedRecordResource::personRow(...))]);
    }

    public function person(Request $request): Response
    {
        $papers = $this->shared->papers(VaultPages::user($request), strtolower((string) $request->route('person')), ListQuery::from($request));

        return VaultPages::console('shared-records/person', [
            'personName' => $papers['name'],
            'items' => $papers['items']->through(SharedRecordResource::itemRow(...)),
            'backUrl' => self::BASE,
        ]);
    }

    public function item(Request $request, ItemPages $pages, SettingsService $settings): Response
    {
        $personId = strtolower((string) $request->route('person'));
        ['name' => $name, 'item' => $item] = $this->shared->paper(VaultPages::user($request), $personId, strtolower((string) $request->route('item')));
        $paper = SharedRecordResource::paper($item);

        return VaultPages::console('shared-records/item', [
            'personName' => $name,
            'kind' => $paper['kind'],
            'title' => $paper['title'],
            'occurredOn' => $paper['occurred_on'],
            'pages' => $pages->links($item, 'console.vault.files.show'),
            'linkMinutes' => $settings->int('files.url_minutes'),
            'backUrl' => self::BASE."/{$personId}",
        ]);
    }
}
