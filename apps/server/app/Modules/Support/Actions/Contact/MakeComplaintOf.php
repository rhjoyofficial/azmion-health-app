<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Contact;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Support\Actions\Complaints\FileComplaint;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Support\CaseNumber;
use App\Modules\Support\Support\ComplaintHistory;
use App\Modules\Support\Support\ComplaintNews;
use App\Modules\Support\Support\ComplaintParties;
use App\Modules\Support\Support\ContactReaders;
use App\Modules\Support\Support\SupportProblem;
use Illuminate\Support\Facades\DB;

/**
 * "Make it a complaint" (plan-WP-15 decision 32): an admin or the medical lead opens a real one of a message of the contact page, with a
 * number, a date and its history. The words are taken over as they are sealed, letter for letter; the database refuses any others
 * (015025). The date counts from the day the person wrote.
 */
final class MakeComplaintOf
{
    public function __construct(
        private readonly ContactDesk $desk,
        private readonly ContactReaders $readers,
        private readonly MoveContactMessage $move,
        private readonly FileComplaint $file,
        private readonly CaseNumber $numbers,
        private readonly ComplaintHistory $history,
        private readonly ComplaintNews $news,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  string|null  $doctorId  whom it is about: a doctor, or one of ours, or nobody is named
     * @param  string|null  $colleagueId  a staff login
     *
     * @throws SupportProblem
     */
    public function handle(User $staff, string $id, string $topic, bool $isClinical, ?string $doctorId, ?string $colleagueId): Complaint
    {
        // First the 404 of whoever may not open it: any other word would say that it is there.
        $this->desk->find($staff, $id);
        if (! $this->readers->isLead($staff)) {
            throw new SupportProblem('lead_only');
        }
        $doctorLogin = null;
        if ($doctorId !== null) {
            $doctorLogin = DB::table('doctors')->where('id', $doctorId)->whereNull('erased_at')->value('user_id') ?? throw new SupportProblem('doctor_unknown', 422, 'doctor');
        }
        if ($colleagueId !== null && ! User::query()->whereKey($colleagueId)->where('account_kind', 'staff')->exists()) {
            throw new SupportProblem('colleague_unknown', 422, 'about');
        }
        foreach (['doctor' => $doctorLogin, 'about' => $colleagueId] as $field => $login) {
            if ($login !== null && ComplaintParties::isSamePerson($staff, $login)) {
                throw new SupportProblem('about_yourself', 409, $field);
            }
        }

        return DB::transaction(function () use ($staff, $id, $topic, $isClinical, $doctorId, $colleagueId): Complaint {
            $message = $this->desk->toEnd($staff, $id);
            $now = $this->clock->now();
            $complaint = new Complaint([
                'number' => $this->numbers->forComplaint(), 'raised_by' => $staff->id, 'category' => $topic, 'clinical' => $isClinical, 'contact_message_id' => $message->id,
                'about_doctor_id' => $doctorId, 'about_user_id' => $colleagueId, 'status' => 'open', 'due_at' => $this->file->dueFrom($message->created_at),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $complaint->setRawAttributes([...$complaint->getAttributes(), 'description_enc' => $message->getRawOriginal('body_enc')]);
            $complaint->save();
            $complaint->refresh();
            $this->history->begin($complaint, $staff);
            $this->move->end($message, $staff, 'done', $complaint->number);
            $this->news->waits($complaint);

            return $complaint;
        }, 3);
    }
}
