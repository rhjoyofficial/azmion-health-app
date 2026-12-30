<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Notify\BesideTheChange;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Time\DateFormat;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Calls\Support\ConsultState;
use App\Modules\DoctorPortal\Support\ReportChat;
use Illuminate\Support\Facades\DB;

/** The two notices about a report after a consult (plan-WP-17 decision 39), in the app alone: no word of the note, of a paper or of the answer. */
final readonly class ReportNotices
{
    public function __construct(private Notifier $notifier, private PersonSide $side, private ReportAccess $access) {}

    /** To the doctor, for each sending: papers can follow until the answer. */
    public function sent(ReportChat $chat, ConsultState $consult, string $sending): void
    {
        $doctor = User::query()->whereKey(DB::table('doctors')->where('id', $chat->doctorId)->value('user_id'))->first();
        if ($doctor !== null) {
            $this->tell($doctor, 'prescription.report_sent', $chat, ['date' => $consult->endedAt === null ? '' : DateFormat::date(DhakaTime::toDhaka($consult->endedAt))], null, $sending);
        }
    }

    /** To the person or the managers of the family; never to somebody the consult is hidden from. */
    public function answered(ReportChat $chat): void
    {
        $values = ['person' => Patient::get($chat->personId)->name];
        foreach (User::query()->whereIn('id', $this->side->userIds($chat->personId, Scope::Prescriptions))->orderBy('id')->get() as $user) {
            if ($this->access->basis($user, $chat->personId, $chat->consultId) !== null) {
                $this->tell($user, 'prescription.report_answered', $chat, $values, $chat->personId, 'once');
            }
        }
    }

    /** @param  array<string, string>  $values */
    private function tell(User $user, string $key, ReportChat $chat, array $values, ?string $personId, string $which): void
    {
        BesideTheChange::write(fn (): ?Notification => $this->notifier->notify(
            $user, $key, $values, new NotificationLink('report', $chat->id), $personId,
            once: implode(':', [$key, $chat->id, $which, $user->id]), about: new MessageAbout('doctor_chat', $chat->id),
        ));
    }
}
