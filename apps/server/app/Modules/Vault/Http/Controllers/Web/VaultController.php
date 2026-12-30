<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Web;

use App\Core\Http\ETag;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\PaperOfPrescription;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Vault\Actions\Alerts\ShowPatientAlert;
use App\Modules\Vault\Actions\Items\CreateVaultItem;
use App\Modules\Vault\Actions\Items\DeleteVaultItem;
use App\Modules\Vault\Actions\Items\ListVaultItems;
use App\Modules\Vault\Actions\Items\ShowVaultItem;
use App\Modules\Vault\Actions\Items\UpdateVaultItem;
use App\Modules\Vault\Actions\Values\ListValues;
use App\Modules\Vault\Http\Requests\CreateItemRequest;
use App\Modules\Vault\Http\Requests\UpdateItemRequest;
use App\Modules\Vault\Http\Resources\ObservationResource;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\ItemPages;
use App\Modules\Vault\Support\LiveShareCount;
use App\Modules\Vault\Support\OpenedPaper;
use App\Modules\Vault\Support\OwnSideOfPaper;
use App\Modules\Vault\Support\SearchWord;
use App\Modules\Vault\Support\ShownValue;
use App\Modules\Vault\Support\UploadLimits;
use App\Modules\Vault\Support\VaultAddress;
use App\Modules\Vault\Support\VaultListQuery;
use App\Modules\Vault\Support\VaultPages;
use App\Modules\Vault\Support\VaultProblem;
use App\Modules\Vault\Support\VaultRight;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The health records of a person: list, one item, add, edit, delete (plan-WP-18 decisions 16 to 19 and 21). The props are the
 * types of resources/js/types/vault-pages.d.ts, which name the reason for each field.
 */
final class VaultController
{
    private const string FILE_ROUTE = 'app.vault.files.show';

    /** What the vault can read (decisions 6 and 8); the setting `uploads.allowed_types` may allow less. */
    private const array READABLE = ['application/pdf', 'image/jpeg', 'image/png'];

    /** The vault of the signed-in person; `person:` binds them. */
    public function home(Request $request, ListVaultItems $list, ShowPatientAlert $alerts): Response
    {
        return $this->index($request, $list, $alerts);
    }

    public function index(Request $request, ListVaultItems $list, ShowPatientAlert $alerts): Response
    {
        $person = BindPerson::person($request);
        $basis = BindPerson::basis($request);
        $errors = [];
        try {
            $items = $list->handle(VaultPages::user($request), $person->id, VaultListQuery::from($request), SearchWord::from($request))
                ->through(fn (array $row): array => self::row($row['item'], $row['pages']));
        } catch (VaultProblem $problem) {
            // The same page with the words: going back would send the same header again, in a circle.
            $items = VaultListQuery::nothing();
            $errors['errors'] = Inertia::always([$problem->field => $problem->words()]);
        }
        VaultPages::logRead($request);
        $alertId = $alerts->waiting(VaultPages::user($request), $person->id);

        return VaultPages::patient('index', [
            'personName' => $person->display_name,
            'barName' => VaultPages::barName($request),
            'items' => $items->toArray(),
            'addUrl' => VaultPages::rights($basis)['upload'] ? VaultAddress::of($person->id, 'add') : null,
            'timelineUrl' => VaultAddress::of($person->id, 'timeline'),
            'valuesUrl' => VaultAddress::of($person->id, 'values'),
            // Decision 36 (b): the banner, while no doctor has answered a dangerous value.
            'alertUrl' => $alertId === null ? null : VaultAddress::of($person->id, "alerts/{$alertId}"),
            // The menu leads this reader to their own records; they came from the Family page.
            'familyUrl' => $basis === PersonBasis::Shared ? '/app/family' : null,
            ...(VaultRight::isOwnSide($basis) ? ['own' => ['shareLine' => self::shareLine($person->id), 'sharesUrl' => VaultAddress::of($person->id, 'shares')]] : []),
            ...$errors,
        ]);
    }

    public function show(Request $request, ShowVaultItem $show, ItemPages $pages, ListValues $values): Response|RedirectResponse
    {
        $person = BindPerson::person($request);
        $viewer = VaultPages::user($request);
        $paper = $show->handle($viewer, $person->id, self::itemId($request));
        $item = $paper->item;
        if ($item->prescription_version_id !== null) {
            $prescriptionId = PaperOfPrescription::prescriptionsOf([$item->id])[$item->id];

            return redirect()->to(VaultAddress::prescription($prescriptionId));
        }
        VaultPages::logRead($request, $item);

        return VaultPages::patient('item', [
            'personName' => $person->display_name,
            'barName' => VaultPages::barName($request),
            'kind' => $item->kind,
            'title' => $item->title,
            'occurredOn' => $item->occurred_on->format('Y-m-d'),
            // Closures: the page asks for fresh links of the one or the other alone.
            'pages' => fn (): array => $pages->links($item, self::FILE_ROUTE),
            'linkMinutes' => app(SettingsService::class)->int('files.url_minutes'),
            'mayDownload' => $paper->mayDownload(),
            'values' => array_map(fn (ShownValue $value): array => ObservationResource::row($value, ['historyUrl' => VaultAddress::of($person->id, "values/{$value->row->code}")]), $values->ofPaper($viewer, $item)),
            'backUrl' => VaultAddress::of($person->id),
            ...($paper->isOwnSide() ? ['own' => fn (): array => self::own($request, $paper, $show->own($viewer, $item, self::FILE_ROUTE))] : []),
        ]);
    }

