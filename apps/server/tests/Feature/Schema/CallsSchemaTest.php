<?php

declare(strict_types=1);

use App\Core\Database\Casts\Bytea;
use App\Models\User;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\CallDrop;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Models\CallMessage;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallQualityStat;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\ConsultChecklistItem;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingAccessLog;
use App\Modules\Calls\Models\RecordingModeRule;
use App\Modules\Calls\Models\RecordingReplay;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Prescriptions\Models\Prescription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * M05 Calls (spec/02 section 6, plan-WP-04 decisions 3, 4, 5, 12, 13, review item R4): what the database itself
 * refuses. Two-connection races are written by the lead in ConcurrencyTest.
 */

/** A uuid that matches no row. */
function callsMissingId(): string
{
    return (string) Str::uuid7();
}

/** An instant booking already assigned to $doctor (no slot), and its consult in $status with that doctor. */
function callsInstantConsult(Doctor $doctor, string $status = 'waiting'): Consult
{
    $booking = Booking::factory()->instant()->create(['status' => 'assigned', 'doctor_id' => $doctor->id]);
    $factory = Consult::factory();
    if ($status === 'in_progress') {
        $factory = $factory->inProgress();
    }

    return $factory->create(['booking_id' => $booking->id, 'status' => $status]);
}

it('builds a row with every factory of the module', function (): void {
    schemaAccepts(function (): void {
        foreach ([Consult::class, ConsultChecklistItem::class, CallSession::class, CallParticipant::class, CallInvite::class,
            CallDrop::class, CallQualityStat::class, CallMessage::class, RecordingModeRule::class, Recording::class,
            RecordingTrack::class, RecordingAccessLog::class, RecordingReplay::class] as $model) {
            $model::factory()->create();
        }
    });
});

