<?php

declare(strict_types=1);

namespace App\Modules\AI\Enums;

/** What the AI can be asked for today, as `ai_jobs.kind`. The kinds of the drafts after the call come with WP-20b. */
enum AiKind: string
{
    case VoiceNoteSummary = 'voice_note_summary';
    case PreVisitBrief = 'pre_visit_brief';

    /** A fixed sentence of the office: is the AI there? The only kind a company outside may ever get (ai_jobs_guard). */
    case Evaluation = 'evaluation';

    /** Which of its vendors a kind needs: the setting `ai.adapter.<this>` names him. */
    public function adapter(): string
    {
        return $this === self::VoiceNoteSummary ? 'stt_batch' : 'llm';
    }

    /** Listening may take longer than writing: the key into the setting `ai.answer_seconds`. */
    public function pace(): string
    {
        return $this->adapter() === 'stt_batch' ? 'hear' : 'write';
    }
}
