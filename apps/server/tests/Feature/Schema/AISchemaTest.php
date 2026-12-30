<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\Person;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiDraftDiff;
use App\Modules\AI\Models\AiDraftItem;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\AiLivePrompt;
use App\Modules\AI\Models\AiVendor;
use App\Modules\AI\Models\TranscriptSegment;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\Doctors\Models\Doctor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * M12 The two AIs (spec/02 section 13, plan-WP-05 group B, decisions 4, 5, 12, 14, R21): what the database itself
 * refuses. The one guard that a concurrent writer could try to slip past is "highest_triage only rises": it reads
 * OLD of the row it updates, so a writer with a stale view is refused at READ COMMITTED (the UPDATE sees the newest
 * row) and gets a serialization error at REPEATABLE READ. The two-connection test at the end proves both.
 */

/** A uuid that matches no row. */
function aiMissingId(): string
{
    return (string) Str::uuid7();
}

/** A participant of a new session of a new consult in progress. */
function aiParticipant(): CallParticipant
{
    return CallParticipant::factory()->create();
}

it('builds a row with every factory of the module, and every named state', function (): void {
    schemaAccepts(function (): void {
        foreach ([AiVendor::class, AiJob::class, TranscriptSegment::class, AiDraft::class, AiDraftItem::class,
            AiDraftDiff::class, AiLivePrompt::class, AiChatSession::class, AiChatMessage::class] as $model) {
            $model::factory()->create();
        }
        AiJob::factory()->succeeded()->create();
        AiDraft::factory()->forConsult()->create();
        AiChatMessage::factory()->refused()->create();
    });
});

describe('ai_vendors', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => AiVendor::factory()->create($values), $constraint);
    })->with([
        'kind' => [['kind' => 'cloud'], 'ai_vendors_kind_check'],
        'unknown capability' => [['capabilities' => ['stt_batch', 'tts']], 'ai_vendors_capabilities_check'],
        'no capability' => [['capabilities' => []], 'ai_vendors_capabilities_check'],
        'a secret, not an env name' => [['endpoint_env_key' => 'sk-live-9f8e7d'], 'ai_vendors_endpoint_env_key_check'],
        'key with spaces' => [['key' => 'Test Vendor'], 'ai_vendors_key_check'],
    ]);

    it('accepts the three seeded vendor shapes', function (): void {
        schemaAccepts(function (): void {
            AiVendor::factory()->create(['key' => 'fake', 'kind' => 'fake', 'capabilities' => ['stt_batch', 'stt_live', 'llm', 'ocr'], 'endpoint_env_key' => 'AI_FAKE_ENDPOINT', 'is_active' => true]);
            AiVendor::factory()->create(['key' => 'self_hosted_stt', 'kind' => 'self_hosted', 'capabilities' => ['stt_batch', 'stt_live'], 'endpoint_env_key' => 'AI_STT_ENDPOINT', 'is_active' => false]);
            AiVendor::factory()->create(['key' => 'test_vendor', 'kind' => 'external', 'capabilities' => ['llm', 'ocr'], 'endpoint_env_key' => 'AI_TEST_VENDOR_KEY', 'model' => 'sample-model-1', 'is_active' => false]);
        });
        expect(AiVendor::query()->where('key', 'fake')->value('capabilities'))->toBe(['stt_batch', 'stt_live', 'llm', 'ocr']);
    });

    it('keeps vendor keys unique and a vendor with jobs (RESTRICT)', function (): void {
        $job = AiJob::factory()->create();
        $vendor = AiVendor::query()->findOrFail($job->vendor_id);

        schemaRefuses(fn () => AiVendor::factory()->create(['key' => $vendor->key]), 'ai_vendors_key_unique');
        schemaRefuses(fn () => $vendor->delete(), 'ai_jobs_vendor_id_foreign');
    });
});

