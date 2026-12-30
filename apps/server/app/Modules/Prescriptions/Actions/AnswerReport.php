<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions;

use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\DoctorPortal\Support\ReportChat;
use App\Modules\DoctorPortal\Support\ReportChats;
use App\Modules\Prescriptions\Support\ReportAccess;
use App\Modules\Prescriptions\Support\ReportNotices;
use App\Modules\Prescriptions\Support\RxProblem;
use Illuminate\Support\Facades\DB;

/**
 * The doctor answers a report, once, in writing or with "come for a visit", or both (plan-WP-17 decision 39). The visit is a follow-up that
 * the patient books and pays like any other: nothing is booked here. The name and the BMDC number stand as they are at this moment.
 */
final readonly class AnswerReport
{
    public function __construct(private ReportAccess $access, private ReportChats $chats, private StillSignedIn $signedIn, private ReportNotices $notices, private Clock $clock) {}

    /** @throws RxProblem report_answered */
    public function handle(User $doctor, string $chatId, ?string $text, bool $offersVisit): ReportChat
    {
        $id = $this->access->forDoctor($doctor, $chatId)->id;

        return DB::transaction(function () use ($doctor, $id, $text, $offersVisit): ReportChat {
            $this->signedIn->assert($doctor->id);
            $chat = $this->chats->lock($id);
            $this->access->forDoctor($doctor, $id);
            if ($chat->answeredAt !== null) {
                throw new RxProblem('report_answered');
            }
            $own = DB::table('doctors')->where('id', $chat->doctorId)->first(['title', 'full_name', 'bmdc_number']);
            $this->chats->answer($chat, $doctor->id, trim(trim((string) $own?->title).' '.$own?->full_name), (string) $own?->bmdc_number, $text, $offersVisit, $this->clock->now());
            $this->notices->answered($chat);

            return $this->chats->lock($id);
        }, 3);
    }
}
