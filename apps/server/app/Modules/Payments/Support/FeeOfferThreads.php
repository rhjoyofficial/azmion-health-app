<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Models\DoctorFeeOffer;
use Illuminate\Support\Facades\DB;

/**
 * The whole talk about the fee of one doctor as both sides read it (plan-WP-11 decision 30; `FeeOfferThread` in
 * doctors-pages.d.ts). It never holds the name of anybody: the office is "admin". A reason that staff typed for the audit
 * is not stored on an offer, so it can not be sent from here.
 *
 * @phpstan-type OfferStep array{id: string, madeBy: string, feeTaka: int, appliesFrom: string|null, note: string|null, status: string, madeAt: string, answeredAt: string|null, answerReason: string|null, feeWithdrawnAt: string|null}
 * @phpstan-type OfferThread array{id: string, speciality: array{bn: string, en: string}, mode: string, steps: list<OfferStep>}
 */
final class FeeOfferThreads
{
    /** The newest exchanges a page shows. The rest stays in the table. */
    public const int SHOWN = 50;

    /** @return list<OfferThread> newest exchange first, its steps oldest first */
    public function of(string $doctorId): array
    {
        $shown = DB::table('doctor_fee_offers')->select('thread_id')->where('doctor_id', $doctorId)
            ->groupBy('thread_id')->orderByRaw('max(created_at) DESC')->orderByDesc('thread_id')->limit(self::SHOWN)->pluck('thread_id')->all();
        $steps = DoctorFeeOffer::query()->where('doctor_id', $doctorId)->whereIn('thread_id', $shown)->orderBy('created_at')->orderBy('id')->get()->groupBy('thread_id');
        $names = DB::table('specialities')->whereIn('id', $steps->flatten()->pluck('speciality_id')->unique()->values()->all())->get(['id', 'name_bn', 'name_en'])->keyBy('id');

        $threads = [];
        foreach ($shown as $threadId) {
            $first = $steps[$threadId]->firstOrFail();
            $threads[] = [
                'id' => $first->thread_id,
                'speciality' => ['bn' => $names[$first->speciality_id]->name_bn, 'en' => $names[$first->speciality_id]->name_en],
                'mode' => $first->mode,
                'steps' => array_values($steps[$threadId]->map(self::step(...))->all()),
            ];
        }

        return $threads;
    }

    public function open(string $doctorId): ?DoctorFeeOffer
    {
        return DoctorFeeOffer::query()->where('doctor_id', $doctorId)->where('status', 'open')->first();
    }

    /** @return OfferStep */
    private static function step(DoctorFeeOffer $offer): array
    {
        return [
            'id' => $offer->id,
            'madeBy' => $offer->made_by_side,
            'feeTaka' => $offer->fee_taka,
            'appliesFrom' => $offer->applies_from?->format('Y-m-d'),
            'note' => $offer->note,
            'status' => $offer->status,
            'madeAt' => $offer->created_at->utc()->toIso8601ZuluString(),
            'answeredAt' => $offer->answered_at?->utc()->toIso8601ZuluString(),
            'answerReason' => $offer->answer_reason,
            'feeWithdrawnAt' => $offer->fee_withdrawn_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
