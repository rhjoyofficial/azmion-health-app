<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\Person;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiDraftDiff;
use App\Modules\AI\Models\AiDraftItem;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\AiVendor;
use App\Modules\AI\Models\TranscriptSegment;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Doctors\Models\Doctor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\IndexPlan;

/*
 * The AI tables as the drafts need them (plan-WP-20 "Database first"), migration 2026_12_29_020000: what the database itself refuses,
 * whatever the code above it does. The most important line: a company outside gets clips made for the evaluation and nothing else.
 */

const WP20_MIGRATION = '2026_12_29_020000_extend_ai_tables';

/** @param array<string, mixed> $values */
function wp20Set(string $table, string $id, array $values): void
{
    DB::table($table)->where('id', $id)->update($values);
}

function wp20Outside(bool $isActive = false): AiVendor
{
    return AiVendor::factory()->external()->create(['is_active' => $isActive]);
}

/** @return array<string, mixed> what a job of the past holds */
function wp20Ended(string $status = 'succeeded'): array
{
    return ['status' => $status, 'finished_at' => CarbonImmutable::now()];
}

describe('a company outside', function (): void {
    it('is never switched on without the name of its contract', function (?string $terms): void {
        schemaRefuses(fn () => AiVendor::factory()->external()->create(['terms_ref' => $terms]), 'ai_vendors_external_terms_check');
        $waiting = AiVendor::factory()->external()->create(['terms_ref' => $terms, 'is_active' => false]);
        schemaRefuses(fn () => wp20Set('ai_vendors', $waiting->id, ['is_active' => true]), 'ai_vendors_external_terms_check');
        schemaAccepts(fn () => wp20Set('ai_vendors', $waiting->id, ['is_active' => true, 'terms_ref' => 'DPA-2027-01']));
    })->with([null, '', "  \t"]);

    it('gets evaluation clips and no other task, also when a task is handed over to it later', function (): void {
        $outside = wp20Outside(true);
        schemaRefuses(fn () => AiJob::factory()->create(['vendor_id' => $outside->id]), 'an outside company gets evaluation clips only');
        schemaAccepts(fn () => AiJob::factory()->create(['vendor_id' => $outside->id, 'kind' => 'evaluation', 'capability' => 'evaluation', 'subject_type' => 'ai_evaluation']));

        $ours = AiJob::factory()->create();
        schemaRefuses(fn () => wp20Set('ai_jobs', $ours->id, ['vendor_id' => $outside->id]), 'an outside company gets evaluation clips only');
    });

    it('is not renamed into one of our own, and no vendor changes its key', function (): void {
        $outside = wp20Outside();
        schemaRefuses(fn () => wp20Set('ai_vendors', $outside->id, ['kind' => 'self_hosted']), 'key and kind never change');
        schemaRefuses(fn () => wp20Set('ai_vendors', $outside->id, ['key' => 'our_own']), 'key and kind never change');
        schemaAccepts(fn () => wp20Set('ai_vendors', $outside->id, ['model' => 'another-one']));
    });
});

