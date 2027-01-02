<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Models\User;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\ComplaintStatement;
use Illuminate\Support\Facades\DB;

/**
 * Who hears what about a complaint (plan-WP-15 decisions 27 to 30). No text says what it is about. Nobody of ours who is a party hears
 * anything, and nobody outside hears of one that came from the contact page: that message would reach our own people.
 */
final class ComplaintNews
{
    public const string ANSWERED = 'complaint.answered';

    public const string WAITING = 'staff.complaint_waiting';

    public const string NEWS = 'staff.complaint_news';

    public const string SOON = 'staff.complaint_due_soon';

    public const string LATE = 'staff.complaint_late';

    public const string ESCALATED = 'staff.complaint_escalated';

    public const string QUESTION = 'doctor.question_waiting';

    public function __construct(private readonly Notifier $notifier, private readonly OwnComplaint $own, private readonly StaffAlarm $alarm) {}

    /** A new one, or one that lies on the desk again. */
    public function waits(Complaint $complaint): void
    {
        $this->tell(ComplaintReaders::desk($complaint), self::WAITING, $complaint);
    }

    /** To whoever handles it; to the desk when nobody does. */
    public function toHandler(Complaint $complaint, string $key): void
    {
        $handler = $complaint->assigned_to === null ? null : $complaint->assignee()->where('status', 'active')->first();
        $this->tell($handler === null || ComplaintParties::isParty($complaint, $handler) ? ComplaintReaders::desk($complaint) : [$handler], $key, $complaint);
    }

    public function toAdmins(Complaint $complaint, string $key): void
    {
        $this->tell(ComplaintReaders::admins($complaint), $key, $complaint);
    }

    /** Operations may not read the words, so those who may are told by name of the thing; the SMS goes to the phones of the night. */
    public function danger(Complaint $complaint): void
    {
        $roles = ComplaintReaders::roles($complaint->category, $complaint->clinical, $complaint->contact_message_id !== null);
        if (! in_array('OPS', $roles, true)) {
            $this->tell(ComplaintReaders::desk($complaint), StaffAlarm::TEXT, $complaint, ['count' => $this->alarm->waiting()]);
        }
    }

    /** To whoever filed it, while they may read it, and to the person whom it names. */
    public function answered(Complaint $complaint): void
    {
        if ($complaint->contact_message_id !== null) {
            return;
        }
        $readers = User::query()->where('status', 'active')->where(fn ($any) => $any->whereKey($complaint->raised_by)
            ->orWhereIn('id', DB::table('persons')->select('user_id')->where('id', $complaint->person_id)))->orderBy('id')->get();
        foreach ($readers as $reader) {
            if ($this->own->readsAnswers($reader, $complaint)) {
                $this->notifier->notify($reader, self::ANSWERED, [], new NotificationLink('complaint', $complaint->id));
            }
        }
    }

    public function asks(ComplaintStatement $question): void
    {
        $doctor = User::query()->whereIn('id', DB::table('doctors')->select('user_id')->where('id', $question->doctor_id))->first();
        if ($doctor !== null) {
            $this->notifier->notify($doctor, self::QUESTION, [], new NotificationLink('complaint_question', $question->id));
        }
    }

    /**
     * @param  list<User>  $staff
     * @param  array<string, int>  $values
     */
    private function tell(array $staff, string $key, Complaint $complaint, array $values = []): void
    {
        foreach ($staff as $one) {
            $this->notifier->notify($one, $key, $values, new NotificationLink('complaint_case', $complaint->id));
        }
    }
}