describe('consults', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => Consult::factory()->create($values), $constraint);
    })->with([
        'mode' => [['mode' => 'chat'], 'consults_mode_check'],
        'label' => [['label' => 'second'], 'consults_label_check'],
        'close_kind' => [['close_kind' => 'other'], 'consults_close_kind_check'],
        'service_outcome' => [['service_outcome' => 'fine'], 'consults_service_outcome_check'],
        'recording_mode' => [['recording_mode' => 'video_only'], 'consults_recording_mode_check'],
        'recording_mode_source' => [['recording_mode_source' => 'guess'], 'consults_recording_mode_source_check'],
        'audio consult recording video' => [['recording_mode_source' => 'audio_consult', 'recording_mode' => 'audio_video'], 'consults_audio_consult_check'],
        'negative video seconds' => [['video_seconds' => -1], 'consults_video_seconds_check'],
        'quality summary not an object' => [['quality_summary' => ['a']], 'consults_quality_summary_check'],
        'call started without consent' => [['status' => 'in_progress'], 'consults_consent_check'],
        'missing duty shift' => [['duty_shift_id' => callsMissingId()], 'consults_duty_shift_id_foreign'],
    ]);

    it('refuses a status outside the list', function (): void {
        // With consent: a status outside the waiting list meets consults_consent_check first (CHECKs run by name).
        schemaRefuses(fn () => Consult::factory()->inProgress()->create(['status' => 'paid']), 'consults_status_check');
    });

    it('refuses a started consult without a doctor (decision 5)', function (string $status): void {
        schemaRefuses(fn () => Consult::factory()->inProgress()->create(['status' => $status, 'doctor_id' => null]), 'consults_doctor_check');
    })->with(['in_progress', 'interrupted', 'ended']);

    it('refuses closing without the checklist, the close kind or the close time', function (): void {
        $closed = [
            'status' => 'closed', 'close_kind' => 'signed', 'closed_at' => CarbonImmutable::now(), 'checklist_done_at' => CarbonImmutable::now(),
            'closed_by' => User::factory()->create()->id,
        ];

        schemaRefuses(fn () => Consult::factory()->inProgress()->create([...$closed, 'checklist_done_at' => null]), 'consults_checklist_check');
        schemaRefuses(fn () => Consult::factory()->inProgress()->create([...$closed, 'close_kind' => null, 'close_reason_enc' => 'x']), 'consults_closed_check');
        schemaRefuses(fn () => Consult::factory()->inProgress()->create([...$closed, 'closed_at' => null]), 'consults_closed_check');
        // plan-WP-17 decision 24: who closed it.
        schemaRefuses(fn () => Consult::factory()->inProgress()->create([...$closed, 'closed_by' => null]), 'consults_closed_by_check');
        schemaAccepts(fn () => Consult::factory()->inProgress()->create($closed));
    });

    it('accepts the edges: a waiting or cancelled consult without a doctor, an audio consult recording audio only', function (): void {
        schemaAccepts(function (): void {
            $instant = Booking::factory()->instant()->create();
            Consult::factory()->create(['booking_id' => $instant->id, 'status' => 'waiting']);
            $cancelled = Booking::factory()->instant()->create(['status' => 'cancelled']);
            Consult::factory()->create(['booking_id' => $cancelled->id, 'status' => 'cancelled']);
            Consult::factory()->create(['mode' => 'audio', 'recording_mode' => 'audio_only', 'recording_mode_source' => 'audio_consult']);
            Consult::factory()->create(['quality_summary' => ['avg_bitrate_kbps' => 800, 'drops' => 1]]);
        });
    });

    it('allows one consult per booking', function (): void {
        $consult = Consult::factory()->create();

        schemaRefuses(fn () => Consult::factory()->create(['booking_id' => $consult->booking_id]), 'consults_booking_id_unique');
    });

    it("names its booking's patient and doctor (composite FKs, decision 4)", function (): void {
        $booking = Booking::factory()->create();
        $otherBooking = Booking::factory()->create();

        schemaRefuses(fn () => Consult::factory()->create(['booking_id' => $booking->id, 'person_id' => $otherBooking->person_id]), 'consults_booking_person_foreign');
        schemaRefuses(fn () => Consult::factory()->create(['booking_id' => $booking->id, 'doctor_id' => $otherBooking->doctor_id]), 'consults_booking_doctor_foreign');
        schemaAccepts(fn () => Consult::factory()->create(['booking_id' => $booking->id]));
    });

    it("starts the call only on the patient's own consent record", function (): void {
        $consult = Consult::factory()->waiting()->create();
        $foreign = ConsentRecord::factory()->create();
        $own = ConsentRecord::factory()->create(['person_id' => $consult->person_id]);

        schemaRefuses(fn () => $consult->update(['status' => 'in_progress', 'consent_record_id' => $foreign->id]), 'consults_consent_person_foreign');
        schemaAccepts(fn () => $consult->update(['status' => 'in_progress', 'consent_record_id' => $own->id]));
    });

    it('follows its booking to another doctor while the consult waits (R4: both rows read back)', function (): void {
        [$first, $second] = Doctor::factory()->count(2)->create();
        $consult = callsInstantConsult($first);

        schemaAccepts(fn () => Booking::query()->whereKey($consult->booking_id)->update(['doctor_id' => $second->id]));

        expect(Booking::query()->whereKey($consult->booking_id)->value('doctor_id'))->toBe($second->id)
            ->and($consult->fresh()?->doctor_id)->toBe($second->id);
    });

    it('also follows while the consult is still unpaid', function (): void {
        [$first, $second] = Doctor::factory()->count(2)->create();
        $consult = callsInstantConsult($first, 'pending_payment');

        Booking::query()->whereKey($consult->booking_id)->update(['doctor_id' => $second->id]);

        expect($consult->fresh()?->doctor_id)->toBe($second->id);
    });

    it('refuses passing the booking once the call has started, and nothing moves (R4)', function (string $status): void {
        [$first, $second] = Doctor::factory()->count(2)->create();
        $consult = callsInstantConsult($first, 'in_progress');
        if ($status !== 'in_progress') {
            $consult->update(['status' => $status]);
        }

        schemaRefuses(fn () => Booking::query()->whereKey($consult->booking_id)->update(['doctor_id' => $second->id]), "the doctor cannot change once the consult is {$status}");

        expect(Booking::query()->whereKey($consult->booking_id)->value('doctor_id'))->toBe($first->id)
            ->and($consult->fresh()?->doctor_id)->toBe($first->id);
    })->with(['in_progress', 'interrupted', 'ended']);

    it('refuses passing the booking after a prescription exists, even while the consult waits (R4)', function (): void {
        [$first, $second] = Doctor::factory()->count(2)->create();
        $consult = callsInstantConsult($first);
        Prescription::factory()->create(['consult_id' => $consult->id]);

        schemaRefuses(fn () => Booking::query()->whereKey($consult->booking_id)->update(['doctor_id' => $second->id]), 'prescriptions_consult_doctor_foreign');

        expect($consult->fresh()?->doctor_id)->toBe($first->id);
    });

    it('keeps NULL when an instant booking gets its first doctor; the assign step then sets the same doctor only (R4)', function (): void {
        [$doctor, $other] = Doctor::factory()->count(2)->create();
        $booking = Booking::factory()->instant()->create();
        $consult = Consult::factory()->create(['booking_id' => $booking->id, 'status' => 'waiting']);

        Booking::query()->whereKey($booking->id)->update(['doctor_id' => $doctor->id, 'status' => 'assigned']);
        expect($consult->fresh()?->doctor_id)->toBeNull();

        schemaRefuses(fn () => $consult->update(['doctor_id' => $other->id]), 'consults_booking_doctor_foreign');
        schemaAccepts(fn () => $consult->update(['doctor_id' => $doctor->id]));
    });

    it('refuses changing the doctor of a started consult directly', function (): void {
        $consult = callsInstantConsult(Doctor::factory()->create(), 'in_progress');

        schemaRefuses(fn () => $consult->update(['doctor_id' => null]), 'the doctor cannot change once the consult is in_progress');
    });

    it('never moves a consult to another booking or person', function (): void {
        $consult = Consult::factory()->create();
        $other = Booking::factory()->create();

        schemaRefuses(fn () => $consult->update(['booking_id' => $other->id, 'person_id' => $other->person_id, 'doctor_id' => $other->doctor_id]), 'booking_id and person_id never change');
    });

    it('keeps the booking and duty shift while a consult points at them (RESTRICT)', function (): void {
        $consult = Consult::factory()->create(['duty_shift_id' => DutyShift::factory()]);

        schemaRefuses(fn () => Booking::query()->whereKey($consult->booking_id)->delete(), 'consults_booking');
        schemaRefuses(fn () => DutyShift::query()->whereKey($consult->duty_shift_id)->delete(), 'consults_duty_shift_id_foreign');
    });

    it('sets the health worker to NULL when that login goes (decision 3)', function (): void {
        $worker = User::factory()->kind('staff')->create();
        $consult = Consult::factory()->create(['assisted_by_user_id' => $worker->id]);

        DB::table('users')->where('id', $worker->id)->delete();

        expect($consult->fresh()?->assisted_by_user_id)->toBeNull();
    });
});

