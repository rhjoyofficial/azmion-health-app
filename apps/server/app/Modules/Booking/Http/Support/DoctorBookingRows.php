<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Support\PersonNames;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Booking\Support\ConsentHolds;
use App\Modules\Doctors\Support\BookedWith;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A booking as its doctor sees it (ConsoleBookingRow): whom, when, and whether there is a form or a recording. No phone, no price
 * and no number. A patient who came from a colleague and has not said yes to this doctor yet: whom and when, and no more (plan-WP-19
 * decision 16). It asks nobody: the caller has asked BookingAccess. One set of questions for a page of rows.
 */
final class DoctorBookingRows
{
    public function __construct(private readonly BookedWith $with, private readonly ConsentHolds $consentHolds, private readonly Clock $clock) {}

    /**
     * @param  list<Booking>  $bookings  each with a start
     * @return list<array<string, mixed>>
     */
    public function of(array $bookings): array
    {
        $ids = array_column($bookings, 'id');
        $people = DB::table('persons')->whereIn('id', array_column($bookings, 'person_id'))->get(['id', 'display_name', 'birth_date', 'sex'])->keyBy('id');
        $ends = $this->with->ends(array_values(array_filter(array_column($bookings, 'slot_id'))));
        $forms = IntakeForm::query()->whereIn('booking_id', $ids)->pluck('booking_id')->flip();
        $voices = VoiceNote::query()->whereIn('booking_id', $ids)->pluck('booking_id')->flip();

        $holds = $this->consentHolds->ofMany($ids);
        $now = $this->clock->now();

        $rows = [];
        foreach ($bookings as $booking) {
            $person = $people[$booking->person_id] ?? null;
            $start = $booking->scheduled_start ?? $booking->created_at;
            $rows[] = [
                'patientName' => $holds[$booking->id] ? $person?->display_name : PersonNames::first($person?->display_name),
                'patientAge' => self::ageOn($person?->birth_date, $start),
                'patientSex' => $holds[$booking->id] && in_array($person?->sex, ['female', 'male', 'other'], true) ? $person->sex : null,
                'startsAt' => $start->toIso8601ZuluString(),
                'endsAt' => ($ends[$booking->slot_id] ?? $start)->toIso8601ZuluString(),
                'mode' => $booking->mode,
                'label' => $booking->label,
                'status' => $booking->status,
                'waitsForYes' => ! $holds[$booking->id],
                // In the call, as in Calls\Support\ConsentTalk.
                'asksAloud' => ! $holds[$booking->id] && $booking->assisted_by_user_id !== null,
                'hasForm' => $holds[$booking->id] && isset($forms[$booking->id]),
                'hasVoice' => $holds[$booking->id] && isset($voices[$booking->id]),
                'url' => $holds[$booking->id] ? "/console/bookings/{$booking->id}" : null,
                'cannotComeUrl' => $booking->status === BookingStatus::Confirmed->value && $booking->slot_id !== null && $now->lessThan($start)
                    ? "/console/bookings/{$booking->id}/pass-doctors" : null,
            ];
        }

        return $rows;
    }

    /** Whole years on the Dhaka day of the consult: a doctor doses by the age on that day. */
    private static function ageOn(?string $birthDate, CarbonImmutable $start): ?int
    {
        return $birthDate === null ? null
            : max(0, (int) CarbonImmutable::parse($birthDate, 'UTC')->diffInYears(CarbonImmutable::parse(DhakaTime::date($start), 'UTC')));
    }
}