    public function create(Request $request, SettingsService $settings): Response
    {
        $person = BindPerson::person($request);
        abort_unless(VaultPages::rights(BindPerson::basis($request))['upload'], 404);

        return VaultPages::patient('add', [
            'personName' => $person->display_name,
            'barName' => VaultPages::barName($request),
            'rules' => [
                'accept' => array_values(array_intersect(self::READABLE, $settings->list('uploads.allowed_types'))),
                'originalMb' => $settings->int('uploads.max_original_mb'),
                'targetBytes' => $settings->int('uploads.target_kb') * 1024,
                'minEdgePx' => UploadLimits::MIN_EDGE_PX,
                'maxPages' => $settings->int('vault.item_max_pages'),
                'pdfOriginalMb' => $settings->int('vault.pdf_original_max_mb'),
            ],
            'openUrl' => VaultAddress::of($person->id, 'uploads'),
            'saveUrl' => VaultAddress::of($person->id, 'items'),
            'backUrl' => VaultAddress::of($person->id),
        ]);
    }

    public function store(CreateItemRequest $request, CreateVaultItem $create): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $item = $create->handle(VaultPages::user($request), $personId, $request->uploadId(), $request->kind(), $request->title(), $request->occurredOn());

        return redirect(VaultAddress::item($personId, $item->id), 303);
    }

    public function update(UpdateItemRequest $request, UpdateVaultItem $update): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $item = $update->handle(VaultPages::user($request), $personId, self::itemId($request), $request->changes(), ETag::sent($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('vault.toast.changed')]);

        return redirect(VaultAddress::item($personId, $item->id), 303);
    }

    public function destroy(Request $request, DeleteVaultItem $delete): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $delete->handle(VaultPages::user($request), $personId, self::itemId($request), ETag::sent($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('vault.toast.deleted')]);
        // Back must not show the deleted paper again with its buttons: the browser asks the server for that page anew.
        Inertia::clearHistory();

        return redirect(VaultAddress::of($personId), 303);
    }

    /** @return array<string, mixed> */
    private static function row(VaultItem $item, int $pages): array
    {
        return [
            'kind' => $item->kind, 'title' => $item->title, 'occurredOn' => $item->occurred_on->format('Y-m-d'), 'pageCount' => $pages,
            'url' => VaultAddress::item($item->person_id, $item->id),
        ];
    }

    /** @return array{doctorsNow: int, lastSharedAt: string|null}|null */
    private static function shareLine(string $personId): ?array
    {
        $shares = LiveShareCount::for($personId);

        return $shares->doctorsNow === 0 && $shares->lastSharedAt === null
            ? null
            : ['doctorsNow' => $shares->doctorsNow, 'lastSharedAt' => $shares->lastSharedAt?->toIso8601ZuluString()];
    }

    /** @return array<string, mixed> the group `own` of the item page */
    private static function own(Request $request, OpenedPaper $paper, OwnSideOfPaper $own): array
    {
        $item = $paper->item;
        $address = VaultAddress::item($item->person_id, $item->id);

        return [
            'uploadedByName' => $own->uploadedByName,
            'original' => $own->original,
            'duplicateOf' => $own->duplicate === null ? null : ['title' => $own->duplicate->title, 'url' => VaultAddress::item($item->person_id, $own->duplicate->id)],
            'change' => $paper->mayChange() ? ['version' => $paper->version, 'updateUrl' => $address, 'deleteUrl' => $address] : null,
            'hide' => [
                'itemId' => $item->id,
                'hideUrl' => $own->hidden === null ? "/app/people/{$item->person_id}/hidden-items" : null,
                'showAgainUrl' => $own->hidden['unhideUrl'] ?? null,
            ],
            // The own side types the numbers of the report (decision 4); a picture of a bone has none, and nobody has to.
            'valuesUrl' => VaultAddress::of($item->person_id, "values?item={$item->id}"),
            'shareUrl' => $own->hidden === null ? VaultAddress::of($item->person_id, "shares/new?item={$item->id}") : null,
            'stepUp' => AccountPages::stepUp(),
            'problem' => AccountPages::problem($request),
        ];
    }

    private static function itemId(Request $request): string
    {
        return strtolower((string) $request->route('item'));
    }
}
