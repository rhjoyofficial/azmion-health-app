<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Payments\Actions\Fees\ListFees;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The tab `fees` of a doctor's page in the admin panel, AD-12 (`DoctorFeesTab` in doctors-pages.d.ts; plan-WP-11 decisions
 * 29 and 30). The controller of the page asks DoctorAdminPolicy::viewTab first; this class only builds. On the own record of
 * the reader everything is there to read and no button is.
 */
final class DoctorFeesTab
{
    public function __construct(
        private readonly Clock $clock,
        private readonly ListFees $fees,
        private readonly FeeBounds $bounds,
        private readonly FeeOfferThreads $threads,
        private readonly NotSelfRule $notSelf,
    ) {}

    /** @return array<string, mixed> */
    public function props(User $reader, string $doctorId): array
    {
        $isOwn = $this->notSelf->isSelf($reader, $doctorId);
        $status = DB::table('doctors')->where('id', $doctorId)->value('status');
        $open = $this->threads->open($doctorId);
        $write = fn (bool $isPossible, string $path): ?array => $isPossible && ! $isOwn ? FeeRowProps::write("/admin/doctors/{$doctorId}{$path}") : null;

        return [
            'specialities' => $this->specialities($doctorId, mayWithdraw: ! $isOwn),
            'bounds' => $this->bounds->forPage(),
            'startDays' => FeeBounds::startDays($this->clock->now()),
            'threads' => $this->threads->of($doctorId),
            'actions' => [
                'setFee' => $write($status === DoctorStatus::Approved->value, '/fees'),
                'makeOffer' => $write($open === null && in_array($status, OfferRows::MAY_OFFER, true), '/fee-offers'),
                'answerOffer' => $write($open?->made_by_side === OfferSide::Doctor->value, "/fee-offers/{$open?->id}/answer"),
                'withdrawOffer' => $write($open?->made_by_side === OfferSide::Admin->value, "/fee-offers/{$open?->id}"),
            ],
        ];
    }

    /** @return list<array<string, mixed>> the primary speciality first */
    private function specialities(string $doctorId, bool $mayWithdraw): array
    {
        $rows = DB::table('doctor_specialities as l')->join('specialities as s', 's.id', '=', 'l.speciality_id')->where('l.doctor_id', $doctorId)
            ->orderByDesc('l.is_primary')->orderBy('s.sort')->orderBy('s.name_en')->orderBy('s.id')->get(['s.id', 's.name_bn', 's.name_en', 'l.is_primary']);
        /** @var list<string> $ids */
        $ids = $rows->pluck('id')->all();
        $own = $this->fees->ofDoctor($doctorId, $mayWithdraw);
        $general = $this->fees->ofSpecialities($ids);

        return array_values($rows->map(fn (stdClass $row): array => [
            'id' => $row->id,
            'name' => ['bn' => $row->name_bn, 'en' => $row->name_en],
            'isPrimary' => $row->is_primary,
            'ownFees' => $own[$row->id] ?? [],
            'specialityFees' => array_values(array_map(
                fn (array $fee): array => ['kind' => $fee['kind'], 'mode' => $fee['mode'], 'feeTaka' => $fee['feeTaka']],
                array_filter($general[$row->id] ?? [], fn (array $fee): bool => ! $fee['isFuture']),
            )),
        ])->all());
    }
}