describe('ai_jobs', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => AiJob::factory()->create($values), $constraint);
    })->with([
        'kind' => [['kind' => 'summary'], 'ai_jobs_kind_check'],
        'status' => [['status' => 'done'], 'ai_jobs_status_check'],
        'succeeded without finished_at' => [['status' => 'succeeded', 'started_at' => CarbonImmutable::now()], 'ai_jobs_finished_check'],
        'failed without finished_at' => [['status' => 'failed'], 'ai_jobs_finished_check'],
        'unavailable without finished_at' => [['status' => 'unavailable'], 'ai_jobs_finished_check'],
        'switched_off without finished_at' => [['status' => 'switched_off'], 'ai_jobs_finished_check'],
        'finished before started' => [['started_at' => CarbonImmutable::now(), 'finished_at' => CarbonImmutable::now()->subSecond()], 'ai_jobs_times_check'],
        'negative input tokens' => [['input_tokens' => -1], 'ai_jobs_input_tokens_check'],
        'negative output tokens' => [['output_tokens' => -1], 'ai_jobs_output_tokens_check'],
        'negative audio seconds' => [['audio_seconds' => -1], 'ai_jobs_audio_seconds_check'],
        'subject type without id' => [['subject_type' => 'voice_note', 'subject_id' => null], 'ai_jobs_subject_check'],
        'subject id without type' => [['subject_type' => null, 'subject_id' => aiMissingId()], 'ai_jobs_subject_check'],
        'missing vendor' => [['vendor_id' => aiMissingId()], 'ai_jobs_vendor_id_foreign'],
        'missing consult' => [['consult_id' => aiMissingId()], 'ai_jobs_consult_id_foreign'],
    ]);

    it('accepts a queued job with nothing filled, a finished one, and any subject uuid (polymorphic, no FK)', function (): void {
        schemaAccepts(fn () => AiJob::factory()->create());
        schemaAccepts(fn () => AiJob::factory()->succeeded()->create(['input_tokens' => 0, 'output_tokens' => 0, 'audio_seconds' => 0]));
        schemaAccepts(fn () => AiJob::factory()->create(['kind' => 'voice_note_summary', 'subject_type' => 'voice_note', 'subject_id' => aiMissingId()]));
    });

    it('keeps the consult (RESTRICT)', function (): void {
        $job = AiJob::factory()->create(['consult_id' => Consult::factory()]);

        schemaRefuses(fn () => DB::table('consults')->where('id', $job->consult_id)->delete(), 'ai_jobs_consult_id_foreign');
    });
});

