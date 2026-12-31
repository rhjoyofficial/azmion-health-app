<?php

declare(strict_types=1);

namespace App\Modules\AI\Enums;

/** What the AI can be asked for today, as `ai_jobs.kind`. The kinds of the drafts after the call come with WP-20b. */
enum AiKind: string
{
    case VoiceNoteSummary = 'voice_note_summary';
    case PreVisitBrief = 'pre_visit_brief';

    /** The helper of the patients (plan-WP-21): how urgent is a question, and which approved text fits. */
    case Triage = 'triage';
    case PatientChatAnswer = 'patient_chat_answer';

    /** A fixed sentence of the office: is the AI there? The only kind a company outside may ever get (ai_jobs_guard). */
    case Evaluation = 'evaluation';

    /** Which of its vendors a kind needs: the setting `ai.adapter.<this>` names him. */
    public function adapter(): string
    {
        return $this === self::VoiceNoteSummary ? 'stt_batch' : 'llm';
    }

    /** Somebody sits before the page and waits for it. */
    public function isTalk(): bool
    {
        return $this === self::Triage || $this === self::PatientChatAnswer;
    }

    /** Listening may take longer than writing: the key into the setting `ai.answer_seconds`. */
    public function pace(): string
    {
        return $this->adapter() === 'stt_batch' ? 'hear' : 'write';
    }
}