describe('consult_checklist_items', function (): void {
    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => ConsultChecklistItem::factory()->create($values), $constraint);
    })->with([
        'item_key' => [['item_key' => 'smiled'], 'consult_checklist_items_item_key_check'],
        'done and not applicable' => [['not_applicable' => true], 'consult_checklist_items_done_or_na_check'],
    ]);

    it('keeps one row per item per consult and goes with its consult (CASCADE)', function (): void {
        $item = ConsultChecklistItem::factory()->create();

        schemaRefuses(fn () => ConsultChecklistItem::factory()->create(['consult_id' => $item->consult_id]), 'consult_checklist_items_consult_item_unique');
        schemaAccepts(fn () => ConsultChecklistItem::factory()->create(['consult_id' => $item->consult_id, 'item_key' => 'adult_present_for_child', 'done_at' => null, 'not_applicable' => true]));

        Consult::query()->whereKey($item->consult_id)->delete();
        expect(ConsultChecklistItem::query()->where('consult_id', $item->consult_id)->count())->toBe(0);
    });
});

describe('call_sessions', function (): void {
    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => CallSession::factory()->create($values), $constraint);
    })->with([
        'attempt 0' => [['attempt_no' => 0], 'call_sessions_attempt_no_check'],
        'end_reason' => [['end_reason' => 'bored'], 'call_sessions_end_reason_check'],
    ]);

    it('keeps rooms unique and one session per attempt, and the consult while a session points at it', function (): void {
        $session = CallSession::factory()->create();

        schemaRefuses(fn () => CallSession::factory()->create(['livekit_room' => $session->livekit_room]), 'call_sessions_livekit_room_unique');
        schemaRefuses(fn () => CallSession::factory()->create(['consult_id' => $session->consult_id]), 'call_sessions_consult_attempt_unique');
        // One open try per consult since plan-WP-16 (Wp16SchemaTest), so the second one here has ended.
        schemaAccepts(fn () => CallSession::factory()->create(['consult_id' => $session->consult_id, 'attempt_no' => 2, 'ended_at' => CarbonImmutable::now(), 'end_reason' => 'normal']));
        schemaRefuses(fn () => Consult::query()->whereKey($session->consult_id)->delete(), 'call_sessions_consult_id_foreign');
    });
});