describe('transcript_segments', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => TranscriptSegment::factory()->create($values), $constraint);
    })->with([
        'speaker_side' => [['speaker_side' => 'nurse'], 'transcript_segments_speaker_side_check'],
        'ends before it starts' => [['start_ms' => 5000, 'end_ms' => 4999], 'transcript_segments_times_check'],
        'negative start' => [['start_ms' => -1, 'end_ms' => 10], 'transcript_segments_start_ms_check'],
        'negative seq' => [['seq' => -1], 'transcript_segments_seq_check'],
        'confidence above 10000' => [['confidence_bp' => 10001], 'transcript_segments_confidence_bp_check'],
        'negative confidence' => [['confidence_bp' => -1], 'transcript_segments_confidence_bp_check'],
        'missing consult' => [['consult_id' => aiMissingId()], 'transcript_segments_consult_id_foreign'],
    ]);

    it('accepts the edges: a zero-length line, confidence 0 and 10000, no confidence', function (): void {
        schemaAccepts(fn () => TranscriptSegment::factory()->create(['start_ms' => 0, 'end_ms' => 0, 'confidence_bp' => 0]));
        schemaAccepts(fn () => TranscriptSegment::factory()->create(['confidence_bp' => 10000]));
        schemaAccepts(fn () => TranscriptSegment::factory()->create(['confidence_bp' => null]));
    });

    it('stores a retried line once per participant (UNIQUE participant, origin, seq)', function (): void {
        $segment = TranscriptSegment::factory()->create();
        $sameParticipant = ['call_participant_id' => $segment->call_participant_id, 'call_session_id' => $segment->call_session_id, 'consult_id' => $segment->consult_id];

        schemaRefuses(fn () => TranscriptSegment::factory()->create($sameParticipant + ['seq' => $segment->seq]), 'transcript_segments_participant_origin_seq_unique');
        schemaAccepts(fn () => TranscriptSegment::factory()->create($sameParticipant + ['seq' => $segment->seq + 1]));
    });

    it('ties participant to session and session to consult (composite FKs), on insert and on update', function (): void {
        $segment = TranscriptSegment::factory()->create();
        $other = aiParticipant();
        $otherSession = CallSession::query()->findOrFail($other->call_session_id);

        // A participant of another session.
        schemaRefuses(fn () => TranscriptSegment::factory()->create([
            'call_participant_id' => $other->id, 'call_session_id' => $segment->call_session_id, 'consult_id' => $segment->consult_id,
        ]), 'transcript_segments_participant_session_foreign');
        // A session of another consult.
        schemaRefuses(fn () => TranscriptSegment::factory()->create([
            'call_participant_id' => $other->id, 'call_session_id' => $other->call_session_id, 'consult_id' => $segment->consult_id,
        ]), 'transcript_segments_session_consult_foreign');
        // Moving a line to another consult or session is refused the same way.
        schemaRefuses(fn () => DB::table('transcript_segments')->where('id', $segment->id)->update(['consult_id' => $otherSession->consult_id]), 'transcript_segments_session_consult_foreign');
        schemaRefuses(fn () => DB::table('transcript_segments')->where('id', $segment->id)->update(['call_session_id' => $other->call_session_id]), 'transcript_segments_');
    });

    it('is a plain table, not partitioned (RT-52, plan-WP-05 R21)', function (): void {
        expect(DB::selectOne("SELECT relkind FROM pg_class WHERE oid = 'transcript_segments'::regclass")->relkind)->toBe('r');
    });

    it('keeps the text encrypted', function (): void {
        $segment = TranscriptSegment::factory()->create(['text_enc' => 'I have had fever for three days']);

        expect(DB::table('transcript_segments')->where('id', $segment->id)->value('text_enc'))->not->toContain('fever')
            ->and($segment->fresh()?->text_enc)->toBe('I have had fever for three days');
    });

    it('keeps a participant that has lines (RESTRICT)', function (): void {
        $segment = TranscriptSegment::factory()->create();

        schemaRefuses(fn () => DB::table('call_participants')->where('id', $segment->call_participant_id)->delete(), 'transcript_segments_participant_session_foreign');
    });
});

describe('ai_drafts', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => AiDraft::factory()->create($values), $constraint);
    })->with([
        'kind' => [['kind' => 'referral'], 'ai_drafts_kind_check'],
        'status' => [['status' => 'signed'], 'ai_drafts_status_check'],
        'accepted without a review time' => [['status' => 'accepted'], 'ai_drafts_reviewed_check'],
        'partly accepted without a review time' => [['status' => 'partly_accepted'], 'ai_drafts_reviewed_check'],
        'soap without a consult' => [['kind' => 'soap'], 'ai_drafts_consult_check'],
        'prescription without a consult' => [['kind' => 'prescription'], 'ai_drafts_consult_check'],
        'missing person' => [['person_id' => aiMissingId()], 'ai_drafts_person_id_foreign'],
        'missing job' => [['ai_job_id' => aiMissingId()], 'ai_drafts_ai_job_id_foreign'],
        'missing reviewing doctor' => [['reviewed_by_doctor_id' => aiMissingId()], 'ai_drafts_reviewed_by_doctor_id_foreign'],
    ]);

    it('accepts an OCR extract or voice-note summary without a consult, and a reviewed draft', function (): void {
        schemaAccepts(fn () => AiDraft::factory()->create(['kind' => 'voice_note_summary']));
        schemaAccepts(fn () => AiDraft::factory()->forConsult()->create([
            'status' => 'accepted', 'reviewed_at' => CarbonImmutable::now(), 'reviewed_by_doctor_id' => Doctor::factory(),
        ]));
    });

    it('is about the consult\'s own patient (composite FK), on insert and on update', function (): void {
        $draft = AiDraft::factory()->forConsult()->create();
        $stranger = Person::factory()->create();

        schemaRefuses(fn () => AiDraft::factory()->create(['consult_id' => $draft->consult_id, 'person_id' => $stranger->id, 'kind' => 'soap', 'for_doctor_id' => $draft->for_doctor_id, 'status' => 'discarded']), 'ai_drafts_consult_person_foreign');
        // Since 020000 its guard speaks before the foreign key.
        schemaRefuses(fn () => DB::table('ai_drafts')->where('id', $draft->id)->update(['person_id' => $stranger->id]), 'the words of a draft never change');
    });

    it('offers (id, consult_id) for the consult_notes composite FK the lead adds in 001900', function (): void {
        expect(DB::selectOne("SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conname = 'ai_drafts_id_consult_unique'")?->def)
            ->toBe('UNIQUE (id, consult_id)');
    });

    it('keeps the content encrypted', function (): void {
        $draft = AiDraft::factory()->create(['content_enc' => '{"summary":"Report shows low haemoglobin"}']);

        expect(DB::table('ai_drafts')->where('id', $draft->id)->value('content_enc'))->not->toContain('haemoglobin')
            ->and($draft->fresh()?->content_enc)->toBe('{"summary":"Report shows low haemoglobin"}');
    });

    it('keeps the person and the job (RESTRICT) and forgets a removed reviewing doctor (SET NULL)', function (): void {
        $doctor = Doctor::factory()->create();
        $draft = AiDraft::factory()->create(['status' => 'discarded', 'reviewed_by_doctor_id' => $doctor->id, 'reviewed_at' => CarbonImmutable::now()]);

        schemaRefuses(fn () => DB::table('persons')->where('id', $draft->person_id)->delete(), 'ai_drafts_person_id_foreign');
        schemaRefuses(fn () => DB::table('ai_jobs')->where('id', $draft->ai_job_id)->delete(), 'ai_drafts_ai_job_id_foreign');

        $doctor->delete();

        expect($draft->fresh()?->reviewed_by_doctor_id)->toBeNull();
    });
});

