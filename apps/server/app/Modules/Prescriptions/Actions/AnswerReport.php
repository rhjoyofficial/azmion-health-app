<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions;

use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\DoctorPortal\Support\ReportChat;
use App\Modules\DoctorPortal\Support\ReportChats;
use App\Modules\Prescriptions\Support\ReportAccess;
use App\Modules\Prescriptions\Support\ReportNotices;
use App\Modules\Prescriptions\Support\RxLocks;
use App\Modules\Prescriptions\Support\RxProblem;
use App\Modules\Vault\Actions\Shares\EndReportShares;
use Illuminate\Support\Facades\DB;

/**
 * The doctor answers a report, once, in writing or with "come for a visit", or both (plan-WP-17 decision 39). The visit is a follow-up that
 * the patient books and pays like any other: nothing is booked here. The name and the BMDC number stand as they are at this moment.
 * Papers that are open longer than the window, because the answer was due later, close with it. The locks: person, chat, as in SendReport.
 */
final readonly class AnswerReport
{
    public function __construct(private ReportAccess $access, private ReportChats $chats, private ConsultStates $consults, private StillSignedIn $signedIn, private RxLocks $locks, private EndReportShares $shares, private ReportNotices $notices, private Clock $clock) {}

    /** @throws RxProblem report_answered */
    public function handle(User $doctor, string $chatId, ?string $text, bool $offersVisit): ReportChat
    {
        $seen = $this->access->forDoctor($doctor, $chatId);
        $id = $seen->id;

        return DB::transaction(function () use ($doctor, $seen, $id, $text, $offersVisit): ReportChat {
            $this->locks->person($seen->personId);
            $this->signedIn->assert($doctor->id);
            $chat = $this->chats->lock($id);
            $this->access->forDoctor($doctor, $id);
            if ($chat->answeredAt !== null) {
                throw new RxProblem('report_answered');
            }
            $own = DB::table('doctors')->where('id', $chat->doctorId)->first(['title', 'full_name', 'bmdc_number']);
            $this->chats->answer($chat, $doctor->id, trim(trim((string) $own?->title).' '.$own?->full_name), (string) $own?->bmdc_number, $text, $offersVisit, $this->clock->now());
            $windowEnd = $this->consults->get($chat->consultId)->followupUntil;
            if ($windowEnd?->isBefore($chat->dueAt) === true) {
                $this->shares->handle($chat->personId, $chat->doctorId, $this->chats->files($chat->id), $chat->dueAt, $windowEnd);
            }
            $this->notices->answered($chat);

            return $this->chats->lock($id);
        }, 3);
    }
}
