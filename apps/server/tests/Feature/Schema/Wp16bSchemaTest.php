<?php

declare(strict_types=1);

use App\Modules\Admin\Models\QualityReview;
use App\Modules\Admin\Models\RecordingRequest;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingReplay;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * The database rules of WP-16b, migrations 2026_12_30_016010 and 016020 (plan-WP-16 "Database first"): each rule refuses one bad row
 * and lets one good row through. Raw SQL and factories only.
 */

function wp16b_migration(string $name): object
{
    return require database_path("migrations/{$name}.php");
}

/** @param array<string, mixed> $values */
function wp16b_piece(array $values = []): RecordingTrack
{
    // What was sealed is written as the database takes it, past the model.
    $sealed = isset($values['sealed_at']) ? array_diff_key($values, array_flip(['recording_id', 'call_session_id', 'call_participant_id'])) : [];
    $piece = RecordingTrack::factory()->create($sealed === [] ? $values : [...array_diff_key($values, $sealed), 'status' => 'sealing']);
    if ($sealed !== []) {
        wp16b_setPiece($piece, $sealed);
    }

    return $piece->refresh();
}

/** @param array<string, mixed> $values */
function wp16b_setPiece(RecordingTrack $piece, array $values): int
{
    return DB::table('recording_tracks')->where('id', $piece->id)->update($values);
}

/** Everything a finished piece must know. @return array<string, mixed> */
function wp16b_sealed(): array
{
    $file = (string) Str::uuid7();
    DB::table('files')->insert(['id' => $file, 'bucket' => 'recordings', 'object_key' => "consults/{$file}", 'mime' => 'audio/ogg', 'size_bytes' => 10,
        'sha256' => DB::raw("decode('".str_repeat('ab', 32)."', 'hex')"), 'encryption' => 'pieces', 'wrapped_data_key' => 'a key']);

    return ['status' => 'complete', 'file_id' => $file, 'sha256' => DB::raw("decode('".str_repeat('cd', 32)."', 'hex')"), 'sealed_at' => now(), 'clear_deleted_at' => now(),
        'started_at' => now(), 'offset_ms' => 0, 'duration_ms' => 1000, 'size_bytes' => 10];
}

describe('recordings', function (): void {
    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => Recording::factory()->create($values), $constraint);
    })->with([
        'a hole of less than nothing' => [['gap_ms' => -1], 'recordings_gap_ms_check'],
        'no recording without a reason' => [['status' => 'not_recorded'], 'recordings_not_recorded_check'],
        'a reason beside a recording' => [['not_recorded_reason' => 'recorder_away'], 'recordings_not_recorded_check'],
        'a reason nobody knows' => [['status' => 'not_recorded', 'not_recorded_reason' => 'tired'], 'recordings_not_recorded_reason_check'],
        'keeping a part of a film' => [['keep_from_ms' => 10], 'recordings_keep_from_ms_check'],
    ]);

    it('takes a call that was not recorded, and keeps its reason when the row is deleted at the end of its time', function (): void {
        $none = Recording::factory()->create(['status' => 'not_recorded', 'not_recorded_reason' => 'recorder_away']);
        Recording::factory()->create(['mode' => 'audio_only', 'keep_from_ms' => 0]);

        schemaAccepts(fn () => DB::table('recordings')->where('id', $none->id)->update(['status' => 'deleted', 'deleted_at' => now()]));
    });

    it('takes pieces while the recorder is tried again, and none once it is deleted', function (): void {
        $none = Recording::factory()->create(['status' => 'not_recorded', 'not_recorded_reason' => 'recorder_away']);
        $piece = wp16b_piece(['recording_id' => $none->id]);

        DB::table('recordings')->where('id', $none->id)->update(['status' => 'deleted', 'deleted_at' => now()]);
        schemaRefuses(fn () => wp16b_piece(['recording_id' => $none->id, 'call_session_id' => $piece->call_session_id, 'call_participant_id' => $piece->call_participant_id, 'piece_no' => 2]),
            'it takes no pieces');
    });
});