describe('call_participants', function (): void {
    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => CallParticipant::factory()->create($values), $constraint);
    })->with([
        'role' => [['role' => 'spectator'], 'call_participants_role_check'],
        'a person without a login' => [['user_id' => null], 'call_participants_user_check'],
        'negative drops' => [['drop_count' => -1], 'call_participants_drop_count_check'],
        'negative fallback' => [['audio_fallback_seconds' => -1], 'call_participants_audio_fallback_seconds_check'],
    ]);

    it('lets only the AI agent join without a login; identities are unique per session; they go with the session', function (): void {
        $participant = CallParticipant::factory()->create();

        schemaAccepts(fn () => CallParticipant::factory()->create(['call_session_id' => $participant->call_session_id, 'user_id' => null, 'role' => 'ai_agent']));
        schemaRefuses(fn () => CallParticipant::factory()->create(['call_session_id' => $participant->call_session_id, 'livekit_identity' => $participant->livekit_identity]), 'call_participants_session_identity_unique');

        CallSession::query()->whereKey($participant->call_session_id)->delete();
        expect(CallParticipant::query()->where('call_session_id', $participant->call_session_id)->count())->toBe(0);
    });
});

describe('call_invites', function (): void {
    it('stores the code hash as 32 bytes (decision 12)', function (): void {
        schemaRefuses(fn () => CallInvite::factory()->create(['code_hash' => random_bytes(31)]), 'call_invites_code_hash_check');

        $invite = CallInvite::factory()->create(['code_hash' => $hash = random_bytes(32)]);
        expect($invite->fresh()?->code_hash)->toBe($hash)
            ->and(CallInvite::query()->where('code_hash', Bytea::literal($hash))->count())->toBe(1);
    });

    it('keeps one live invite per person per consult; a revoked one frees the place', function (): void {
        $invite = CallInvite::factory()->create();
        $again = ['consult_id' => $invite->consult_id, 'invited_user_id' => $invite->invited_user_id];

        schemaRefuses(fn () => CallInvite::factory()->create($again), 'call_invites_one_live_unique');
        $invite->update(['revoked_at' => CarbonImmutable::now()]);
        schemaAccepts(fn () => CallInvite::factory()->create($again));
    });
});

describe('call_drops', function (): void {
    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => CallDrop::factory()->create($values), $constraint);
    })->with([
        'party' => [['party' => 'network'], 'call_drops_party_check'],
        'outcome' => [['outcome' => 'ignored'], 'call_drops_outcome_check'],
        'reconnected without the time' => [['outcome' => 'reconnected'], 'call_drops_reconnected_check'],
        'a slot hold after a patient drop' => [['hold_until' => CarbonImmutable::now()->addMinutes(10)], 'call_drops_hold_check'],
    ]);

    it('refuses a made-up refund or support task since the lead joined the groups (001100)', function (): void {
        $drop = ['party' => 'doctor', 'hold_until' => CarbonImmutable::now()->addMinutes(10), 'outcome' => 'refund'];
        schemaRefuses(fn () => CallDrop::factory()->create($drop + ['refund_id' => callsMissingId()]), 'call_drops_refund_id_foreign');
        schemaRefuses(fn () => CallDrop::factory()->create($drop + ['support_task_id' => callsMissingId()]), 'call_drops_support_task_id_foreign');
    });
});

