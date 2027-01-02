<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Helper;

use App\Models\User;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\AI\Models\HelperTopic;
use App\Modules\AI\Support\Helper\HelperReplies;
use App\Modules\AI\Support\Helper\MedicineLines;
use App\Modules\AI\Support\Helper\ReportValues;
use App\Modules\AI\Support\Helper\Talks;
use App\Modules\AI\Support\Helper\TalkTasks;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\DoctorPortal\Support\HelperChats;
use App\Modules\Support\Actions\EmergencyHelp;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/** A talk as its writer sees it (HelperTalk in helper-pages.d.ts): the newest lines, or the ones before a line that is named. */
final readonly class ShowTalk
{
    private const int LINES = 50;

    public function __construct(private Talks $talks, private TalkTasks $tasks, private EmergencyHelp $help, private BookingAccess $places, private MedicineLines $medicines, private ReportValues $values,
        private SendTalkToDoctor $send, private HelperChats $chats) {}

    /** @return array<string, mixed> */
    public function handle(User $user, string $talkId, ?string $before = null): array
    {
        $talk = $this->talks->mine($user, $talkId);
        $lines = AiChatMessage::query()->where('session_id', $talk->id)
            ->when($before !== null, fn ($older) => $older->whereRaw('(sent_at, id) < (SELECT b.sent_at, b.id FROM ai_chat_messages b WHERE b.session_id = ? AND b.id = ?)', [$talk->id, $before]))
            ->orderByDesc('sent_at')->orderByDesc('id')->limit(self::LINES + 1)->get();
        $isDanger = $talk->highest_triage === Talks::DANGER;
        $chatId = $this->chats->newest($talk->id, $isDanger);
        $sent = $this->chats->standing(array_values(array_unique(array_filter([$chatId, ...$lines->pluck('doctor_chat_id')->all()]))));

        return [
            'id' => $talk->id,
            'personId' => $talk->person_id,
            'level' => $talk->highest_triage,
            'isOpen' => $talk->closed_at === null,
            'isWaiting' => $talk->closed_at === null && ! $isDanger && $this->tasks->areOpen($talk),
            'lines' => $this->rows($user, $talk, $lines->take(self::LINES)->reverse()->values(), $sent),
            'hasMore' => $lines->count() > self::LINES,
            'doctor' => [...$this->doctor($talk), 'chatId' => $chatId, 'fee' => $sent[$chatId]['fee'] ?? null],
            'help' => $isDanger ? $this->helpFor($user, $talk) : null,
        ];
    }

    /** @return array{canSend: bool, isOnDuty: bool, feeTaka: int} */
    private function doctor(AiChatSession $talk): array
    {
        $canSend = $talk->closed_at === null && $this->send->isOn();

        return ['canSend' => $canSend, 'isOnDuty' => $canSend && $this->send->isSomebodyThere(), 'feeTaka' => $this->send->feeTaka($talk)];
    }

    /**
     * 999, the helplines and the hospitals near the person.
     *
     * @return array<string, mixed>
     */
    public function helpFor(User $user, AiChatSession $talk): array
    {
        return $this->help->handle($this->places->homeArea($user, $talk->person_id));
    }

    /**
     * @param  Collection<int, AiChatMessage>  $lines
     * @param  array<string, array<string, mixed>>  $sent  where the cases of this talk stand
     * @return list<array<string, mixed>>
     */
    private function rows(User $user, AiChatSession $talk, Collection $lines, array $sent): array
    {
        $topics = HelperTopic::query()->whereKey($lines->where('source_type', 'helper_topic')->pluck('source_id')->unique()->all())->get(['id', 'title_bn', 'title_en', 'speciality_id'])->keyBy('id');
        $kinds = DB::table('specialities')->whereIn('id', [...$topics->pluck('speciality_id')->filter()->all(), ...$lines->where('source_type', 'speciality')->pluck('source_id')->all()])
            ->get(['id', 'slug', 'name_bn', 'name_en'])->keyBy('id');

        $medicines = $this->medicines->of($user, $talk, $lines);
        $values = $this->values->of($user, $talk, $lines);

        return array_values($lines->map(function (AiChatMessage $line) use ($talk, $topics, $kinds, $medicines, $values, $sent): array {
            $topic = $line->source_type === 'helper_topic' ? $topics->get($line->source_id) : null;
            /** @var stdClass|null $kind */
            $kind = $kinds->get($line->source_type === 'speciality' ? $line->source_id : $topic?->speciality_id);

            return [
                'id' => $line->id,
                'isMe' => $line->role === 'user',
                'kind' => $medicines[$line->id]['kind'] ?? $values[$line->id]['kind'] ?? self::kind($line),
                'text' => $medicines[$line->id]['text'] ?? $values[$line->id]['text'] ?? (isset($sent[$line->doctor_chat_id]) ? HelperReplies::sentWords($talk->user_id, $sent[$line->doctor_chat_id]['state']) : $line->body_enc),
                'refusedFor' => $line->refusal_reason,
                'topic' => $topic === null ? null : ['titleBn' => $topic->title_bn, 'titleEn' => $topic->title_en],
                'content' => $medicines[$line->id]['content'] ?? null,
                'doctorKind' => $kind === null ? null : ['slug' => $kind->slug, 'nameBn' => $kind->name_bn, 'nameEn' => $kind->name_en],
                'sentAt' => $line->sent_at->toIso8601ZuluString(),
            ];
        })->all());
    }

    private static function kind(AiChatMessage $line): string
    {
        return match (true) {
            $line->role === 'user' => 'question',
            $line->doctor_chat_id !== null => 'sent',
            $line->refused => 'refused',
            $line->triage_class === Talks::DANGER => 'danger',
            $line->triage_class === 'beyond_normal' => 'beyond_normal',
            $line->source_type === 'speciality' => 'doctor_kind',
            default => 'topic',
        };
    }
}
