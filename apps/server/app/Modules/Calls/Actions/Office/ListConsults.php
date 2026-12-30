<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Office;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\Paginated;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Booking\Support\CallHeads;
use App\Modules\Calls\Models\CallDrop;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use Illuminate\Http\Request;

/** The consults of a day for the office (plan-WP-16, routes): how each call stands and how its line was. */
final class ListConsults
{
    public function __construct(private readonly CallHeads $heads, private readonly Clock $clock) {}

    /**
     * @return Paginated<array<string, mixed>> of OfficeConsultRow
     *
     * @throws InvalidListQuery 422
     */
    public function handle(Request $request): Paginated
    {
        $page = $this->heads->ofDay($request, DhakaTime::date($this->clock->now()));
        $consults = Consult::query()->whereIn('booking_id', array_column($page->data, 'bookingId'))->get()->keyBy('booking_id');
        $sessions = CallSession::query()->whereIn('consult_id', $consults->pluck('id'))->get(['id', 'consult_id', 'together_seconds']);
        $ids = $sessions->pluck('id');
        $breaks = CallDrop::query()->whereIn('call_session_id', $ids)->selectRaw('call_session_id, count(*) AS breaks')->groupBy('call_session_id')->pluck('breaks', 'call_session_id');
        $tried = CallParticipant::query()->whereIn('call_session_id', $ids)->whereNotNull('tried_at')->pluck('call_session_id')->flip();

        /** @var list<array<string, mixed>> $rows */
        $rows = [];
        foreach ($page->data as $head) {
            $consult = $consults->get($head['bookingId']);
            if ($consult === null) {
                continue;
            }
            $own = $sessions->where('consult_id', $consult->id);
            $rows[] = [
                'number' => $head['number'],
                'doctorName' => $head['doctorName'],
                'startsAt' => $head['startsAt']?->toIso8601ZuluString(),
                'status' => $consult->status,
                'rooms' => $own->count(),
                'togetherSeconds' => (int) $own->sum('together_seconds'),
                'breaks' => (int) $own->sum(static fn (CallSession $one): int => (int) ($breaks[$one->id] ?? 0)),
                'hasTried' => $own->contains(static fn (CallSession $one): bool => isset($tried[$one->id])),
                'quality' => $consult->quality_summary['quality'] ?? null,
                'waitsForOffice' => WaitsForOffice::is($consult),
                'url' => "/admin/consults/{$consult->id}/call",
            ];
        }

        return new Paginated($rows, $page->meta, $page->links);
    }
}