describe('ai_draft_items and ai_draft_diffs', function (): void {
    it('refuses item values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => AiDraftItem::factory()->create($values), $constraint);
    })->with([
        'confidence above 10000' => [['confidence_bp' => 10001], 'ai_draft_items_confidence_bp_check'],
        'negative confidence' => [['confidence_bp' => -1], 'ai_draft_items_confidence_bp_check'],
        'decision' => [['decision' => 'accepted', 'decided_at' => CarbonImmutable::now()], 'ai_draft_items_decision_check'],
        'missing draft' => [['draft_id' => aiMissingId()], 'ai_draft_items_draft_id_foreign'],
    ]);

    it('keys items by draft and item_key, keeps the source lines as a uuid list (default empty) and the text encrypted', function (): void {
        $item = AiDraftItem::factory()->create(['text_enc' => 'Paracetamol 500 mg']);
        $lines = [aiMissingId(), aiMissingId()];

        schemaRefuses(fn () => AiDraftItem::factory()->create(['draft_id' => $item->draft_id, 'item_key' => $item->item_key]), 'ai_draft_items_draft_item_key_unique');
        $withLines = AiDraftItem::factory()->create(['draft_id' => $item->draft_id, 'item_key' => 'med-2', 'source_segment_ids' => $lines]);

        expect(DB::table('ai_draft_items')->where('id', $item->id)->value('source_segment_ids'))->toBe('{}')
            ->and($withLines->fresh()?->source_segment_ids)->toBe($lines)
            ->and(DB::table('ai_draft_items')->where('id', $item->id)->value('text_enc'))->not->toContain('Paracetamol')
            ->and($item->fresh()?->text_enc)->toBe('Paracetamol 500 mg');
    });

    it('refuses diff values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => AiDraftDiff::factory()->create($values), $constraint);
    })->with([
        'final_type' => [['final_type' => 'invoice'], 'ai_draft_diffs_final_type_check'],
        'negative kept' => [['kept_count' => -1], 'ai_draft_diffs_kept_count_check'],
        'negative edited' => [['edited_count' => -1], 'ai_draft_diffs_edited_count_check'],
        'negative removed' => [['removed_count' => -1], 'ai_draft_diffs_removed_count_check'],
        'negative added' => [['added_count' => -1], 'ai_draft_diffs_added_count_check'],
        'missing draft' => [['draft_id' => aiMissingId()], 'ai_draft_diffs_draft_id_foreign'],
    ]);

    it('compares a draft with one final record once, and takes any final uuid (polymorphic, no FK)', function (): void {
        $diff = AiDraftDiff::factory()->create();
        $same = ['draft_id' => $diff->draft_id, 'final_type' => $diff->final_type, 'final_id' => $diff->final_id];

        schemaRefuses(fn () => AiDraftDiff::factory()->create($same), 'ai_draft_diffs_draft_final_unique');
        schemaAccepts(fn () => AiDraftDiff::factory()->create(['final_type' => 'consult_note'] + $same));
    });

    it('removes items and diffs with their draft (CASCADE, one aggregate)', function (): void {
        $item = AiDraftItem::factory()->create();
        AiDraftDiff::factory()->create(['draft_id' => $item->draft_id]);

        AiDraft::query()->whereKey($item->draft_id)->delete();

        expect(AiDraftItem::query()->where('draft_id', $item->draft_id)->count())->toBe(0)
            ->and(AiDraftDiff::query()->where('draft_id', $item->draft_id)->count())->toBe(0);
    });
});

