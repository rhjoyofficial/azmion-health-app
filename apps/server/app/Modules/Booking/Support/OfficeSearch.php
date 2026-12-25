<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Phone\BdPhone;
use App\Core\Time\DigitStyle;
use App\Modules\Accounts\Support\WhoToCall;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Support\ConsultFacts;
use Illuminate\Support\Facades\DB;

/**
 * What the office looks for by a booking number or by a phone, exactly (plan-WP-12 decision 46). The word travels in a header and
 * never in an address, and it goes into no message and no log.
 *
 * A phone finds the bookings of the person who owns it, and those for which it is the number to call (WhoToCall): a child of the
 * family, somebody a helper booked for. It does not find that a helper booked for somebody who has a phone of their own, and it says
 * nothing about a consult that was hidden from that helper.
 */
final class OfficeSearch
{
    public const string HEADER = 'X-Dorodi-Search';

    private const int LONGEST = 200;

    private const string NUMBER = '/^BK-\d{4}-\d{6,12}$/';

    public function __construct(private readonly WhoToCall $whoToCall, private readonly ConsultFacts $consults) {}

    /** @return array<string, string> the person by booking id; empty when nothing matches or the word is neither a number nor a phone */
    public function find(string $sent): array
    {
        $word = strlen($sent) > self::LONGEST ? '' : trim(rawurldecode($sent));
        if ($word === '' || ! mb_check_encoding($word, 'UTF-8')) {
            return [];
        }
        $phone = BdPhone::tryParse($word);
        if ($phone !== null) {
            return $this->byPhone($phone);
        }
        $number = strtoupper(DigitStyle::Latin->apply($word));

        return preg_match(self::NUMBER, $number) === 1 ? Booking::query()->where('number', $number)->pluck('person_id', 'id')->all() : [];
    }

    /** @return array<string, string> */
    private function byPhone(string $phone): array
    {
        $login = DB::table('users')->leftJoin('persons', 'persons.user_id', '=', 'users.id')->where('users.account_kind', 'patient')
            ->whereRaw('users.phone_hash = ?::bytea', [Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone))])
            ->first(['users.id', 'persons.id as person_id']);
        if ($login === null) {
            return [];
        }
        $family = DB::table('family_members as own')->join('family_members as child', 'child.family_group_id', '=', 'own.family_group_id')
            ->where('own.person_id', $login->person_id)->whereNull('own.left_at')->where('child.member_role', 'dependant')->whereNull('child.left_at')
            ->pluck('child.person_id')->all();
        $found = Booking::query()->whereIn('person_id', array_filter([$login->person_id, ...$family]))->orWhere('booked_by_user_id', $login->id)
            ->get(['id', 'person_id', 'booked_by_user_id']);

        $others = $found->where('person_id', '<>', $login->person_id);
        $consults = $this->consults->ofMany(array_values($others->modelKeys()));
        $asked = [];
        foreach ($others as $booking) {
            $asked[$booking->id] = ['person' => $booking->person_id, 'booker' => $booking->booked_by_user_id, 'consult' => $consults[$booking->id]['id'] ?? null];
        }
        $contacts = $this->whoToCall->of($asked);

        return $found->filter(fn (Booking $booking): bool => $booking->person_id === $login->person_id || ($contacts[$booking->id]['phone'] ?? null) === $phone)
            ->pluck('person_id', 'id')->all();
    }
}