describe('a task', function (): void {
    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => AiJob::factory()->create($values), $constraint);
    })->with([
        'capability' => [['capability' => 'doctor.everything'], 'ai_jobs_capability_check'],
        'words in the error' => [['error' => 'Patient Rahima said chest pain'] + wp20Ended('failed'), 'ai_jobs_error_check'],
        'one word with a capital' => [['error' => 'Rahima'] + wp20Ended('failed'), 'ai_jobs_error_check'],
        'a long code' => [['error' => str_repeat('a', 41)] + wp20Ended('failed'), 'ai_jobs_error_check'],
        'a second line after the code' => [['error' => "timeout\nRahima"] + wp20Ended('failed'), 'ai_jobs_error_check'],
        'negative cost' => [['cost_usd_micros' => -1], 'ai_jobs_cost_check'],
        'negative time' => [['latency_ms' => -1], 'ai_jobs_latency_check'],
        'negative runs' => [['runs' => -1], 'ai_jobs_runs_check'],
        'about nothing' => [['subject_type' => null, 'subject_id' => null], 'ai_jobs_subject_needed_check'],
        'a hash that is none' => [['input_hash' => 'the words themselves'], 'ai_jobs_input_hash_check'],
    ]);

    it('is open once for one thing, and may come again when the first has ended', function (string $open): void {
        $first = AiJob::factory()->create(['status' => $open]);
        $same = ['subject_type' => $first->subject_type, 'subject_id' => $first->subject_id];

        schemaRefuses(fn () => AiJob::factory()->create($same), 'ai_jobs_one_open_unique');
        schemaAccepts(fn () => AiJob::factory()->create(['kind' => 'rx_draft'] + $same));
        wp20Set('ai_jobs', $first->id, wp20Ended());
        schemaAccepts(fn () => AiJob::factory()->create($same));
    })->with(['queued', 'running']);

    it('never changes when it has ended, and never goes back', function (string $status): void {
        $ended = AiJob::factory()->create(wp20Ended($status));
        schemaRefuses(fn () => wp20Set('ai_jobs', $ended->id, ['status' => 'running']), 'a finished job never changes');
        schemaRefuses(fn () => wp20Set('ai_jobs', $ended->id, ['cost_usd_micros' => 5]), 'a finished job never changes');
        $running = AiJob::factory()->create(['status' => 'running']);
        schemaRefuses(fn () => wp20Set('ai_jobs', $running->id, ['status' => 'queued']), 'a running job does not go back');
        schemaAccepts(fn () => wp20Set('ai_jobs', $running->id, ['runs' => 2]));
    })->with(['succeeded', 'failed', 'unavailable', 'switched_off']);

    it('stays about the thing it was made for', function (array $values): void {
        $job = AiJob::factory()->create();
        schemaRefuses(fn () => wp20Set('ai_jobs', $job->id, $values), 'kind and subject never change');
    })->with([
        'kind' => [['kind' => 'rx_draft']], 'capability' => [['capability' => 'doctor.brief']],
        'subject' => [['subject_id' => '0198c0de-0000-7000-8000-000000000001']], 'type' => [['subject_type' => 'voice_note']],
    ]);
});

describe('the numbers of a day', function (): void {
    it('stand once for a day, a capability and a vendor, and are never negative', function (): void {
        $row = ['day' => '2026-12-29', 'capability' => 'doctor.brief', 'vendor_id' => AiVendor::factory()->create()->id];
        schemaAccepts(fn () => DB::table('ai_usage_days')->insert($row));
        schemaRefuses(fn () => DB::table('ai_usage_days')->insert($row), 'ai_usage_days_pkey');
        foreach (['jobs', 'audio_seconds', 'input_tokens', 'output_tokens', 'cost_usd_micros'] as $column) {
            schemaRefuses(fn () => DB::table('ai_usage_days')->where($row)->update([$column => -1]), 'ai_usage_days_counts_check');
        }
        schemaRefuses(fn () => DB::table('ai_usage_days')->where($row)->update(['failed' => 1]), 'ai_usage_days_counts_check');
        schemaRefuses(fn () => DB::table('ai_usage_days')->where($row)->update(['capability' => 'Rahima']), 'ai_usage_days_capability_check');
        schemaRefuses(fn () => DB::table('ai_vendors')->where('id', $row['vendor_id'])->delete(), 'ai_usage_days_vendor_id_foreign');
    });
});