describe('ai_live_prompts', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => AiLivePrompt::factory()->create($values), $constraint);
    })->with([
        'kind' => [['kind' => 'diagnose'], 'ai_live_prompts_kind_check'],
        'dismissed before shown' => [['shown_at' => CarbonImmutable::now(), 'dismissed_at' => CarbonImmutable::now()->subSecond()], 'ai_live_prompts_dismissed_check'],
    ]);

    it('points at consults directly as well (a missing consult cannot even get a job of its own to name)', function (): void {
        expect(DB::selectOne("SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conname = 'ai_live_prompts_consult_id_foreign'")?->def)
            ->toBe('FOREIGN KEY (consult_id) REFERENCES consults(id) ON DELETE RESTRICT');
    });

    it('takes only a job of the same consult (composite FK), on insert and on update', function (): void {
        $prompt = AiLivePrompt::factory()->create();
        $otherJob = AiJob::factory()->create(['kind' => 'live_transcript', 'consult_id' => Consult::factory()]);
        $jobWithoutConsult = AiJob::factory()->create(['kind' => 'live_transcript']);

        schemaRefuses(fn () => AiLivePrompt::factory()->create(['consult_id' => $prompt->consult_id, 'ai_job_id' => $otherJob->id]), 'ai_live_prompts_job_consult_foreign');
        schemaRefuses(fn () => AiLivePrompt::factory()->create(['consult_id' => $prompt->consult_id, 'ai_job_id' => $jobWithoutConsult->id]), 'ai_live_prompts_job_consult_foreign');
        schemaRefuses(fn () => DB::table('ai_live_prompts')->where('id', $prompt->id)->update(['ai_job_id' => $otherJob->id]), 'ai_live_prompts_job_consult_foreign');
    });

    it('keeps the text encrypted and the source lines as a uuid list', function (): void {
        $lines = [aiMissingId()];
        $prompt = AiLivePrompt::factory()->create(['text_enc' => 'Ask about chest pain', 'source_segment_ids' => $lines, 'dismissed_at' => null, 'used' => null]);

        expect(DB::table('ai_live_prompts')->where('id', $prompt->id)->value('text_enc'))->not->toContain('chest pain')
            ->and($prompt->fresh()?->text_enc)->toBe('Ask about chest pain')
            ->and($prompt->fresh()?->source_segment_ids)->toBe($lines);
    });
});