describe('recording_tracks: one row is one piece', function (): void {
    it('begins as a wish without an id of the recorder, and needs one as soon as it runs', function (): void {
        $piece = wp16b_piece(['status' => 'asked', 'egress_id' => null]);

        schemaRefuses(fn () => wp16b_setPiece($piece, ['status' => 'active']), 'recording_tracks_egress_check');
        schemaAccepts(fn () => wp16b_setPiece($piece, ['status' => 'active', 'egress_id' => 'EG_one']));
        schemaRefuses(fn () => wp16b_setPiece($piece, ['egress_id' => 'EG_two']), 'never change');
    });

    it('numbers the pieces of one person and kind', function (): void {
        $piece = wp16b_piece();
        $next = ['recording_id' => $piece->recording_id, 'call_session_id' => $piece->call_session_id, 'call_participant_id' => $piece->call_participant_id];

        schemaRefuses(fn () => wp16b_piece([...$next, 'piece_no' => 1]), 'recording_tracks_piece_unique');
        schemaRefuses(fn () => wp16b_piece([...$next, 'piece_no' => 0]), 'recording_tracks_piece_no_check');
        schemaAccepts(fn () => wp16b_piece([...$next, 'piece_no' => 2]));
        schemaAccepts(fn () => wp16b_piece([...$next, 'piece_no' => 1, 'kind' => 'video']));
        schemaRefuses(fn () => wp16b_setPiece($piece, ['piece_no' => 7]), 'never change');
    });

    it('is complete only with its sealed file, its place and its length', function (string $missing): void {
        $piece = wp16b_piece(['status' => 'sealing']);

        schemaRefuses(fn () => wp16b_setPiece($piece, [...wp16b_sealed(), $missing => null]), 'recording_tracks_complete_check');
        schemaAccepts(fn () => wp16b_setPiece($piece, wp16b_sealed()));
    })->with(['file_id', 'sha256', 'sealed_at', 'started_at', 'offset_ms', 'duration_ms', 'size_bytes']);

    it('may be complete while another file of it still lies in clear', function (): void {
        schemaAccepts(fn () => wp16b_setPiece(wp16b_piece(['status' => 'sealing']), [...wp16b_sealed(), 'clear_deleted_at' => null]));
    });

    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => wp16b_piece($values), $constraint);
    })->with([
        'a place before the beginning' => [['offset_ms' => -1], 'recording_tracks_offset_ms_check'],
        'refused files without their names' => [['refused_files' => [1, 2]], 'recording_tracks_refused_files_check'],
        'a short hash' => [['sha256' => '\\xab'], 'recording_tracks_sha256_check'],
        'an end before its start' => [['started_at' => '2027-01-10 10:00+00', 'ended_at' => '2027-01-10 09:00+00'], 'recording_tracks_ended_check'],
        'failed without a reason' => [['status' => 'failed'], 'recording_tracks_failed_check'],
        'deleted while a clear file may lie there' => [['status' => 'deleted'], 'recording_tracks_deleted_check'],
    ]);

    it('goes forward only; a file that comes late still brings a failed piece in', function (string $from, string $to, bool $may): void {
        $base = $from === 'complete' ? wp16b_sealed() : ['status' => $from, 'failed_reason' => $from === 'failed' ? 'no_file' : null, 'clear_deleted_at' => $from === 'deleted' ? now() : null];
        $piece = wp16b_piece($base);
        $step = fn () => wp16b_setPiece($piece, [...($to === 'complete' ? wp16b_sealed() : []), 'status' => $to, 'failed_reason' => $to === 'failed' ? 'no_file' : null,
            ...($to === 'deleted' ? ['clear_deleted_at' => now()] : [])]);

        $may ? schemaAccepts($step) : schemaRefuses($step, 'may not move');
    })->with([
        ['asked', 'active', true], ['asked', 'failed', true], ['asked', 'complete', false],
        ['active', 'sealing', true], ['active', 'asked', false], ['active', 'complete', false],
        ['sealing', 'complete', true], ['sealing', 'active', false], ['sealing', 'failed', true],
        ['failed', 'sealing', true], ['failed', 'complete', false],
        ['complete', 'deleted', true], ['complete', 'sealing', false], ['deleted', 'active', false],
    ]);

    it('never changes what was sealed', function (): void {
        $piece = wp16b_piece(['status' => 'sealing']);
        wp16b_setPiece($piece, wp16b_sealed());

        schemaRefuses(fn () => wp16b_setPiece($piece, ['duration_ms' => 999]), 'stays as it was sealed');
        schemaRefuses(fn () => wp16b_setPiece($piece, ['sha256' => DB::raw("decode('".str_repeat('ee', 32)."', 'hex')")]), 'stays as it was sealed');
    });

    it('takes another sealed file only when it is larger', function (int $bytes, bool $may): void {
        $piece = wp16b_piece(['status' => 'sealing']);
        wp16b_setPiece($piece, wp16b_sealed());
        $step = fn () => wp16b_setPiece($piece, [...wp16b_sealed(), 'sha256' => DB::raw("decode('".str_repeat('ee', 32)."', 'hex')"), 'size_bytes' => $bytes]);

        $may ? schemaAccepts($step) : schemaRefuses($step, 'stays as it was sealed');
    })->with([[11, true], [10, false], [9, false]]);
});

