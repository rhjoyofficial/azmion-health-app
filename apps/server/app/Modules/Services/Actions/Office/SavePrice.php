<?php

declare(strict_types=1);

namespace App\Modules\Services\Actions\Office;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\PartnerService;
use App\Modules\Services\Support\Labs;
use App\Modules\Services\Support\PartnerBook;
use App\Modules\Services\Support\ServiceProblem;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The price list of a lab (AD-48). A new price counts for the next order; an order that is placed keeps the one it was placed with. The
 * code of a line never changes, and a line is never deleted: it is taken off the list. A pharmacy names its prices with each order.
 */
final class SavePrice
{
    public function __construct(private readonly PartnerBook $partners, private readonly AuditLogger $audit) {}

    /** @throws ServiceProblem partner_ended, no_price_list, code_taken (409) */
    public function add(string $partnerId, string $code, string $nameEn, string $nameBn, int $taka): PartnerService
    {
        try {
            return DB::transaction(function () use ($partnerId, $code, $nameEn, $nameBn, $taka): PartnerService {
                $values = ['code' => $code, 'name_en' => $nameEn, 'name_bn' => $nameBn, 'price_taka' => $taka, 'is_active' => true];
                $line = PartnerService::query()->create(['partner_id' => $this->lab($partnerId)->id, 'kind' => Labs::TEST, ...$values]);
                $this->audit->audit('partner_service.added', $line, after: $values);

                return $line;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw new ServiceProblem('code_taken', field: 'code');
        }
    }

    /**
     * @param  string|null  $version  the one of the partner that the page was given: one version for the whole list
     *
     * @throws StaleWrite
     * @throws ServiceProblem partner_ended, no_price_list (409)
     */
    public function change(string $partnerId, string $lineId, string $nameEn, string $nameBn, int $taka, bool $isActive, ?string $version): void
    {
        DB::transaction(function () use ($partnerId, $lineId, $nameEn, $nameBn, $taka, $isActive, $version): void {
            $partner = $this->lab($partnerId);
            $line = (Str::isUuid($lineId) ? PartnerService::query()->where('partner_id', $partner->id)->find($lineId) : null) ?? throw new NotFoundHttpException;
            ETag::check('partners', $partner->id, $version);
            $values = ['name_en' => $nameEn, 'name_bn' => $nameBn, 'price_taka' => $taka, 'is_active' => $isActive];
            $before = $line->only(array_keys($values));
            $line->fill($values)->save();
            ETag::touch('partners', $partner->id);
            $this->audit->audit('partner_service.changed', $line, $before, $values);
        }, 3);
    }

    private function lab(string $partnerId): Partner
    {
        $partner = $this->partners->lockLiving($partnerId);

        return $partner->kind === 'lab' ? $partner : throw new ServiceProblem('no_price_list');
    }
}