describe('ai_chat_sessions', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => AiChatSession::factory()->create($values), $constraint);
    })->with([
        'highest_triage' => [['highest_triage' => 'urgent'], 'ai_chat_sessions_highest_triage_check'],
        'last message before the start' => [['started_at' => CarbonImmutable::now(), 'last_message_at' => CarbonImmutable::now()->subSecond()], 'ai_chat_sessions_last_message_check'],
        'closed before the start' => [['closed_at' => CarbonImmutable::now()->subDay()], 'ai_chat_sessions_closed_check'],
        'missing user' => [['user_id' => aiMissingId()], 'ai_chat_sessions_user_id_foreign'],
        'missing person' => [['person_id' => aiMissingId()], 'ai_chat_sessions_person_id_foreign'],
    ]);

    it('lets highest_triage rise and never fall', function (): void {
        $session = AiChatSession::factory()->create(['highest_triage' => 'normal']);

        schemaAccepts(fn () => $session->update(['highest_triage' => 'beyond_normal']));
        schemaAccepts(fn () => $session->update(['highest_triage' => 'danger']));
        schemaAccepts(fn () => $session->update(['last_message_at' => CarbonImmutable::now()->addMinute()]));
        schemaRefuses(fn () => DB::table('ai_chat_sessions')->where('id', $session->id)->update(['highest_triage' => 'beyond_normal']), 'highest_triage only rises');
        schemaRefuses(fn () => DB::table('ai_chat_sessions')->where('id', $session->id)->update(['highest_triage' => 'normal']), 'highest_triage only rises');

        expect($session->fresh()?->highest_triage)->toBe('danger');
    });

    it('keeps the user and the person (RESTRICT)', function (): void {
        $session = AiChatSession::factory()->create();

        schemaRefuses(fn () => DB::table('users')->where('id', $session->user_id)->delete(), 'ai_chat_sessions_user_id_foreign');
        schemaRefuses(fn () => DB::table('persons')->where('id', $session->person_id)->delete(), 'ai_chat_sessions_person_id_foreign');
    });
});

describe('ai_chat_messages', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => AiChatMessage::factory()->create($values), $constraint);
    })->with([
        'role' => [['role' => 'doctor'], 'ai_chat_messages_role_check'],
        'capability' => [['capability' => 'diagnosis'], 'ai_chat_messages_capability_check'],
        'triage_class' => [['triage_class' => 'urgent'], 'ai_chat_messages_triage_class_check'],
        'refusal_reason' => [['refused' => true, 'refusal_reason' => 'rude'], 'ai_chat_messages_refusal_reason_check'],
        'refused without a reason' => [['refused' => true], 'ai_chat_messages_refusal_check'],
        'a reason without a refusal' => [['refusal_reason' => 'dose_change'], 'ai_chat_messages_refusal_check'],
        'missing session' => [['session_id' => aiMissingId()], 'ai_chat_messages_session_id_foreign'],
        'missing job' => [['ai_job_id' => aiMissingId()], 'ai_chat_messages_ai_job_id_foreign'],
        'missing danger check' => [['danger_check_id' => aiMissingId()], 'ai_chat_messages_danger_check_id_foreign'],
    ]);

    it('accepts an assistant answer with its job, danger check and the doctor chat it was handed to', function (): void {
        // The doctor chat must name this session (composite FK of 2026_12_14_001900, proven in CrossForeignKeysTest).
        $session = AiChatSession::factory()->create();
        $chat = DoctorChat::factory()->create(['ai_chat_session_id' => $session->id, 'person_id' => $session->person_id]);
        schemaAccepts(fn () => AiChatMessage::factory()->create([
            'session_id' => $session->id, 'role' => 'assistant', 'capability' => 'health_info', 'triage_class' => 'danger',
            'ai_job_id' => AiJob::factory()->create(['kind' => 'patient_chat_answer']), 'danger_check_id' => DangerSignCheck::factory(),
            'doctor_chat_id' => $chat->id,
        ]));
    });

    it('is append-only: UPDATE, DELETE and TRUNCATE are refused', function (): void {
        $message = AiChatMessage::factory()->create();

        schemaRefuses(fn () => DB::table('ai_chat_messages')->where('id', $message->id)->update(['refused' => true, 'refusal_reason' => 'out_of_scope']), 'append-only table ai_chat_messages');
        schemaRefuses(fn () => DB::table('ai_chat_messages')->where('id', $message->id)->delete(), 'append-only table ai_chat_messages');
        schemaRefuses(fn () => DB::statement('TRUNCATE ai_chat_messages'), 'append-only table ai_chat_messages');
    });

    it('keeps a session with messages (CASCADE meets append-only) and the job a message names (RESTRICT, never SET NULL)', function (): void {
        $message = AiChatMessage::factory()->create(['role' => 'assistant', 'ai_job_id' => AiJob::factory()->create(['kind' => 'patient_chat_answer'])]);

        schemaRefuses(fn () => AiChatSession::query()->whereKey($message->session_id)->delete(), 'append-only table ai_chat_messages');
        schemaRefuses(fn () => DB::table('ai_jobs')->where('id', $message->ai_job_id)->delete(), 'ai_chat_messages_ai_job_id_foreign');
    });

    it('keeps the body encrypted', function (): void {
        $message = AiChatMessage::factory()->create(['body_enc' => 'My child has a rash']);

        expect(DB::table('ai_chat_messages')->where('id', $message->id)->value('body_enc'))->not->toContain('rash')
            ->and($message->fresh()?->body_enc)->toBe('My child has a rash');
    });
});

