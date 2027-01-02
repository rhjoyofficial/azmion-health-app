<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Calls\Models\CallDrop;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Models\DeviceSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * The database rules of WP-16a, migration 2026_12_28_016000 (plan-WP-16 "Database first"): each rule refuses one bad row and lets
 * one good row through. Raw SQL and factories only: no class of ours stands in between. Two connections are in
 * Concurrency/Wp16RaceTest.
 */

const WP16_MIGRATION = '2026_12_28_016000_extend_call_tables';

function wp16_migration(): object
{
    return require database_path('migrations/'.WP16_MIGRATION.'.php');
}

/** An open call. @param array<string, mixed> $values */
function wp16_call(array $values = []): CallSession
{
    return CallSession::factory()->create($values)->refresh();
}

/** @param array<string, mixed> $values */
function wp16_set(CallSession $call, array $values): int
{
    return DB::table('call_sessions')->where('id', $call->id)->update($values);
}

/** @param array<string, mixed> $values */
function wp16_ring(CallSession $call, array $values = []): string
{
    $id = (string) Str::uuid7();
    DB::table('call_rings')->insert(['id' => $id, 'call_session_id' => $call->id, 'rung_by' => User::factory()->create()->id, 'rung_at' => '2027-01-10 10:00+00', ...$values]);

    return $id;
}

/** @param array<string, mixed> $values */
function wp16_gap(array $values): bool
{
    return DB::table('call_look_gaps')->insert(['id' => (string) Str::uuid7(), 'reason' => 'silent', 'started_at' => '2027-01-10 10:00+00', ...$values]);
}

describe('call_sessions: one try to call', function (): void {
    it('keeps one open call per consult, and lets the next one begin when it has ended', function (): void {
        $call = wp16_call();

        schemaRefuses(fn () => wp16_call(['consult_id' => $call->consult_id, 'attempt_no' => 2]), 'call_sessions_one_open_unique');
        wp16_set($call, ['ended_at' => '2027-01-10 10:00+00', 'end_reason' => 'doctor_dropped']);
        schemaAccepts(fn () => wp16_call(['consult_id' => $call->consult_id, 'attempt_no' => 2]));
    });

    it('refuses values outside the rules', function (array $values, string $constraint): void {
        $call = wp16_call();

        schemaRefuses(fn () => wp16_set($call, $values), $constraint);
    })->with([
        'opened by nobody we know' => [['opened_by_role' => 'supervisor'], 'call_sessions_opened_by_role_check'],
        'a gate for no known reason' => [['gate_opened_at' => '2027-01-10 10:00+00', 'gate_reason' => 'hurry'], 'call_sessions_gate_reason_check'],
        'a gate without its reason' => [['gate_opened_at' => '2027-01-10 10:00+00'], 'call_sessions_gate_check'],
        'a reason without the gate' => [['gate_reason' => 'practice'], 'call_sessions_gate_check'],
        'deleted there while it runs here' => [['closed_at' => '2027-01-10 10:00+00'], 'call_sessions_closed_check'],
        'less than no time together' => [['together_seconds' => -1], 'call_sessions_together_seconds_check'],
        'an unknown answer' => [['decided_at' => '2027-01-10 10:00+00', 'decision' => 'perhaps', 'decided_by_system' => true], 'call_sessions_decision_check'],
        'an answer without its time' => [['decision' => 'enough', 'decided_by_system' => true], 'call_sessions_decided_check'],
        'an answer nobody gave' => [['decided_at' => '2027-01-10 10:00+00', 'decision' => 'enough'], 'call_sessions_decided_check'],
        'a system that decided nothing' => [['decided_by_system' => true], 'call_sessions_decided_check'],
        'an unknown statement' => [['doctor_statement' => 'perhaps', 'doctor_statement_at' => '2027-01-10 10:00+00'], 'call_sessions_doctor_statement_check'],
        'a statement without its time' => [['doctor_statement' => 'enough'], 'call_sessions_stated_check'],
        'a "no" without a sentence' => [['doctor_statement' => 'not_enough', 'doctor_statement_at' => '2027-01-10 10:00+00'], 'call_sessions_stated_check'],
        'a sentence without a statement' => [['doctor_statement_note' => 'x'], 'call_sessions_stated_check'],
    ]);

    it('refuses an answer that a person and the system gave', function (): void {
        $call = wp16_call();
        $user = User::factory()->create();

        schemaRefuses(fn () => wp16_set($call, ['decided_at' => '2027-01-10 10:00+00', 'decision' => 'enough', 'decided_by' => $user->id, 'decided_by_system' => true]), 'call_sessions_decided_check');
        schemaAccepts(fn () => wp16_set($call, ['decided_at' => '2027-01-10 10:00+00', 'decision' => 'enough', 'decided_by' => $user->id]));
    });

    it('ends for each reason there is', function (string $reason): void {
        schemaAccepts(fn () => wp16_set(wp16_call(), ['ended_at' => '2027-01-10 10:00+00', 'end_reason' => $reason]));
    })->with(['normal', 'patient_dropped', 'doctor_dropped', 'network', 'timeout', 'service_down', 'consent_refused', 'consent_withdrawn', 'time_limit', 'before_gate']);

    it('opens the gate once', function (): void {
        $call = wp16_call(['gate_opened_at' => '2027-01-10 10:00+00', 'gate_reason' => 'practice']);

        schemaRefuses(fn () => wp16_set($call, ['gate_opened_at' => '2027-01-10 10:01+00']), 'the gate opens once');
        schemaRefuses(fn () => wp16_set($call, ['gate_opened_at' => null, 'gate_reason' => null]), 'the gate opens once');
        schemaAccepts(fn () => wp16_set($call, ['last_seen_at' => '2027-01-10 10:01+00']));
    });

    it('stays as it ended', function (): void {
        $call = wp16_call(['ended_at' => '2027-01-10 10:00+00', 'end_reason' => 'normal']);

        schemaRefuses(fn () => wp16_set($call, ['ended_at' => null, 'end_reason' => null]), 'an ended call stays as it ended');
        schemaRefuses(fn () => wp16_set($call, ['end_reason' => 'timeout']), 'an ended call stays as it ended');
        schemaAccepts(fn () => wp16_set($call, ['closed_at' => '2027-01-10 10:01+00', 'decide_until' => '2027-01-10 10:15+00']));
    });

    it('keeps its consult, number, room and server', function (string $column, mixed $value): void {
        schemaRefuses(fn () => wp16_set(wp16_call(), [$column => $value]), 'its consult, number, room and server never change');
    })->with([['attempt_no', 9], ['livekit_room', 'another'], ['node', 'second']]);

    it('keeps an answer; the office replaces "to_office" once', function (): void {
        $user = User::factory()->create();
        $given = wp16_call(['decided_at' => '2027-01-10 10:00+00', 'decision' => 'enough', 'decided_by_system' => true]);
        $open = wp16_call(['decided_at' => '2027-01-10 10:00+00', 'decision' => 'to_office', 'decided_by_system' => true]);
        $answer = ['decided_at' => '2027-01-10 12:00+00', 'decision' => 'not_enough', 'decided_by' => $user->id, 'decided_by_system' => false];

        schemaRefuses(fn () => wp16_set($given, $answer), 'only the office replaces to_office, once');
        schemaRefuses(fn () => wp16_set($open, ['decision' => 'enough']), 'only the office replaces to_office, once');
        schemaRefuses(fn () => wp16_set($open, ['decided_at' => null, 'decision' => null, 'decided_by_system' => false]), 'only the office replaces to_office, once');
        schemaAccepts(fn () => wp16_set($open, $answer));
        schemaRefuses(fn () => wp16_set($open, [...$answer, 'decision' => 'enough']), 'only the office replaces to_office, once');
    });
});