describe('call_quality_stats', function (): void {
    it('is partitioned monthly on minute, and a row lands in its month', function (): void {
        $stat = CallQualityStat::factory()->create();

        $partition = DB::selectOne(
            'SELECT tableoid::regclass::text AS name FROM call_quality_stats WHERE id = ? AND minute = ?',
            [$stat->id, $stat->minute],
        )->name;
        expect($partition)->toBe('call_quality_stats_'.CarbonImmutable::now('UTC')->format('Y_m'));
    });

    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => CallQualityStat::factory()->create($values), $constraint);
    })->with([
        'quality' => [['quality' => 'awful'], 'call_quality_stats_quality_check'],
        'negative bitrate' => [['bitrate_kbps' => -1], 'call_quality_stats_bitrate_kbps_check'],
        'loss above 1000 per mille' => [['packet_loss_pm' => 1001], 'call_quality_stats_packet_loss_pm_check'],
        'negative rtt' => [['rtt_ms' => -1], 'call_quality_stats_rtt_ms_check'],
    ]);

    it('takes whole UTC minutes only, one row per participant per minute', function (): void {
        $stat = CallQualityStat::factory()->create();

        schemaRefuses(fn () => CallQualityStat::factory()->create(['minute' => CarbonImmutable::now('UTC')->startOfMinute()->addSeconds(30)]), 'call_quality_stats_minute_check');
        schemaRefuses(fn () => CallQualityStat::factory()->create(['call_participant_id' => $stat->call_participant_id, 'consult_id' => $stat->consult_id]), 'Key (call_participant_id, minute)');
    });

    it('refuses a minute outside every partition (no DEFAULT partition)', function (): void {
        schemaRefuses(fn () => CallQualityStat::factory()->create(['minute' => CarbonImmutable::parse('2020-01-01 10:00', 'UTC')]), 'no partition of relation');
    });

    it('is never emptied at once: TRUNCATE of the table or of a month is refused', function (): void {
        CallQualityStat::factory()->create();

        schemaRefuses(fn () => DB::statement('TRUNCATE call_quality_stats'), 'TRUNCATE refused');
        schemaRefuses(fn () => DB::statement('TRUNCATE call_quality_stats_'.CarbonImmutable::now('UTC')->format('Y_m')), 'TRUNCATE refused');
    });
});

describe('call_messages', function (): void {
    it('needs a body or a file', function (): void {
        schemaRefuses(fn () => CallMessage::factory()->create(['body_enc' => null]), 'call_messages_content_check');
    });

    it('stores the body encrypted', function (): void {
        $message = CallMessage::factory()->create(['body_enc' => 'chest pain since morning']);

        expect(DB::table('call_messages')->where('id', $message->id)->value('body_enc'))->not->toContain('chest pain')
            ->and($message->fresh()?->body_enc)->toBe('chest pain since morning');
    });

    it('is append-only: UPDATE, DELETE and TRUNCATE are refused by the database', function (): void {
        $message = CallMessage::factory()->create();

        schemaRefuses(fn () => DB::table('call_messages')->where('id', $message->id)->update(['sent_at' => CarbonImmutable::now()]), 'append-only table call_messages');
        schemaRefuses(fn () => DB::table('call_messages')->where('id', $message->id)->delete(), 'append-only table call_messages');
        schemaRefuses(fn () => DB::statement('TRUNCATE call_messages'), 'append-only table call_messages');
    });

    it('keeps its consult (RESTRICT)', function (): void {
        $message = CallMessage::factory()->create();

        schemaRefuses(fn () => Consult::query()->whereKey($message->consult_id)->delete(), 'call_messages_consult_id_foreign');
    });
});

describe('recording_mode_rules', function (): void {
    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => RecordingModeRule::factory()->create($values), $constraint);
    })->with([
        'booking_kind' => [['booking_kind' => 'walk_in'], 'recording_mode_rules_booking_kind_check'],
        'mode' => [['mode' => 'video_only'], 'recording_mode_rules_mode_check'],
        'short reason' => [['reason' => 'abc'], 'recording_mode_rules_reason_check'],
        'neither speciality nor kind' => [['speciality_id' => null, 'booking_kind' => null], 'recording_mode_rules_target_check'],
    ]);

    it('keeps one active rule per speciality and consult type, NULL counting as a value', function (): void {
        $speciality = Speciality::factory()->create();
        RecordingModeRule::factory()->create(['speciality_id' => $speciality->id]);
        RecordingModeRule::factory()->create(['speciality_id' => null, 'booking_kind' => 'instant']);

        schemaRefuses(fn () => RecordingModeRule::factory()->create(['speciality_id' => $speciality->id]), 'recording_mode_rules_one_active_unique');
        schemaRefuses(fn () => RecordingModeRule::factory()->create(['speciality_id' => null, 'booking_kind' => 'instant']), 'recording_mode_rules_one_active_unique');
        schemaAccepts(function () use ($speciality): void {
            RecordingModeRule::factory()->create(['speciality_id' => $speciality->id, 'booking_kind' => 'instant']);
            RecordingModeRule::factory()->create(['speciality_id' => $speciality->id, 'is_active' => false]);
        });
    });
});

