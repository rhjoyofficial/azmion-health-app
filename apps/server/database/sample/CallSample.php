<?php

declare(strict_types=1);

namespace Database\Sample;

use App\Core\Sample\SampleTally;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Calls\Actions\Numbers\SumUpNumbers;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Models\CallMessage;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallQualityStat;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The calls behind the sample consults that are over (plan-WP-16, decision 42): who was in them, two lines written beside them and the
 * numbers of the line, so that the pages of the office have something to show. A call that runs cannot be a sample: it needs two browsers.
 *
 * It also opens the door of the video call, `calls.enabled`, on this practice machine, when nobody has set it yet.
 *
 * It is the last part, so a reset takes it first: a line beside a call can hold a paper of the record (VaultSample), and the call itself
 * hangs on the consult (BookingSample). A reset takes every call of a sample PERSON, also those made on the pages since.
 */
final class CallSample extends SamplePart
{
    private const string SWITCH = 'calls.enabled';

    /** Minute of the call => [kilobits a second, lost of 1000, delay in ms, quality]; the others are the first one. */
    private const array MINUTES = [0 => [820, 2, 60, 'excellent'], 5 => [310, 34, 190, 'poor'], 6 => [560, 12, 110, 'good']];

    protected function write(SampleTally $tally): void
    {
        $this->openTheDoor($tally);
        $consults = Consult::query()->whereNotNull('ended_at')->whereIn('person_id', DB::table('persons')->select('id')->where('is_sample', true))
            ->whereNotExists(fn (Builder $call) => $call->selectRaw('1')->from('call_sessions')->whereColumn('call_sessions.consult_id', 'consults.id'))
            ->orderBy('id')->get();
        foreach ($consults as $consult) {
            $this->call($tally, $consult);
        }
    }

    private function openTheDoor(SampleTally $tally): void
    {
        if (DB::table('settings')->where('key', self::SWITCH)->doesntExist()) {
            app(SettingsService::class)->asSystem()->set(self::SWITCH, true, SettingScope::global(), 'The sample data of a practice machine opens the video call.');
            $tally->add('settings', 1);
        }
    }

    private function call(SampleTally $tally, Consult $consult): void
    {
        $from = $consult->started_at;
        $to = $consult->ended_at;
        $patient = DB::table('bookings')->where('id', $consult->booking_id)->value('booked_by_user_id');
        $doctor = DB::table('doctors')->where('id', $consult->doctor_id)->value('user_id');
        if ($from === null || $to === null || ! is_string($patient) || ! is_string($doctor)) {
            return;
        }
        $session = CallSession::query()->create([
            'consult_id' => $consult->id, 'attempt_no' => 1, 'livekit_room' => 'sample-'.Str::uuid7()->toString(), 'opened_by_role' => CallRole::Doctor->value,
            'started_at' => $from, 'gate_opened_at' => $from, 'gate_reason' => 'practice', 'last_seen_at' => $to, 'ended_at' => $to, 'closed_at' => $to,
            'end_reason' => 'normal', 'together_seconds' => (int) $from->diffInSeconds($to), 'created_at' => $from, 'updated_at' => $to,
        ]);
        $own = DB::table('persons')->where('id', $consult->person_id)->value('user_id') === $patient;
        $places = [];
        foreach ([[$doctor, CallRole::Doctor], [$patient, $own ? CallRole::Patient : CallRole::Guardian]] as [$userId, $role]) {
            $places[] = CallParticipant::query()->create([
                'call_session_id' => $session->id, 'user_id' => $userId, 'role' => $role->value, 'livekit_identity' => 'sample-'.Str::uuid7()->toString(),
                'token_at' => $from, 'joined_at' => $from, 'left_at' => $to, 'seen_at' => $to, 'removed_at' => $to, 'removed_reason' => 'call_over',
                'video_seconds' => (int) $from->diffInSeconds($to), 'created_at' => $from, 'updated_at' => $to,
            ])->id;
        }
        $minutes = 0;
        for ($minute = $from->startOfMinute(); $minute->lessThan($to); $minute = $minute->addMinute(), $minutes++) {
            [$kbps, $lost, $delay, $quality] = self::MINUTES[$minutes] ?? self::MINUTES[0];
            foreach ($places as $place) {
                CallQualityStat::query()->create([
                    'minute' => $minute, 'call_participant_id' => $place, 'consult_id' => $consult->id, 'bitrate_kbps' => $kbps,
                    'packet_loss_pm' => $lost, 'rtt_ms' => $delay, 'quality' => $quality, 'video_on' => $quality !== 'poor',
                ]);
            }
        }
        foreach ([[$patient, 2, 'নমুনা বার্তা: আমার কথা শোনা যাচ্ছে?'], [$doctor, 3, 'নমুনা বার্তা: জি, পরিষ্কার শুনতে পাচ্ছি।']] as [$sender, $after, $text]) {
            CallMessage::query()->create(['consult_id' => $consult->id, 'sender_user_id' => $sender, 'body_enc' => $text, 'sent_at' => $from->addMinutes($after)]);
        }
        app(SumUpNumbers::class)->handle($consult->id);
        foreach (['call_sessions' => 1, 'call_participants' => 2, 'call_quality_stats' => 2 * $minutes, 'call_messages' => 2] as $table => $count) {
            $tally->add($table, $count);
        }
    }

    protected function remove(SampleTally $tally): void
    {
        $consults = array_values(DB::table('consults')->whereIn('person_id', DB::table('persons')->select('id')->where('is_sample', true))->pluck('id')->map(strval(...))->all());
        $ofConsults = fn (Builder $q): Builder => $q->whereIn('consult_id', $consults);
        $ofSessions = fn (Builder $q): Builder => $q->whereIn('call_session_id', $ofConsults(DB::table('call_sessions'))->select('id'));

        $this->delete($tally, 'call_messages', $ofConsults);
        $this->delete($tally, 'call_quality_stats', $ofConsults);
        $this->delete($tally, 'call_invites', $ofConsults);
        foreach (['call_rings', 'call_look_gaps', 'call_drops', 'call_participants'] as $table) {
            $this->delete($tally, $table, $ofSessions);
        }
        $this->delete($tally, 'call_sessions', $ofConsults);
        // The door stays as it is: somebody may have opened or shut it by hand since.
    }
}
