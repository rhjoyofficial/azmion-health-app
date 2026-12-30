<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Support;

use App\Core\Areas\AreaTree;
use App\Modules\Accounts\Support\ConsentPages;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonNames;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\PartnerService;
use App\Modules\Services\Support\LabOrder;
use App\Modules\Services\Support\Labs;
use App\Modules\Services\Support\VisitTimes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The props of `patient/services/start` and `patient/services/lab` (types/service-pages.d.ts). They only show; PlaceLabOrder asks everything again. */
final class LabOrderPage
{
    public function __construct(private readonly Labs $labs, private readonly VisitTimes $times, private readonly AreaTree $areas, private readonly PersonNames $names) {}

    /** @return array<string, mixed> ServicesStartPage */
    public function start(PersonBasis $basis, string $personId): array
    {
        return [
            'barName' => $this->nameInBar($basis, $personId),
            'labUrl' => $this->openKinds() === [] ? null : self::url($personId),
            'ordersUrl' => "/app/people/{$personId}/orders",
        ];
    }

    /** @return array<string, mixed> LabOrderPage */
    public function lab(PersonBasis $basis, string $personId, Request $request): array
    {
        $kinds = $this->openKinds();
        $kind = in_array($request->query('kind'), $kinds, true) ? (string) $request->query('kind') : ($kinds[0] ?? null);
        $place = $this->place($request->query('upazila'), $personId);
        $labs = $kind === null || $place === null ? null : $this->labs->near($place, $kind);
        $lab = $labs?->firstWhere('id', $request->query('lab'));

        return [
            'barName' => $this->nameInBar($basis, $personId),
            'kinds' => $kinds,
            'kind' => $kind,
            'upazilaId' => $place,
            'places' => ConsentPages::areas(App::getLocale()),
            'labs' => $labs === null ? null : array_values($labs->map(static fn (Partner $one): array => ['id' => $one->id, 'name' => $one->name, 'address' => $one->address])->all()),
            'lab' => $lab === null ? null : [
                'id' => $lab->id, 'name' => $lab->name,
                'tests' => array_values($this->labs->prices($lab->id)->map(static fn (PartnerService $one): array => ['id' => $one->id, 'nameBn' => $one->name_bn, 'nameEn' => $one->name_en, 'taka' => $one->price_taka])->all()),
            ],
            'days' => $kind === LabOrder::HOME ? array_map(static fn (array $day): array => ['day' => $day['day'], 'windows' => array_column($day['windows'], 'window')], $this->times->offered()) : [],
            'url' => self::url($personId),
            // One per page that was opened: a second tap on it finds the order of the first (PlaceLabOrder).
            'formId' => (string) Str::uuid7(),
        ];
    }

    /** @return list<string> */
    private function openKinds(): array
    {
        return array_values(array_filter([LabOrder::HOME, LabOrder::WALK_IN], $this->labs->isOpen(...)));
    }

    /** What was chosen on the page, else where the person lives; null: neither is an upazila. */
    private function place(mixed $chosen, string $personId): ?string
    {
        $id = is_string($chosen) ? $chosen : DB::table('persons')->where('id', $personId)->value('upazila_id');

        return $id === null ? null : $this->areas->findUpazila((string) $id)?->upazila->id;
    }

    private function nameInBar(PersonBasis $basis, string $personId): ?string
    {
        return $basis === PersonBasis::Own ? null : $this->names->ofPerson($personId);
    }

    private static function url(string $personId): string
    {
        return "/app/people/{$personId}/services/lab";
    }
}