describe('recordings', function (): void {
    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => Recording::factory()->create($values), $constraint);
    })->with([
        'mode' => [['mode' => 'off'], 'recordings_mode_check'],
        'status' => [['status' => 'lost'], 'recordings_status_check'],
        'deleted without the time' => [['status' => 'deleted'], 'recordings_deleted_check'],
        'a deletion time while ready' => [['status' => 'ready', 'deleted_at' => CarbonImmutable::now()], 'recordings_deleted_check'],
        'video retention on audio only' => [['mode' => 'audio_only', 'video_retention_until' => CarbonImmutable::now()->addYear()], 'recordings_video_retention_check'],
    ]);

    it('allows one recording per consult', function (): void {
        $recording = Recording::factory()->create();

        schemaRefuses(fn () => Recording::factory()->create(['consult_id' => $recording->consult_id]), 'recordings_consult_id_unique');
    });
});

describe('recording_tracks', function (): void {
    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => RecordingTrack::factory()->create($values), $constraint);
    })->with([
        'kind' => [['kind' => 'screen'], 'recording_tracks_kind_check'],
        'status' => [['status' => 'paused'], 'recording_tracks_status_check'],
        'negative size' => [['size_bytes' => -1], 'recording_tracks_size_bytes_check'],
        'negative duration' => [['duration_ms' => -1], 'recording_tracks_duration_ms_check'],
    ]);

    it("keeps egress ids unique and the participant inside the track's session", function (): void {
        $track = RecordingTrack::factory()->create();
        $otherSession = CallSession::factory()->create();

        schemaRefuses(fn () => RecordingTrack::factory()->create(['egress_id' => $track->egress_id]), 'recording_tracks_egress_id_unique');
        schemaRefuses(fn () => RecordingTrack::factory()->create([
            'recording_id' => $track->recording_id, 'call_participant_id' => $track->call_participant_id, 'call_session_id' => $otherSession->id,
        ]), 'recording_tracks_participant_session_foreign');
    });

    it('goes with its recording (CASCADE)', function (): void {
        $track = RecordingTrack::factory()->create();

        Recording::query()->whereKey($track->recording_id)->delete();

        expect(RecordingTrack::query()->whereKey($track->id)->exists())->toBeFalse();
    });
});

describe('recording_access_logs', function (): void {
    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => RecordingAccessLog::factory()->create($values), $constraint);
    })->with([
        'purpose' => [['purpose' => 'curiosity'], 'recording_access_logs_purpose_check'],
        'staff view without a reason' => [['purpose' => 'medical_lead', 'reason' => null], 'recording_access_logs_reason_check'],
        'staff view with a short reason' => [['purpose' => 'medical_lead', 'reason' => 'checking'], 'recording_access_logs_reason_check'],
        'basis_type' => [['basis_type' => 'hunch', 'basis_id' => callsMissingId()], 'recording_access_logs_basis_type_check'],
        'basis id without its type' => [['basis_id' => callsMissingId()], 'recording_access_logs_basis_pair_check'],
        'complaint view without a basis' => [['purpose' => 'complaint', 'reason' => 'Complaint about rudeness'], 'recording_access_logs_basis_check'],
        'ended before it started' => [['ended_at' => CarbonImmutable::now()->subHour()], 'recording_access_logs_ended_check'],
    ]);

    it('accepts a staff view with a reason and a basis, and keeps no FK (the log outlives the recording)', function (): void {
        schemaAccepts(fn () => RecordingAccessLog::factory()->create([
            'recording_id' => callsMissingId(), 'user_id' => callsMissingId(), 'role' => 'QA',
            'purpose' => 'quality_review', 'reason' => 'Monthly quality sample', 'basis_type' => 'quality_sample', 'basis_id' => callsMissingId(),
        ]));
    });

    it('is append-only except ended_at, written once', function (): void {
        $log = RecordingAccessLog::factory()->create();
        $row = fn () => DB::table('recording_access_logs')->where('id', $log->id);

        schemaRefuses(fn () => $row()->update(['purpose' => 'medical_lead', 'reason' => 'A long enough reason']), 'append-only table recording_access_logs');
        schemaRefuses(fn () => $row()->update(['ended_at' => CarbonImmutable::now()->addSeconds(5), 'role' => 'admin']), 'append-only table recording_access_logs');
        // The query builder writes whole seconds, so the end time is set a little ahead of the start.
        schemaAccepts(fn () => $row()->update(['ended_at' => CarbonImmutable::now()->addSeconds(5)]));
        schemaRefuses(fn () => $row()->update(['ended_at' => CarbonImmutable::now()->addMinute()]), 'append-only table recording_access_logs');
        schemaRefuses(fn () => $row()->update(['ended_at' => null]), 'append-only table recording_access_logs');
        schemaRefuses(fn () => $row()->delete(), 'append-only table recording_access_logs');
        schemaRefuses(fn () => DB::statement('TRUNCATE recording_access_logs'), 'append-only table recording_access_logs');
    });
});