describe('call_participants: one place per person', function (): void {
    it('has one place for a login in one call', function (): void {
        $place = CallParticipant::factory()->create();

        schemaRefuses(fn () => CallParticipant::factory()->create(['call_session_id' => $place->call_session_id, 'user_id' => $place->user_id]), 'call_participants_one_place_unique');
        schemaAccepts(fn () => CallParticipant::factory()->create(['user_id' => $place->user_id]));
    });

    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => CallParticipant::factory()->create($values), $constraint);
    })->with([
        'wanted to come in, for no known reason' => [['tried_at' => '2027-01-10 10:00+00', 'tried_reason' => 'bored'], 'call_participants_tried_reason_check'],
        'wanted to come in, without a reason' => [['tried_at' => '2027-01-10 10:00+00'], 'call_participants_tried_check'],
        'taken out for no known reason' => [['removed_at' => '2027-01-10 10:00+00', 'removed_reason' => 'rude'], 'call_participants_removed_reason_check'],
        'taken out without a reason' => [['removed_at' => '2027-01-10 10:00+00'], 'call_participants_removed_check'],
        'taken out and still there' => [['removed_at' => '2027-01-10 10:00+00', 'removed_reason' => 'left', 'connected' => true], 'call_participants_removed_check'],
        'less than no picture' => [['video_seconds' => -1], 'call_participants_video_seconds_check'],
    ]);

    it('forgets the device when its session is deleted, and keeps the place', function (): void {
        $device = DeviceSession::factory()->create();
        $place = CallParticipant::factory()->create(['device_session_id' => $device->id]);

        DB::table('device_sessions')->where('id', $device->id)->delete();

        expect($place->refresh()->device_session_id)->toBeNull();
    });
});