/*
 * Two connections that really COMMIT, outside the test's own transaction (RefreshDatabase never commits).
 * Helpers are prefixed `ai` (Pest file-level functions are global, CLAUDE.md).
 */
function aiRaceConnection(string $name): PDO
{
    $default = config('database.default');
    config(["database.connections.{$name}" => config("database.connections.{$default}")]);
    DB::purge($name);
    $pdo = DB::connection($name)->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/** @param  list<mixed>  $params */
function aiRaceValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

/** @param  list<mixed>  $params */
function aiRaceRun(PDO $pdo, string $sql, array $params = []): void
{
    $pdo->prepare($sql)->execute($params);
}

it('refuses a step down by a writer that read before a rise committed (READ COMMITTED and REPEATABLE READ)', function (string $level): void {
    $a = aiRaceConnection('ai_race_a');
    $b = aiRaceConnection('ai_race_b');
    $tag = Str::lower(Str::random(8));
    $user = aiRaceValue($a, "INSERT INTO users (account_kind, email) VALUES ('patient', ?) RETURNING id", ["ai-race-{$tag}@example.test"]);
    $person = aiRaceValue($a, "INSERT INTO persons (user_id, display_name, birth_date, sex, preferred_language, completeness_pct, created_by, is_sample)
        VALUES (?, 'AI Race', '1990-01-01', 'female', 'bn', 50, ?, true) RETURNING id", [$user, $user]);
    $session = aiRaceValue($a, "INSERT INTO ai_chat_sessions (user_id, person_id, started_at, last_message_at, highest_triage)
        VALUES (?, ?, now(), now(), 'beyond_normal') RETURNING id", [$user, $person]);

    try {
        // B reads first: its view says beyond_normal.
        $b->beginTransaction();
        $b->exec("SET TRANSACTION ISOLATION LEVEL {$level}");
        expect(aiRaceValue($b, 'SELECT highest_triage FROM ai_chat_sessions WHERE id = ?', [$session]))->toBe('beyond_normal');

        // A raises to danger and commits.
        $a->beginTransaction();
        $a->exec("SET TRANSACTION ISOLATION LEVEL {$level}");
        aiRaceRun($a, "UPDATE ai_chat_sessions SET highest_triage = 'danger' WHERE id = ?", [$session]);
        $a->commit();

        // B, from its stale view, tries to step down to normal.
        $error = null;
        try {
            aiRaceRun($b, "UPDATE ai_chat_sessions SET highest_triage = 'normal' WHERE id = ?", [$session]);
            $b->commit();
        } catch (PDOException $e) {
            $b->rollBack();
            $error = $e->getMessage();
        }

        expect($error)->toContain($level === 'READ COMMITTED' ? 'highest_triage only rises' : 'could not serialize access')
            ->and(aiRaceValue($a, 'SELECT highest_triage FROM ai_chat_sessions WHERE id = ?', [$session]))->toBe('danger');
    } finally {
        aiRaceRun($a, 'DELETE FROM ai_chat_sessions WHERE id = ?', [$session]);
        aiRaceRun($a, 'DELETE FROM persons WHERE id = ?', [$person]);
        aiRaceRun($a, 'DELETE FROM users WHERE id = ?', [$user]);
        DB::purge('ai_race_a');
        DB::purge('ai_race_b');
    }
})->with(['READ COMMITTED', 'REPEATABLE READ']);
