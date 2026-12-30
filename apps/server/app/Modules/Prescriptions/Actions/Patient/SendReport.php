<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Patient;

use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\DoctorPortal\Support\ReportChat;
use App\Modules\DoctorPortal\Support\ReportChats;
use App\Modules\Prescriptions\Support\ReportAccess;
use App\Modules\Prescriptions\Support\ReportNotices;
use App\Modules\Prescriptions\Support\RxLocks;
use App\Modules\Prescriptions\Support\RxProblem;
use App\Modules\Vault\Actions\Shares\ShareEnd;
use App\Modules\Vault\Actions\Shares\ShareItemsWithDoctor;
use App\Modules\Vault\Support\ReportPapers;
use App\Modules\Vault\Support\VaultProblem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Shows a report to the doctor of a consult (plan-WP-17 decision 39): papers of the record and a note, free, until the window of the consult
 * ends. No slot, no call, no booking. One for each consult; more papers can follow until the doctor has answered. The papers are shared with
 * this doctor until the same end, or until the answer is due when that is later. The locks: person, consult, chat, papers.
 */
final readonly class SendReport
{
    public function __construct(
        private ReportAccess $access,
        private PersonGuard $guard,
        private StillSignedIn $signedIn,
        private RxLocks $locks,
        private ReportChats $chats,
        private ReportPapers $papers,
        private ShareItemsWithDoctor $share,
        private ReportNotices $notices,
        private SettingsService $settings,
        private Clock $clock,
    ) {}

    /**
     * @param  list<string>  $itemIds  papers of the record
     *
     * @throws RxProblem report_closed, report_answered
     * @throws VaultProblem a paper that cannot be shared, a doctor who is not there any more
     */
    public function handle(User $by, string $consultId, array $itemIds, ?string $note): ReportChat
    {
        [$seen] = $this->access->consult($by, $consultId);
        $ids = array_values(array_unique(array_map(strtolower(...), $itemIds)));

        return DB::transaction(function () use ($by, $consultId, $seen, $ids, $note): ReportChat {
            $this->guard->hold($seen->personId);
            $this->signedIn->assert($by->id);
            // Asked again behind the lock: the right may have ended in between.
            $this->access->consult($by, $consultId);
            $consult = $this->locks->consult($seen->id);
            $now = $this->clock->now();
            if (! $this->access->isOpen($consult) || $consult->doctorId === null || $consult->followupUntil === null) {
                throw new RxProblem('report_closed');
            }
            $there = $this->chats->ofConsult($consult->id);
            $chat = $there === null
                ? $this->chats->open($consult->personId, $consult->id, $consult->doctorId, $now, $now->addHours($this->settings->int('followup.report_answer_hours')))
                : $this->chats->lock($there->id);
            if ($chat->answeredAt !== null) {
                throw new RxProblem('report_answered');
            }

            $this->share->handle($by, $consult->personId, $ids, $chat->doctorId, ShareEnd::fixed(ReportAccess::papersUntil($consult, $chat->dueAt)), tellDoctor: false);
            $files = array_values(array_diff($this->papers->filesOf($consult->personId, $ids), $this->chats->files($chat->id)));
            if ($files === [] && $note === null) {
                // Sent before, all of them: nothing is new and nobody is told.
                return $chat;
            }
            $this->chats->add($chat, $by->id, $note, $files, $now);
            $this->notices->sent($chat, $consult, (string) Str::uuid7());

            return $chat;
        }, 3);
    }
}
