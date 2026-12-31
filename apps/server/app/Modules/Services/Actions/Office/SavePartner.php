<?php

declare(strict_types=1);

namespace App\Modules\Services\Actions\Office;

use App\Core\Areas\AreaTree;
use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Support\PartnerBook;
use App\Modules\Services\Support\PartnerForm;
use App\Modules\Services\Support\ServiceProblem;
use Illuminate\Support\Facades\DB;

/** The office writes down a partner or corrects it (AD-48). A new one keeps the share that holds for all until two people agree on another. */
final class SavePartner
{
    /** What can be ordered in this version; the others come with nursing and the clinics (22b). */
    public const array KINDS = ['lab', 'pharmacy'];

    public function __construct(private readonly PartnerBook $partners, private readonly AreaTree $areas, private readonly AuditLogger $audit) {}

    /** @throws ServiceProblem area_unknown (422) */
    public function create(string $kind, PartnerForm $form): Partner
    {
        $this->assertAreas($form);

        return DB::transaction(function () use ($kind, $form): Partner {
            $partner = Partner::query()->create([...$form->values(), 'kind' => $kind, 'status' => 'active', 'is_sample' => false]);
            $this->audit->audit('partner.created', $partner, after: [...$form->values(), 'kind' => $kind]);

            return $partner;
        }, 2);
    }

    /**
     * @param  string|null  $version  the one the page was given
     *
     * @throws StaleWrite
     * @throws ServiceProblem partner_ended (409), area_unknown (422)
     */
    public function change(string $partnerId, PartnerForm $form, ?string $version): Partner
    {
        $this->assertAreas($form);

        return DB::transaction(function () use ($partnerId, $form, $version): Partner {
            $partner = $this->partners->lockLiving($partnerId);
            ETag::check('partners', $partner->id, $version);
            $before = $partner->only(array_keys($form->values()));
            $partner->fill($form->values())->save();
            ETag::touch('partners', $partner->id);
            $this->audit->audit('partner.changed', $partner, $before, $form->values());

            return $partner;
        }, 2);
    }

    /** The database refuses an area that is no upazila as well; here it gets words. */
    private function assertAreas(PartnerForm $form): void
    {
        foreach (array_filter([$form->upazilaId, ...$form->areas]) as $id) {
            if ($this->areas->findUpazila($id) === null) {
                throw new ServiceProblem('area_unknown', 422, 'areas_served');
            }
        }
    }
}
