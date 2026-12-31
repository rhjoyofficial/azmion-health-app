<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Console;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Vault\Actions\Shares\ListSharedWithDoctor;
use App\Modules\Vault\Actions\Values\ListValues;
use App\Modules\Vault\Http\Resources\ObservationResource;
use App\Modules\Vault\Http\Resources\SharedRecordResource;
use App\Modules\Vault\Support\ItemPages;
use App\Modules\Vault\Support\VaultPages;
use App\Modules\Vault\Support\WithdrawnReports;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Shared with me, for a doctor (plan-WP-18 decision 42): the patients, the papers of one, one paper. */
final class SharedRecordsController
{
    private const string BASE = '/console/shared-records';

    public function __construct(private readonly ListSharedWithDoctor $shared) {}

    public function index(Request $request, WithdrawnReports $withdrawn): Response
    {
        $doctor = VaultPages::user($request);
        $mayRead = $this->shared->mayRead($doctor);

        return VaultPages::console('shared-records/index', [
            'people' => $mayRead
                ? $this->shared->people($doctor, ListQuery::from($request))->through(SharedRecordResource::personRow(...))
                : self::noRows(),
            // An open page asks for its rows alone: the reason why there are none must come with them.
            'mayRead' => Inertia::always($mayRead),
            // Also for a doctor whose share has ended: a decision may rest on such a paper.
            'withdrawn' => $mayRead ? $withdrawn->readBy($doctor) : [],
        ]);
    }

    /**
     * A suspended doctor keeps the menu entry, so its address must open (no entry ends on a 404). It says nothing about the shares.
     *
     * @return Paginated<never>
     */
    private static function noRows(): Paginated
    {
        return new Paginated([], ['limit' => (int) config('core.pagination.default_size'), 'has_more' => false, 'next_cursor' => null], ['next' => null]);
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

    public function item(Request $request, ItemPages $pages, ListValues $values, SettingsService $settings, Clock $clock): Response
    {
        $doctor = VaultPages::user($request);
        $personId = strtolower((string) $request->route('person'));
        ['name' => $name, 'item' => $item, 'endsAt' => $endsAt] = $this->shared->paper($doctor, $personId, strtolower((string) $request->route('item')));
        $paper = SharedRecordResource::paper($item);

        return VaultPages::console('shared-records/item', [
            'personName' => $name,
            'kind' => $paper['kind'],
            'title' => $paper['title'],
            'occurredOn' => $paper['occurred_on'],
            'pages' => $pages->links($item, 'console.vault.files.show'),
            'values' => array_map(ObservationResource::shared(...), $values->ofPaperForDoctor($doctor, $item)),
            'linkMinutes' => $settings->int('files.url_minutes'),
            // With the fresh links too: the patient may have moved the end. Rounded up, or the page would ask just before it.
            'secondsLeft' => Inertia::always((int) ceil($clock->now()->diffInMilliseconds($endsAt) / 1000)),
            'backUrl' => self::BASE."/{$personId}",
        ]);
    }
}
