<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Time\Clock;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Support\BookingKindRule;
use App\Modules\Doctors\Contracts\SlotOffer;
use App\Modules\Doctors\Support\FreeSlots;
use App\Modules\Payments\Contracts\FeeLookup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The free times of one doctor with what each costs (plan-WP-12 decisions 12 and 18). A time belongs to one field of medicine,
 * and the price is that of its field, asked for now and not for the day of the consult. A type without a price is not offered,
 * and a time without any type left is no offer. The same list feeds the page and the public answer.
 */
final class TimesOnOffer
{
    public function __construct(private readonly FreeSlots $slots, private readonly FeeLookup $fees, private readonly Clock $clock) {}

    /**
     * @param  'video'|'audio'|null  $mode  only times that can be booked by this type
     * @return list<array{id: string, startsAt: string, endsAt: string, modes: list<string>, prices: array{video: int|null, audio: int|null}}> PricedTime, by start
     */
    public function of(string $doctorId, CarbonImmutable $from, CarbonImmutable $to, ?string $mode = null): array
    {
        if (! Str::isUuid($doctorId)) {
            return [];
        }
        $now = $this->clock->now();
        $kind = BookingKindRule::feeKind(BookingKind::Scheduled);
        $known = [];
        $price = function (SlotOffer $time, string $type) use (&$known, $kind, $now): ?int {
            $key = "{$time->specialityId} {$type}";
            if (! array_key_exists($key, $known)) {
                $known[$key] = $this->fees->for($time->doctorId, $time->specialityId, $kind, $type, $now)?->feeTaka;
            }

            return in_array($type, $time->modes, true) ? $known[$key] : null;
        };

        $offers = [];
        foreach ($this->slots->of(strtolower($doctorId), $from, $to, $mode) as $time) {
            $prices = ['video' => $price($time, 'video'), 'audio' => $price($time, 'audio')];
            $modes = array_keys(array_filter($prices, fn (?int $taka): bool => $taka !== null));
            if ($modes === [] || ($mode !== null && ! in_array($mode, $modes, true))) {
                continue;
            }
            $offers[] = [
                'id' => $time->slotId, 'startsAt' => $time->startsAt->toIso8601ZuluString(), 'endsAt' => $time->endsAt->toIso8601ZuluString(),
                'modes' => $modes, 'prices' => $prices,
            ];
        }

        return $offers;
    }
}