describe('copies for watching', function (): void {
    it('keeps one living copy of each kind', function (): void {
        $copy = RecordingReplay::factory()->create();

        schemaRefuses(fn () => RecordingReplay::factory()->create(['recording_id' => $copy->recording_id]), 'recording_replays_one_alive_unique');
        schemaAccepts(fn () => RecordingReplay::factory()->create(['recording_id' => $copy->recording_id, 'kind' => 'sound']));
        schemaAccepts(fn () => RecordingReplay::factory()->create(['recording_id' => $copy->recording_id, 'status' => 'expired']));
        schemaRefuses(fn () => RecordingReplay::factory()->create(['kind' => 'picture']), 'recording_replays_kind_check');
        schemaRefuses(fn () => RecordingReplay::factory()->create(['tries' => 3]), 'recording_replays_tries_check');
        schemaRefuses(fn () => RecordingReplay::factory()->create(['status' => 'ready']), 'recording_replays_ready_check');
    });

    it('holds one film per person, and the films go with the copy', function (): void {
        $copy = RecordingReplay::factory()->create();
        $place = CallParticipant::factory()->create();
        $film = fn (array $values = []) => DB::table('recording_replay_files')->insert(['replay_id' => $copy->id, 'call_participant_id' => $place->id,
            'file_id' => wp16b_sealed()['file_id'], 'offset_ms' => 0, 'duration_ms' => 5000, ...$values]);
        $film();

        schemaRefuses(fn () => $film(), 'recording_replay_files_one_unique');
        schemaRefuses(fn () => $film(['call_participant_id' => CallParticipant::factory()->create()->id, 'duration_ms' => 0]), 'recording_replay_files_duration_ms_check');
        $copy->delete();
        expect(DB::table('recording_replay_files')->count())->toBe(0);
    });

    it('is opened by a second person, who is written down', function (): void {
        schemaAccepts(fn () => RecordingRequest::factory()->delivered()->create());
        foreach (['approved_by', 'requested_by'] as $same) {
            $request = RecordingRequest::factory()->approved()->create();
            schemaRefuses(fn () => $request->update(['status' => 'delivered', 'delivery_method' => 'stream_link', 'delivered_at' => now(), 'delivered_by' => $request->{$same}]), 'recording_requests_deliverer_check');
        }
        schemaRefuses(fn () => RecordingRequest::factory()->delivered()->create(['delivered_by' => null]), 'recording_requests_deliverer_check');
    });

    it('takes one open request for a recording, and keeps the words of the patient sealed', function (): void {
        $request = RecordingRequest::factory()->create(['reason_enc' => 'I forgot how to take the heart medicine']);

        schemaRefuses(fn () => RecordingRequest::factory()->create(['recording_id' => $request->recording_id]), 'recording_requests_one_open_unique');
        expect(DB::table('recording_requests')->where('id', $request->id)->value('reason_enc'))->not->toContain('heart')
            ->and($request->fresh()?->reason_enc)->toBe('I forgot how to take the heart medicine');
        $request->update(['status' => 'rejected']);
        schemaAccepts(fn () => RecordingRequest::factory()->create(['recording_id' => $request->recording_id]));
    });
});