describe('recording_replays', function (): void {
    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => RecordingReplay::factory()->create($values), $constraint);
    })->with([
        'purpose' => [['purpose' => 'fun'], 'recording_replays_purpose_check'],
        'status' => [['status' => 'paused'], 'recording_replays_status_check'],
        'ready without its copy' => [['status' => 'ready'], 'recording_replays_ready_check'],
    ]);

    it('accepts a ready copy with its prefix', function (): void {
        schemaAccepts(fn () => RecordingReplay::factory()->create(['status' => 'ready', 'hls_prefix' => 'replays/abc/']));
    });
});

describe('verifier round 1 (WP-04): consult status machine', function (): void {
    it('never moves a started consult back, so its doctor cannot be swapped by a round trip (MEDIUM 2)', function (string $back): void {
        $consult = callsInstantConsult(Doctor::factory()->create(), 'in_progress');

        schemaRefuses(fn () => $consult->refresh()->update(['status' => $back]), "consult {$consult->id} may not move from in_progress to {$back}");
    })->with(['waiting', 'pending_payment']);

    it('refuses the reported three-step bypass as a whole (MEDIUM 2)', function (): void {
        $consult = callsInstantConsult(Doctor::factory()->create(), 'in_progress');
        $other = Doctor::factory()->create();

        schemaRefuses(function () use ($consult, $other): void {
            Consult::query()->whereKey($consult->id)->update(['status' => 'waiting']);
            Booking::query()->whereKey($consult->booking_id)->update(['doctor_id' => $other->id]);
            Consult::query()->whereKey($consult->id)->update(['status' => 'in_progress']);
        }, 'may not move from in_progress to waiting');
    });

    it('keeps closed and cancelled final', function (string $from): void {
        $consult = Consult::factory()->create(['status' => $from === 'closed' ? 'cancelled' : $from]);
        if ($from === 'closed') {
            $consult = callsInstantConsult(Doctor::factory()->create(), 'in_progress');
            $consult->refresh()->update(['status' => 'ended', 'ended_at' => now()]);
            $consult->refresh()->update(['status' => 'closed', 'close_kind' => 'no_prescription', 'closed_at' => now(), 'checklist_done_at' => now(), 'closed_by' => User::factory()->create()->id, 'close_reason_enc' => 'Advice was enough.']);
        }

        schemaRefuses(fn () => $consult->refresh()->update(['status' => 'waiting']), "may not move from {$from} to waiting");
    })->with(['closed', 'cancelled']);

    it('walks the allowed path: waiting, in_progress, interrupted, in_progress, ended, closed', function (): void {
        $consult = callsInstantConsult(Doctor::factory()->create(), 'in_progress');

        schemaAccepts(function () use ($consult): void {
            $consult->refresh()->update(['status' => 'interrupted']);
            $consult->refresh()->update(['status' => 'in_progress']);
            $consult->refresh()->update(['status' => 'ended', 'ended_at' => now()]);
            $consult->refresh()->update(['status' => 'closed', 'close_kind' => 'signed', 'closed_at' => now(), 'checklist_done_at' => now(), 'closed_by' => User::factory()->create()->id]);
        });
    });

    it('never changes or clears started_at once set', function (): void {
        $consult = callsInstantConsult(Doctor::factory()->create(), 'in_progress');

        schemaRefuses(fn () => $consult->refresh()->update(['started_at' => null]), 'started_at never changes once set');
    });
});
