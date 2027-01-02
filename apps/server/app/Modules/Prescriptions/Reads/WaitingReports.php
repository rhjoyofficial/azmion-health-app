<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Reads;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Time\Clock;
use App\Modules\DoctorPortal\Support\ReportChat;
use App\Modules\DoctorPortal\Support\ReportChats;
use Illuminate\Support\Facades\DB;

/**
 * Reports after a consult that nobody has answered (plan-WP-17 decision 39): of one doctor, and for the office those whose hours are over
 * (`followup.report_answer_hours`; the list itself is WP-24). Never a word of a note, nor the title of a paper.
 */
final readonly class WaitingReports
{
    public function __construct(private ReportChats $chats, private Clock $clock) {}

    /** @return Paginated<array{id: string, name: string, sentAt: string, dueAt: string, isLate: bool, url: string}> the soonest end first */
    public function for(string $doctorId, ListQuery $query): Paginated
    {
        return $this->rows($this->chats->waitingFor($doctorId, $query));
    }

    /**
     * The caller asks the right and writes the access log.
     *
     * @return Paginated<array{id: string, name: string, sentAt: string, dueAt: string, isLate: bool, url: string}>
     */
    public function forOffice(ListQuery $query): Paginated
    {
        return $this->rows($this->chats->late($this->clock->now(), $query));
    }

    /**
     * @param  Paginated<ReportChat>  $chats
     * @return Paginated<array{id: string, name: string, sentAt: string, dueAt: string, isLate: bool, url: string}>
     */
    private function rows(Paginated $chats): Paginated
    {
        $names = DB::table('persons')->whereIn('id', array_column($chats->data, 'personId'))->pluck('display_name', 'id')->all();
        $now = $this->clock->now();

        return $chats->through(static fn (ReportChat $chat): array => [
            'id' => $chat->id, 'name' => (string) ($names[$chat->personId] ?? ''), 'sentAt' => $chat->sentAt->toIso8601ZuluString(), 'dueAt' => $chat->dueAt->toIso8601ZuluString(),
            'isLate' => $chat->dueAt->lessThanOrEqualTo($now), 'url' => "/console/reports/{$chat->id}",
        ]);
    }
}
