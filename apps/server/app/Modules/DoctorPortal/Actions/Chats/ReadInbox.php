<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Chats;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PatientProfile;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Booking\Support\DutyPost;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\DoctorPortal\Models\DoctorChatMessage;
use App\Modules\DoctorPortal\Support\HelperChats;
use App\Modules\DoctorPortal\Support\InboxChats;
use App\Modules\DoctorPortal\Support\WorkPermissions;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Doctors\Support\BookedWith;
use App\Modules\Foundation\Support\EmergencyWindows;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The inbox of the chats (plan-WP-19 decision 24, FR-DPT-07). What waits shows only since when and until when: a name or a word would let
 * a doctor pick. After "I take it" come the name and the words, and each opening is written into the access log. Whoever only leads the
 * shift and may not answer sees which doctor has a chat and until when, to give it to another one, and nothing else.
 */
final readonly class ReadInbox
{
    public function __construct(
        private DutyPost $post,
        private BookedWith $doctors,
        private PatientProfile $profiles,
        private AccessLogger $access,
        private Clock $clock,
    ) {}

    /** @return array<string, mixed> WorkInbox */
    public function handle(User $user): array
    {
        $mayAnswer = Gate::forUser($user)->allows(WorkPermissions::CHAT_ANSWER);
        if (! $mayAnswer) {
            Gate::forUser($user)->authorize(BookingPermissions::QUEUE_ASSIGN);
        }
        $doctorId = ApprovedDoctor::idOf($user) ?? throw new NotFoundHttpException;
        $seat = $this->post->of($doctorId);
        $leads = self::leads($user, $seat);
        if (! $mayAnswer) {
            return ['serverNow' => $this->clock->now()->toIso8601ZuluString(), 'mayAnswer' => false, 'isOnShift' => $leads, 'waiting' => [], 'mine' => [],
                'ofShift' => $leads ? $this->ofShift($seat['shiftId'], null) : []];
        }
        $mayClaim = $seat !== null && Gate::forUser($user)->allows(WorkPermissions::CHAT_CLAIM);
        $mine = InboxChats::query()->where('assigned_doctor_id', $doctorId)->whereIn('status', ['assigned', 'answered'])
            ->orderByRaw("CASE status WHEN 'assigned' THEN 0 ELSE 1 END")->orderBy('sla_due_at')->orderBy('id')->limit(InboxChats::ROWS)->get();
        $names = DB::table('persons')->whereIn('id', $mine->pluck('person_id'))->pluck('display_name', 'id');

        return [
            'serverNow' => $this->clock->now()->toIso8601ZuluString(),
            'mayAnswer' => true,
            'isOnShift' => $seat !== null,
            'waiting' => ! $mayClaim && ! $leads ? [] : array_values(InboxChats::query()->where('status', 'waiting')->orderBy('sla_due_at')->orderBy('id')->limit(InboxChats::ROWS)->get()
                ->map(static fn (DoctorChat $chat): array => [...self::times($chat), 'claimUrl' => $mayClaim ? "/console/chats/{$chat->id}/claim" : null])->all()),
            'mine' => array_values($mine->map(static fn (DoctorChat $chat): array => [...self::times($chat), 'patientName' => $names[$chat->person_id] ?? null,
                'status' => $chat->status, 'url' => "/console/chats/{$chat->id}"])->all()),
            'ofShift' => $leads ? $this->ofShift($seat['shiftId'], $doctorId) : [],
        ];
    }

    /** @return array<string, mixed> WorkChat; its line in the access log is written before the answer leaves */
    public function open(User $user, string $chatId): array
    {
        $doctorId = $this->doctor($user);
        $chat = Str::isUuid($chatId) ? InboxChats::query()->whereKey(strtolower($chatId))->where('assigned_doctor_id', $doctorId)->whereIn('status', ['assigned', 'answered'])->first() : null;
        $profile = $chat === null ? null : $this->profiles->of($chat->person_id);
        if ($chat === null || $profile === null) {
            throw new NotFoundHttpException;
        }
        $this->access->log($chat->person_id, $chat, AccessBasis::Consult);
        $lines = $chat->messages()->orderBy('sent_at')->orderBy('id')->get();

        return [
            ...self::times($chat),
            'status' => $chat->status,
            'patient' => ['name' => $profile['name'], 'age' => $profile['age'], 'sex' => $profile['sex'], 'allergies' => array_column($profile['allergies'], 'words')],
            'helperLevel' => $lines->map(HelperChats::levelOf(...))->first(static fn (?string $level): bool => $level !== null),
            'lines' => array_values($lines->filter(static fn (DoctorChatMessage $one): bool => HelperChats::levelOf($one) === null)->map(static fn (DoctorChatMessage $one): array => [
                'id' => $one->id, 'side' => $one->sender_side, 'text' => $one->body_enc, 'hasFile' => $one->file_id !== null,
                'doctor' => $one->doctor_name_snapshot === null ? null : "{$one->doctor_name_snapshot}, BMDC {$one->bmdc_snapshot}", 'at' => $one->sent_at->toIso8601ZuluString(),
            ])->all()),
            'urls' => ['answer' => "/console/chats/{$chat->id}/answer", 'giveBack' => $chat->status === 'assigned' ? "/console/chats/{$chat->id}/give-back" : null,
                'emergency' => $chat->status === 'assigned' ? EmergencyWindows::askUrl($user, 'doctor_chat', $chat->id) : null, 'back' => '/console/chats'],
        ];
    }

    /**
     * What this login can do something about, for the home page: its own chats and those that wait, or for whoever only leads the shift
     * what its doctors have.
     *
     * @param  array{shiftId: string, isSupervisor: bool, ...}|null  $seat
     */
    public function count(User $user, string $doctorId, ?array $seat): int
    {
        if (Gate::forUser($user)->denies(WorkPermissions::CHAT_ANSWER)) {
            return self::leads($user, $seat) ? self::held($seat['shiftId'], null)->count() : 0;
        }

        return InboxChats::query()->where(fn ($chat) => $chat->where(fn ($own) => $own->where('status', 'assigned')->where('assigned_doctor_id', $doctorId))
            ->when($seat !== null, fn ($either) => $either->orWhere('status', 'waiting')))->count();
    }

    private function doctor(User $user): string
    {
        Gate::forUser($user)->authorize(WorkPermissions::CHAT_ANSWER);

        return ApprovedDoctor::idOf($user) ?? throw new NotFoundHttpException;
    }

    /**
     * @phpstan-assert-if-true !null $seat
     *
     * @param  array{isSupervisor: bool, ...}|null  $seat
     */
    private static function leads(User $user, ?array $seat): bool
    {
        return $seat !== null && $seat['isSupervisor'] && Gate::forUser($user)->allows(BookingPermissions::QUEUE_ASSIGN);
    }

    /** @return Builder<DoctorChat> what the doctors of this shift hold, without the own ones of this doctor */
    private static function held(string $shiftId, ?string $exceptDoctorId): Builder
    {
        return InboxChats::query()->where('claimed_shift_id', $shiftId)->where('status', 'assigned')
            ->when($exceptDoctorId !== null, fn ($chats) => $chats->where('assigned_doctor_id', '<>', $exceptDoctorId));
    }

    /** @return list<array<string, mixed>> what the others of this shift hold: who and until when, nothing of the patient */
    private function ofShift(string $shiftId, ?string $exceptDoctorId): array
    {
        $chats = self::held($shiftId, $exceptDoctorId)
            ->orderBy('sla_due_at')->orderBy('id')->limit(InboxChats::ROWS)->get();
        $names = $this->doctors->doctors(array_values(array_unique($chats->pluck('assigned_doctor_id')->all())));

        return array_values($chats->map(static fn (DoctorChat $chat): array => [...self::times($chat), 'doctorName' => $names[$chat->assigned_doctor_id]['name'] ?? null,
            'takeBackUrl' => "/console/chats/{$chat->id}/take-back"])->all());
    }

    /** @return array{id: string, since: string, dueAt: string} */
    private static function times(DoctorChat $chat): array
    {
        return ['id' => $chat->id, 'since' => $chat->created_at->toIso8601ZuluString(), 'dueAt' => $chat->sla_due_at->toIso8601ZuluString()];
    }
}