describe('call_sessions: the recorder and the spoken consent', function (): void {
    it('opens the gate for the talk about the consent only with its clock', function (): void {
        schemaRefuses(fn () => CallSession::factory()->create(['gate_opened_at' => now(), 'gate_reason' => 'consent_talk']), 'call_sessions_consent_check');
        schemaAccepts(fn () => CallSession::factory()->create(['gate_opened_at' => now(), 'gate_reason' => 'consent_talk', 'consent_until' => now()->addMinutes(5)]));
    });

    it('lets the talk about the consent become the consult, once, and every other gate opens once', function (): void {
        $talk = CallSession::factory()->create(['gate_opened_at' => now(), 'gate_reason' => 'consent_talk', 'consent_until' => now()->addMinutes(5)]);
        schemaRefuses(fn () => $talk->update(['gate_opened_at' => now()->addSecond()]), 'the gate opens once');
        schemaAccepts(fn () => $talk->update(['gate_opened_at' => now()->addMinute(), 'gate_reason' => 'recording']));

        schemaRefuses(fn () => $talk->update(['gate_reason' => 'mode_off']), 'the gate opens once');
        schemaRefuses(fn () => $talk->update(['gate_opened_at' => now(), 'gate_reason' => 'consent_talk']), 'the gate opens once');
    });

    it('knows no "confirmed" without "agreed", and nobody waives a recorder that was never asked', function (array $values, string $constraint): void {
        schemaRefuses(fn () => CallSession::factory()->create($values), $constraint);
    })->with([
        'confirmed before agreed' => [['consent_until' => '2027-01-10 10:05+00', 'consent_confirmed_at' => '2027-01-10 10:01+00'], 'call_sessions_consent_check'],
        'waived before asked' => [['recorder_waived_at' => '2027-01-10 10:01+00'], 'call_sessions_recorder_waived_check'],
    ]);
});

describe('quality_reviews', function (): void {
    it('is handed out without points, and done only with all of them', function (): void {
        $review = QualityReview::factory()->create();

        expect($review->fresh()?->scores)->toBeNull()->and($review->fresh()?->total_score)->toBeNull();
        schemaRefuses(fn () => $review->update(['status' => 'done', 'done_at' => now(), 'total_score' => 80]), 'quality_reviews_done_check');
        schemaRefuses(fn () => QualityReview::factory()->create(['total_score' => 80]), 'quality_reviews_done_check');
        schemaRefuses(fn () => QualityReview::factory()->create(['criteria' => []]), 'quality_reviews_criteria_check');
        schemaAccepts(fn () => QualityReview::factory()->done()->create());
        schemaAccepts(fn () => QualityReview::factory()->create(['reviewer_id' => null]));
        schemaRefuses(fn () => QualityReview::factory()->done()->create(['reviewer_id' => null]), 'quality_reviews_reviewer_check');
    });

    it('is never changed after it is done, and its questions never change', function (): void {
        $done = QualityReview::factory()->done()->create();
        $open = QualityReview::factory()->create();

        schemaRefuses(fn () => $done->update(['total_score' => 1]), 'stays as it was judged');
        schemaRefuses(fn () => $open->update(['criteria' => ['something else']]), 'never change');
        // At a deletion of the patient the free words go, and only they.
        schemaRefuses(fn () => $done->fresh()?->update(['comments_enc' => 'other words']), 'stays as it was judged');
        schemaRefuses(fn () => $done->fresh()?->update(['comments_enc' => null, 'total_score' => 1]), 'stays as it was judged');
        $worded = QualityReview::factory()->done()->create(['comments_enc' => 'Rahima was not asked']);
        schemaAccepts(fn () => $worded->update(['comments_enc' => null]));
    });

    it('is never the own consult of the reviewer', function (): void {
        $consult = Consult::factory()->create();
        $doctor = Doctor::query()->findOrFail($consult->doctor_id);
        $other = QualityReview::factory()->create(['consult_id' => $consult->id]);

        schemaRefuses(fn () => QualityReview::factory()->create(['consult_id' => $consult->id, 'reviewer_id' => $doctor->user_id]), 'does not judge an own consult');
        schemaRefuses(fn () => $other->update(['reviewer_id' => $doctor->user_id]), 'does not judge an own consult');
    });
});

