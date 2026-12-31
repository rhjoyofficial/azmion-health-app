<?php

declare(strict_types=1);

namespace App\Modules\AI\DataRights;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Models\User;
use App\Modules\Accounts\Support\Sections\SectionPart;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\AI\Support\Helper\MedicineLines;
use Illuminate\Support\Facades\DB;

/**
 * The talks with the helper (plan-WP-21, "Data"). The words go to the login that wrote them and to nobody else: of a talk that another one
 * wrote about this person, the copy only says that there are some. At an erasure they stay until their time is over (EndOldTalks): nobody can
 * open them any more, because nobody may act for the person.
 */
final class ChatsSection implements PersonDataSection
{
    public const string KEY = 'ai.chats';

    private const string KEPT = 'retention.ai_chat.days, a talk with a danger sign retention.ai_chat_danger.years, plan-WP-21 decision 24';

    public function __construct(private readonly MedicineLines $medicines) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['ai_chat_sessions'];
    }

    public function export(string $personId, ExportBundle $bundle): void
    {
        $part = new SectionPart;
        $login = User::query()->whereIn('id', DB::table('persons')->select('user_id')->where('id', $personId))->first();
        $talks = AiChatSession::query()->where('person_id', $personId)->orderBy('started_at')->orderBy('id')->get();
        foreach ($login === null ? [] : $talks->where('user_id', $login->id) as $talk) {
            $part->line('helper_talk', SectionPart::moment($talk->started_at));
            $lines = AiChatMessage::query()->where('session_id', $talk->id)->orderBy('sent_at')->get();
            $shown = $login === null ? [] : $this->medicines->of($login, $talk, $lines);
            foreach ($lines as $line) {
                $part->line($line->role === 'user' ? 'helper_own_words' : 'helper_our_words', SectionPart::moment($line->sent_at), $shown[$line->id]['text'] ?? $line->body_enc);
            }
        }
        if ($talks->contains(static fn (AiChatSession $talk): bool => $talk->user_id !== $login?->id)) {
            $part->line('helper_talk', SectionPart::word('helper_talk_of_others'));
        }
        $bundle->put(self::KEY, $part->toArray());
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        $talks = DB::table('ai_chat_sessions')->where(static fn ($either) => $either->where('person_id', $personId)->when($ctx->userId !== null, static fn ($also) => $also->orWhere('user_id', $ctx->userId)));

        return (new ErasureReport)
            ->kept('ai_chat_sessions', $talks->count(), self::KEPT);
    }
}