describe('a draft', function (): void {
    it('about a consult names the doctor it was made for', function (string $kind): void {
        schemaRefuses(fn () => AiDraft::factory()->forConsult()->create(['kind' => $kind, 'for_doctor_id' => null]), 'ai_drafts_for_doctor_check');
        schemaAccepts(fn () => AiDraft::factory()->forConsult()->create(['kind' => $kind]));
    })->with(['pre_visit_brief', 'soap', 'prescription', 'care_plan']);

    it('keeps that doctor (RESTRICT)', function (): void {
        $doctor = Doctor::factory()->create();
        AiDraft::factory()->forConsult()->create(['for_doctor_id' => $doctor->id]);
        schemaRefuses(fn () => $doctor->delete(), 'ai_drafts_for_doctor_id_foreign');
    });

    it('is ready once for a consult and a kind; the one before is thrown away first', function (): void {
        $first = AiDraft::factory()->forConsult()->create();
        $second = fn () => AiDraft::factory()->create(['consult_id' => $first->consult_id, 'person_id' => $first->person_id, 'kind' => 'soap', 'for_doctor_id' => $first->for_doctor_id]);
        schemaRefuses($second, 'ai_drafts_one_ready_unique');
        wp20Set('ai_drafts', $first->id, ['status' => 'discarded']);
        schemaAccepts($second);
    });

    it('never changes its words, its person or its doctor; words are only deleted, with the time', function (): void {
        $draft = AiDraft::factory()->forConsult()->create();
        $refusal = 'the words of a draft never change, they are only deleted';
        schemaRefuses(fn () => wp20Set('ai_drafts', $draft->id, ['content_enc' => 'other words']), $refusal);
        schemaRefuses(fn () => wp20Set('ai_drafts', $draft->id, ['person_id' => Person::factory()->create()->id]), $refusal);
        schemaRefuses(fn () => wp20Set('ai_drafts', $draft->id, ['for_doctor_id' => Doctor::factory()->create()->id]), $refusal);
        schemaRefuses(fn () => wp20Set('ai_drafts', $draft->id, ['content_enc' => null]), 'ai_drafts_words_check');
        schemaRefuses(fn () => wp20Set('ai_drafts', $draft->id, ['words_deleted_at' => CarbonImmutable::now()]), 'ai_drafts_words_check');
        schemaRefuses(fn () => AiDraft::factory()->create(['content_enc' => null]), 'ai_drafts_words_check');

        schemaAccepts(fn () => wp20Set('ai_drafts', $draft->id, ['content_enc' => null, 'words_deleted_at' => CarbonImmutable::now(), 'status' => 'discarded']));
        schemaRefuses(fn () => wp20Set('ai_drafts', $draft->id, ['content_enc' => 'back again', 'words_deleted_at' => null]), $refusal);
        expect($draft->fresh()?->content_enc)->toBeNull();
    });

    it('refuses a hash that is none', fn () => schemaRefuses(fn () => AiDraft::factory()->create(['input_hash' => 'x']), 'ai_drafts_input_hash_check'));
});

describe('a line of a draft', function (): void {
    it('has a source or carries the mark that it has none', function (): void {
        $none = ['flags' => [], 'source_segment_ids' => []];
        schemaRefuses(fn () => AiDraftItem::factory()->create($none), 'ai_draft_items_source_check');
        schemaAccepts(fn () => AiDraftItem::factory()->create(['flags' => ['no_source']] + $none));
        schemaAccepts(fn () => AiDraftItem::factory()->create(['source_segment_ids' => [(string) Str::uuid7()]] + $none));
        schemaAccepts(fn () => AiDraftItem::factory()->create(['source_type' => 'voice_note', 'source_id' => (string) Str::uuid7()] + $none));
    });

    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => AiDraftItem::factory()->create($values), $constraint);
    })->with([
        'mark' => [['flags' => ['no_source', 'urgent']], 'ai_draft_items_flags_check'],
        'source without id' => [['source_type' => 'voice_note'], 'ai_draft_items_source_pair_check'],
        'id without source' => [['source_id' => '0198c0de-0000-7000-8000-000000000001'], 'ai_draft_items_source_pair_check'],
        'source type' => [['source_type' => 'Hearsay', 'source_id' => '0198c0de-0000-7000-8000-000000000001'], 'ai_draft_items_source_type_check'],
        'decided at no time' => [['decision' => 'kept'], 'ai_draft_items_decided_check'],
        'a time and no decision' => [['decided_at' => CarbonImmutable::now()], 'ai_draft_items_decided_check'],
    ]);

    it('keeps its parts locked like its text', function (): void {
        $item = AiDraftItem::factory()->create(['structured_enc' => ['dose' => '500 mg']]);
        expect(DB::table('ai_draft_items')->where('id', $item->id)->value('structured_enc'))->not->toContain('500 mg')
            ->and($item->fresh()?->structured_enc)->toBe(['dose' => '500 mg'])
            ->and($item->toArray())->not->toHaveKey('structured_enc');
    });
});

it('locks what the doctor changed, and lets it be emptied', function (): void {
    $changed = ['items' => [['before' => 'fever two days', 'after' => 'fever three days']]];
    $diff = AiDraftDiff::factory()->create(['diff_enc' => $changed]);
    expect(DB::table('ai_draft_diffs')->where('id', $diff->id)->value('diff_enc'))->not->toContain('fever')
        ->and($diff->fresh()?->diff_enc)->toBe($changed)
        ->and($diff->toArray())->not->toHaveKey('diff_enc');
    schemaAccepts(fn () => wp20Set('ai_draft_diffs', $diff->id, ['diff_enc' => null]));
    expect(DB::table('information_schema.columns')->where('table_name', 'ai_draft_diffs')->where('column_name', 'diff')->exists())->toBeFalse();
});

