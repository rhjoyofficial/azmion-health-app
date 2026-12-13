# AI module (M12)

Vendors, jobs, transcripts, drafts with items and diffs, live prompts, and the patient helper chat (spec/02 section 13). WP-05 built the tables and plain models; adapters, Actions, Policies and routes come with WP-20 and WP-23.

## What the database already enforces (WP-05)

- `ai_vendors.endpoint_env_key` must look like an env-variable name, so a pasted secret is refused. `capabilities` is a non-empty subset of `stt_batch`, `stt_live`, `llm`, `ocr`.
- A finished job (`succeeded`, `failed`, `unavailable`, `switched_off`) has `finished_at`.
- `transcript_segments` is not partitioned (RT-52). `(call_participant_id, seq)` is the retry guard. The participant belongs to the session, and the session belongs to the consult (composite FKs).
- A draft is about its consult's own patient (composite FK). Brief, SOAP, prescription and care-plan drafts name their consult. A live prompt's job belongs to the same consult.
- `ai_chat_sessions.highest_triage` only rises. `ai_chat_messages` is append-only, and its references are RESTRICT, never SET NULL.

## For later work packages

- `AIServiceProvider` registers `Settings\AdapterIsActiveVendor` (an `ai.adapter.*` setting names an active `ai_vendors` row); `Database\Seeders\Core\AiVendorSeeder` writes `fake` (active), `self_hosted_stt` and `test_vendor`.
- No FK by design: `ai_jobs.subject_id`, `ai_draft_diffs.final_id` (polymorphic; the Action checks them).

- The FKs into this module from other modules are in migration 001900: `ai_chat_messages (doctor_chat_id, session_id)`, `consult_notes (ai_draft_id, consult_id)` (over `ai_drafts_id_consult_unique`), `prescription_versions.ai_draft_id` and `voice_notes.summary_draft_id`.
- Retention: a session with messages cannot be deleted (append-only children), and jobs named by drafts, prompts or messages cannot be deleted. The retention jobs need their own path.
- Nothing from a draft reaches the patient before a doctor signs (FR-AID-04). This is an access rule for WP-20.
