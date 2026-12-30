<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Api;

use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\Queue\AcceptOffer;
use App\Modules\Booking\Actions\Queue\DeclineOffer;
use App\Modules\Booking\Actions\Queue\ShowDutyDesk;
use App\Modules\Booking\Actions\Queue\ShowLine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The twin of Console\DutyDeskController for the doctor app. What a supervisor does by hand stays on the website (spec/05). */
final class DutyQueueController
{
    /** Two numbers, the own offer and the own patient; the whole line only for the supervisor of a shift that runs. */
    public function queue(Request $request, ShowDutyDesk $desk, ShowLine $line): JsonResponse
    {
        $user = AccountPages::user($request);
        $page = $desk->handle($user);

        return new JsonResponse(['data' => [
            'shift_ends_at' => $page['shiftEndsAt'],
            'availability' => $page['switch'],
            'waiting' => $page['waiting'],
            'doctors' => $page['doctors'],
            'offer' => self::offer($page['offer']),
            'patient' => self::patient($page['patient']),
            'line' => $page['lineUrl'] === null ? null : self::line($line->handle($user, $request)),
        ]]);
    }

    public function current(Request $request, ShowDutyDesk $desk): JsonResponse
    {
        return new JsonResponse(['data' => self::offer($desk->handle(AccountPages::user($request))['offer'])]);
    }

    public function accept(Request $request, string $entry, AcceptOffer $accept, ShowDutyDesk $desk): JsonResponse
    {
        $user = AccountPages::user($request);
        $accept->handle($user, strtolower($entry));

        return new JsonResponse(['data' => self::patient($desk->handle($user)['patient'])]);
    }

    public function decline(Request $request, string $entry, DeclineOffer $decline): Response
    {
        $decline->handle(AccountPages::user($request), strtolower($entry));

        return new Response(status: 204);
    }

    /**
     * @param  array<string, mixed>|null  $offer  DutyOffer
     * @return array<string, mixed>|null
     */
    private static function offer(?array $offer): ?array
    {
        return $offer === null ? null : ['entry_id' => $offer['entryId'], 'mode' => $offer['mode'], 'entered_at' => $offer['enteredAt'], 'offer_expires_at' => $offer['expiresAt']];
    }

    /**
     * @param  array<string, mixed>|null  $patient  DutyPatient
     * @return array<string, mixed>|null
     */
    private static function patient(?array $patient): ?array
    {
        return $patient === null ? null : [
            'entry_id' => $patient['entryId'], 'booking_id' => basename($patient['bookingUrl']), 'name' => $patient['name'], 'mode' => $patient['mode'],
            'label' => $patient['label'], 'assigned_at' => $patient['assignedAt'], 'signs' => $patient['signs'],
        ];
    }

    /**
     * @param  array<string, mixed>  $line  DutyLinePage
     * @return array<string, mixed>
     */
    private static function line(array $line): array
    {
        parse_str((string) parse_url((string) $line['nextUrl'], PHP_URL_QUERY), $next);

        return [
            'rows' => array_map(static fn (array $row): array => [
                'entry_id' => $row['entryId'], 'name' => $row['name'], 'mode' => $row['mode'], 'state' => $row['state'], 'is_first' => $row['isFirst'], 'entered_at' => $row['enteredAt'],
                'wait_until' => $row['waitUntil'], 'doctor_name' => $row['doctorName'], 'assigned_at' => $row['assignedAt'], 'needs_person' => $row['needsPerson'],
            ], $line['rows']),
            'next_cursor' => $next['cursor'] ?? null,
        ];
    }
}