describe('a line of the call', function (): void {
    it('may have the same number once live and once from the recording', function (): void {
        $late = TranscriptSegment::factory()->create();
        $same = ['call_participant_id' => $late->call_participant_id, 'call_session_id' => $late->call_session_id, 'consult_id' => $late->consult_id, 'seq' => $late->seq];
        expect($late->fresh()?->origin)->toBe('after_call');
        schemaRefuses(fn () => TranscriptSegment::factory()->create($same), 'transcript_segments_participant_origin_seq_unique');
        schemaAccepts(fn () => TranscriptSegment::factory()->create(['origin' => 'live'] + $same));
        schemaRefuses(fn () => TranscriptSegment::factory()->create(['origin' => 'dream']), 'transcript_segments_origin_check');
    });

    it('outlives the track it was heard from (SET NULL)', function (): void {
        $track = RecordingTrack::factory()->create();
        $line = TranscriptSegment::factory()->create(['recording_track_id' => $track->id]);
        $track->delete();
        expect($line->fresh()?->recording_track_id)->toBeNull();
    });
});

it('finds each thing by its index', function (string $sql, array $bindings, string $index): void {
    // Enough open tasks that the wrong index of the open ones costs more than the right one.
    DB::statement("INSERT INTO ai_jobs (kind, capability, vendor_id, subject_type, subject_id, status)
        SELECT 'soap_draft', 'doctor.drafts', ?, 'consult', gen_random_uuid(), 'queued' FROM generate_series(1, 500)", [AiVendor::factory()->create()->id]);

    expect(IndexPlan::of($sql, $bindings))->toContain($index);
})->with([
    'Q4: is a task open for this thing' => ["SELECT id FROM ai_jobs WHERE subject_type = 'consult' AND subject_id = ? AND kind = 'soap_draft' AND status IN ('queued','running')", ['0198c0de-0000-7000-8000-000000000001'], 'ai_jobs_one_open_unique'],
    'Q5: words that are too old' => ["SELECT id FROM ai_drafts WHERE content_enc IS NOT NULL AND created_at < now() - interval '1 year' ORDER BY created_at LIMIT 5000", [], 'ai_drafts_words_due_index'],
    'Q6: the cost of a month' => ["SELECT sum(cost_usd_micros) FROM ai_usage_days WHERE day BETWEEN '2026-12-01' AND '2026-12-31'", [], 'ai_usage_days_pkey'],
]);

it('goes down and up again while the tables are empty, and refuses to go down over words', function (): void {
    $migration = require database_path('migrations/'.WP20_MIGRATION.'.php');
    $shape = fn (): array => array_map(fn (object $row): array => (array) $row, DB::select(
        "SELECT conrelid::regclass::text AS t, conname::text AS n, pg_get_constraintdef(oid) AS d FROM pg_constraint WHERE conrelid::regclass::text ~ '^(ai_|transcript_)'
         UNION ALL SELECT tablename::text, indexname::text, indexdef FROM pg_indexes WHERE tablename ~ '^(ai_|transcript_)'
         UNION ALL SELECT table_name::text, column_name::text, data_type || is_nullable || coalesce(column_default, '') FROM information_schema.columns WHERE table_name ~ '^(ai_|transcript_)'
         UNION ALL SELECT tgrelid::regclass::text, tgname::text, pg_get_triggerdef(oid) FROM pg_trigger WHERE tgrelid::regclass::text ~ '^(ai_|transcript_)' AND NOT tgisinternal ORDER BY 1, 2, 3"));
    $now = $shape();

    $migration->down();
    expect(DB::table('pg_proc')->whereIn('proname', ['ai_jobs_guard', 'ai_drafts_guard', 'ai_vendors_guard'])->count())->toBe(0)
        ->and(DB::scalar("SELECT to_regclass('ai_usage_days')"))->toBeNull()
        ->and(DB::table('pg_constraint')->where('conname', 'transcript_segments_participant_seq_unique')->exists())->toBeTrue();
    $migration->up();
    expect($shape())->toEqual($now);

    AiJob::factory()->create();
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, '2026_12_29_020000 does not go back');
});