describe('call_rings', function (): void {
    it('rings once at a time, and again when the ring is over', function (): void {
        $call = wp16_call();
        $ring = wp16_ring($call);

        schemaRefuses(fn () => wp16_ring($call), 'call_rings_one_open_unique');
        DB::table('call_rings')->where('id', $ring)->update(['ended_at' => '2027-01-10 10:01+00']);
        schemaAccepts(fn () => wp16_ring($call));
    });

    it('is answered or declined, never both, and is over then', function (): void {
        $call = wp16_call();
        $at = '2027-01-10 10:01+00';

        schemaRefuses(fn () => wp16_ring($call, ['answered_at' => $at, 'declined_at' => $at, 'ended_at' => $at]), 'call_rings_answer_check');
        schemaRefuses(fn () => wp16_ring($call, ['answered_at' => $at]), 'call_rings_ended_check');
        schemaAccepts(fn () => wp16_ring($call, ['answered_at' => $at, 'ended_at' => $at]));
        schemaAccepts(fn () => wp16_ring($call, ['declined_at' => $at, 'ended_at' => $at]));
    });
});

describe('call_look_gaps and call_look_state', function (): void {
    it('keeps a hole with its end; only a shut door is open', function (): void {
        $call = wp16_call();

        schemaRefuses(fn () => wp16_gap(['reason' => 'asleep', 'ended_at' => '2027-01-10 10:02+00']), 'call_look_gaps_reason_check');
        schemaRefuses(fn () => wp16_gap([]), 'call_look_gaps_open_check');
        schemaRefuses(fn () => wp16_gap(['reason' => 'door_shut', 'call_session_id' => $call->id]), 'call_look_gaps_open_check');
        schemaRefuses(fn () => wp16_gap(['ended_at' => '2027-01-10 09:59+00']), 'call_look_gaps_order_check');
        schemaAccepts(fn () => wp16_gap(['call_session_id' => $call->id, 'ended_at' => '2027-01-10 10:02+00']));
        schemaAccepts(fn () => wp16_gap(['reason' => 'door_shut']));
        schemaRefuses(fn () => wp16_gap(['reason' => 'door_shut', 'started_at' => '2027-01-10 11:00+00']), 'call_look_gaps_one_open_unique');
    });

    it('has one row per call server', function (): void {
        DB::table('call_look_state')->insert(['node' => 'main', 'last_good_at' => '2027-01-10 10:00+00']);

        schemaRefuses(fn () => DB::table('call_look_state')->insert(['node' => 'main']), 'call_look_state_pkey');
        schemaRefuses(fn () => DB::table('call_look_state')->insert(['node' => '']), 'call_look_state_node_check');
        schemaAccepts(fn () => DB::table('call_look_state')->insert(['node' => 'second']));
    });
});

describe('breaks, invitations, consults, consents', function (): void {
    it('has one open break per side', function (): void {
        $drop = CallDrop::factory()->create(['party' => 'patient', 'reconnected_at' => null, 'outcome' => null]);
        $same = ['call_session_id' => $drop->call_session_id, 'reconnected_at' => null, 'outcome' => null];

        schemaRefuses(fn () => CallDrop::factory()->create([...$same, 'party' => 'patient']), 'call_drops_one_open_unique');
        schemaAccepts(fn () => CallDrop::factory()->create([...$same, 'party' => 'doctor']));
        $drop->update(['reconnected_at' => now(), 'outcome' => 'reconnected']);
        schemaAccepts(fn () => CallDrop::factory()->create([...$same, 'party' => 'patient']));
    });

    it('counts five wrong codes and no more, and takes an invitation only with its terms', function (): void {
        schemaRefuses(fn () => CallInvite::factory()->create(['wrong_tries' => 6]), 'call_invites_wrong_tries_check');
        schemaAccepts(fn () => CallInvite::factory()->create(['wrong_tries' => 5]));
        schemaRefuses(fn () => CallInvite::factory()->create(['accepted_at' => now()]), 'call_invites_terms_check');
        // A number without an account: a row, but nobody comes in with it, and one live row per number.
        $number = ['invited_user_id' => null, 'phone_hash' => random_bytes(32), 'phone_last3' => '678', 'consult_id' => Consult::factory()->create()->id];
        CallInvite::factory()->create($number);
        schemaRefuses(fn () => CallInvite::factory()->create($number), 'call_invites_one_number_unique');
        schemaRefuses(fn () => CallInvite::factory()->create(['invited_user_id' => null]), 'call_invites_whom_check');
        schemaRefuses(fn () => CallInvite::factory()->create(['invited_user_id' => null, 'phone_hash' => random_bytes(32), 'accepted_at' => now(), 'terms_version' => 1]), 'call_invites_whom_check');
        schemaRefuses(fn () => CallInvite::factory()->create(['phone_hash' => random_bytes(31)]), 'call_invites_phone_hash_check');
        schemaRefuses(fn () => CallInvite::factory()->create(['phone_last3' => '01712345678']), 'call_invites_phone_last3_check');
        schemaAccepts(fn () => CallInvite::factory()->create(['accepted_at' => now(), 'terms_version' => 1]));
    });

    it('needs a sentence for "not enough"', function (): void {
        $consult = Consult::factory()->inProgress()->create(['status' => 'ended', 'ended_at' => now()]);

        schemaRefuses(fn () => $consult->update(['service_outcome' => 'not_enough']), 'consults_service_outcome_note_check');
        schemaAccepts(fn () => $consult->refresh()->update(['service_outcome' => 'not_enough', 'service_outcome_note' => 'The sound was gone.']));
        schemaAccepts(fn () => Consult::factory()->inProgress()->create(['service_outcome' => 'enough']));
    });

    it('names the doctor who heard a spoken yes, and only then', function (): void {
        $doctor = Doctor::factory()->create();
        $spoken = ['method' => 'doctor_verbal', 'context' => 'consult', 'recording_offset_ms' => 61_000];

        schemaRefuses(fn () => ConsentRecord::factory()->create($spoken), 'consent_records_heard_by_check');
        schemaRefuses(fn () => ConsentRecord::factory()->create(['heard_by_doctor_id' => $doctor->id]), 'consent_records_heard_by_check');
        schemaAccepts(fn () => ConsentRecord::factory()->create([...$spoken, 'heard_by_doctor_id' => $doctor->id]));
    });
});