it('goes back and forth with rows in every table', function (): void {
    $complete = wp16b_piece(wp16b_sealed());
    $wish = wp16b_piece(['status' => 'asked', 'egress_id' => null]);
    $none = Recording::factory()->create(['status' => 'not_recorded', 'not_recorded_reason' => 'disk_full']);
    RecordingReplay::factory()->create();
    $talk = CallSession::factory()->create(['gate_opened_at' => now(), 'gate_reason' => 'consent_talk', 'consent_until' => now()]);
    $done = QualityReview::factory()->done()->create();
    QualityReview::factory()->create();
    $shape = fn (): array => array_map(fn (string $table): array => [Schema::getColumns($table), Schema::getIndexes($table)],
        ['recordings', 'recording_tracks', 'recording_replays', 'recording_replay_files', 'recording_requests', 'quality_reviews', 'call_sessions']);
    $before = $shape();

    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    wp16b_migration('2026_12_30_016020_extend_quality_reviews')->down();
    wp16b_migration('2026_12_30_016010_extend_recording_tables')->down();

    expect(Schema::hasTable('recording_replay_files'))->toBeFalse()
        ->and(DB::table('recording_tracks')->pluck('id')->all())->toBe([$complete->id])
        ->and(DB::table('recording_tracks')->where('id', $wish->id)->exists())->toBeFalse()
        ->and(DB::table('recordings')->where('id', $none->id)->value('status'))->toBe('failed')
        ->and(DB::table('call_sessions')->where('id', $talk->id)->value('gate_reason'))->toBe('practice')
        ->and(DB::table('quality_reviews')->pluck('id')->all())->toBe([$done->id])
        ->and(Schema::hasColumn('recording_requests', 'reason'))->toBeTrue();

    // What was kept without its new facts is named, never guessed.
    expect(fn () => DB::transaction(fn () => wp16b_migration('2026_12_30_016010_extend_recording_tables')->up()))->toThrow(RuntimeException::class, $complete->id)
        ->and(fn () => DB::transaction(fn () => wp16b_migration('2026_12_30_016020_extend_quality_reviews')->up()))->toThrow(RuntimeException::class, $done->id);
    DB::table('recording_tracks')->delete();
    DB::table('quality_reviews')->delete();
    wp16b_migration('2026_12_30_016010_extend_recording_tables')->up();
    wp16b_migration('2026_12_30_016020_extend_quality_reviews')->up();

    $names = fn (array $shape): array => array_map(fn (array $table): array => [
        collect($table[0])->map(fn (array $c): string => $c['name'].' '.$c['type'].($c['nullable'] ? ' null' : ''))->sort()->values()->all(),
        collect($table[1])->pluck('name')->sort()->values()->all(),
    ], $shape);
    expect($names($shape()))->toEqual($names($before));
});
