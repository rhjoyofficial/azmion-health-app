<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Helper;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\AI\Support\Helper\HelperPermissions;
use App\Modules\AI\Support\Helper\HelperProblem;
use App\Modules\AI\Support\Helper\HelperReplies;
use App\Modules\AI\Support\Helper\MedicineLines;
use App\Modules\AI\Support\Helper\Talks;
use App\Modules\DoctorPortal\Support\HelperChats;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Support\DoctorsOnDuty;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * A talk goes to a doctor on duty (FR-AIP-06, plan-WP-21 decisions 14 to 16): the lines the person left ticked, and the level, which they
 * cannot leave out. Never a word of the helper, and never the name of a medicine out of a prescription: more people may read the case than
 * the prescription, and the doctor sees the medicines beside it.
 */
final readonly class SendTalkToDoctor
{
    public const string SWITCH = 'helper.own_condition_to_duty_doctor';

    public function __construct(private Talks $talks, private HelperChats $chats, private HelperReplies $replies, private MedicineLines $medicines, private DoctorsOnDuty $onDuty,
        private SettingsService $settings, private AuditLogger $audit, private Clock $clock) {}

    /**
     * @param  list<string>  $lineIds  what the person left ticked
     * @return string the id of the case; the one that waits already, when there is one
     */
    public function handle(User $user, string $talkId, array $lineIds): string
    {
        Gate::forUser($user)->authorize(HelperPermissions::SEND);
        $talk = $this->talks->mine($user, $talkId);

        return DB::transaction(function () use ($user, $talk, $lineIds): string {
            $talk = $this->talks->hold($talk->id);
            $isDanger = $talk->highest_triage === Talks::DANGER;
            $waiting = $this->chats->waiting($talk->id);
            // A danger never waits for money (RT-47): a free case takes the place of the one that nobody has paid yet.
            if ($waiting !== null && ! ($isDanger && $this->chats->endUnpaid($waiting, 'danger'))) {
                return $waiting;
            }
            $this->mustBePossible($user, $talk);
            $words = $this->words($user, $talk, $lineIds);
            if ($words === []) {
                throw new HelperProblem('helper_no_lines', 422);
            }
            $now = $this->clock->now();
            $due = $isDanger ? $now->addMinutes($this->settings->int('doctor_chat.danger_answer_minutes')) : $now->addHours($this->settings->int('doctor_chat.answer_hours'));
            $chat = $this->chats->open($talk->person_id, $talk->id, $user->id, $talk->highest_triage, $words, $now, $due, $this->feeTaka($talk), $now->addMinutes($this->settings->int('booking.hold_minutes')));
            $this->replies->sent($talk, $chat->id, $chat->fee_taka > 0);
            $this->audit->audit('doctor_chat.sent', $chat, after: ['origin' => HelperChats::ORIGIN, 'lines' => count($words), 'level' => $talk->highest_triage, 'fee_taka' => $chat->fee_taka]);

            return $chat->id;
        }, 3);
    }

    /** What it costs to send this talk now. */
    public function feeTaka(AiChatSession $talk): int
    {
        return $talk->highest_triage === Talks::DANGER ? 0 : $this->settings->int('doctor_chat.fee_taka');
    }

    public function isOn(): bool
    {
        return $this->settings->fresh(self::SWITCH) === true;
    }

    /** The inbox belongs to the shift "a doctor now": its doctors take the cases. */
    public function isSomebodyThere(): bool
    {
        return $this->onDuty->now(ShiftKind::InstantGp) !== [];
    }

    private function mustBePossible(User $user, AiChatSession $talk): void
    {
        if (! $this->isOn()) {
            throw new HelperProblem('helper_send_off');
        }
        if ($talk->closed_at !== null) {
            throw new HelperProblem('helper_talk_over');
        }
        if (! $this->isSomebodyThere()) {
            throw new HelperProblem('helper_nobody_on_duty');
        }
        if ($talk->highest_triage !== Talks::DANGER && $this->sentToday($user) >= $this->settings->int('ai.helper.sends_per_day')) {
            throw new HelperProblem('helper_sent_enough', 429);
        }
    }

    /** Of this login, since midnight in Dhaka, without the talks with a danger. Two talks sent in the same moment may both pass: one too many harms nobody. */
    private function sentToday(User $user): int
    {
        $midnight = DhakaTime::dayStart($this->clock->now());
        $talks = AiChatSession::query()->where('user_id', $user->id)->where('highest_triage', '<>', Talks::DANGER)->where('last_message_at', '>=', $midnight)->pluck('id')->all();

        return $this->chats->sentSince(array_values($talks), $midnight);
    }

    /**
     * @param  list<string>  $lineIds
     * @return list<string>
     */
    private function words(User $user, AiChatSession $talk, array $lineIds): array
    {
        $lines = AiChatMessage::query()->where('session_id', $talk->id)->where('role', 'user')->whereKey($lineIds)->orderBy('sent_at')->get();
        if ($lines->count() !== count(array_unique($lineIds))) {
            throw new HelperProblem('helper_no_lines', 422);
        }

        return array_values($lines->map(fn (AiChatMessage $line): string => $this->medicines->toSend($user, $talk, $line))->all());
    }
}