it('goes back and forth with rows in every table', function (): void {
    $user = User::factory()->create();
    $doctor = Doctor::factory()->create();
    $call = wp16_call(['ended_at' => '2027-01-10 10:00+00', 'end_reason' => 'before_gate', 'gate_opened_at' => '2027-01-10 09:50+00', 'gate_reason' => 'practice',
        'decide_until' => '2027-01-10 10:15+00', 'decided_at' => '2027-01-10 10:05+00', 'decision' => 'enough', 'decided_by' => $user->id, 'together_seconds' => 40]);
    $place = CallParticipant::factory()->create(['call_session_id' => $call->id, 'removed_at' => now(), 'removed_reason' => 'left', 'tried_at' => now(), 'tried_reason' => 'other']);
    wp16_ring($call);
    wp16_gap(['reason' => 'door_shut']);
    DB::table('call_look_state')->insert(['node' => 'main']);
    CallDrop::factory()->create(['call_session_id' => $call->id]);
    CallInvite::factory()->create(['wrong_tries' => 3]);
    $consent = ConsentRecord::factory()->create(['method' => 'doctor_verbal', 'context' => 'consult', 'recording_offset_ms' => 5, 'heard_by_doctor_id' => $doctor->id]);
    // By name: what comes back stands behind the columns of the migrations after this one.
    $shape = fn (): array => array_map(fn (array $parts): array => collect($parts)->sortBy('name')->values()->all(),
        [Schema::getColumns('call_sessions'), Schema::getIndexes('call_sessions'), Schema::getColumns('call_participants')]);
    $before = $shape();

    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    wp16_migration()->down();

    expect(Schema::hasTable('call_rings'))->toBeFalse()->and(Schema::hasTable('call_look_state'))->toBeFalse()
        ->and(Schema::hasColumn('call_sessions', 'decide_until'))->toBeFalse()->and(Schema::hasColumn('consent_records', 'heard_by_doctor_id'))->toBeFalse()->and(Schema::hasColumn('consults', 'doctor_changed_at'))->toBeFalse()
        ->and(DB::table('call_sessions')->where('id', $call->id)->value('end_reason'))->toBe('normal')
        ->and(DB::table('call_participants')->where('id', $place->id)->exists())->toBeTrue();
    schemaRefuses(fn () => DB::table('call_sessions')->where('id', $call->id)->update(['end_reason' => 'before_gate']), 'call_sessions_end_reason_check');

    // A spoken consent of before does not say who heard it: the way up names the row and stops.
    expect(fn () => DB::transaction(fn () => wp16_migration()->up()))->toThrow(RuntimeException::class, $consent->id);
    DB::statement('ALTER TABLE consent_records DISABLE TRIGGER USER');
    DB::table('consent_records')->where('id', $consent->id)->delete();
    DB::statement('ALTER TABLE consent_records ENABLE TRIGGER USER');
    wp16_migration()->up();

    expect($shape())->toEqual($before)
        ->and(DB::table('call_sessions')->where('id', $call->id)->value('node'))->toBe('main');
});
