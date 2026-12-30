<?php

declare(strict_types=1);

namespace App\Modules\Calls\DataRights;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * `calls.consults` (plan-WP-16): the consults of a person, who was in the call and what was written beside it, in the copy of their data
 * (CallCopy) and at a deletion.
 *
 * A deletion keeps them, sealed as they are: they are part of the health record, which has its own years. What goes now is the number of
 * everybody who was invited into these calls: nobody needs it once the calls are over. And the person's own number goes out of every
 * invitation that others sent to it, so this runs before the login loses its number (EraseAccount).
 */
final class CallSection implements PersonDataSection
{
    public const string KEY = 'calls.consults';

    /**
     * Tables without a person of their own that hang on a consult or on one of its rooms (CallTablesCoveredTest asks the database). They
     * stay with the consult for its years and go with it. None of them holds a name or a number; the only free words are the note of the
     * doctor about how a call ended.
     */
    public const array STAYS_WITH_THE_CONSULT = [
        'call_sessions' => 'the rooms of the consult: when they were open, how the call ended and what the doctor said about that',
        'call_rings' => 'when the patient was rung',
        'call_drops' => 'when a side was lost',
        'call_quality_stats' => 'the numbers of the line, a minute each',
        'call_look_gaps' => 'when nobody could see who was there',
        'consult_checklist_items' => 'which points the doctor ticked',
        'recordings' => 'the recording of the consult: named in the copy, kept for its own years (DeleteOldRecordingsJob)',
        'recording_tracks' => 'the sealed pieces of the recording, which go with it',
        'recording_replays' => 'copies for watching, a day old at most',
        'recording_replay_files' => 'the films of such a copy',
    ];

    private const string RECORD = 'part of the health record, retention.health_records.years_after_last_activity, plan-WP-12 decision 48';

    /** What stands where words had to be: the column may not be empty. */
    public const string ERASED = '(erased)';

    private const string RECORDING = 'evidence of the consult, retention.recordings.years, plan-WP-16 decision 29';

    public function __construct(private readonly CallCopy $copy) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['consults', 'call_invites', 'call_messages', 'call_participants', 'recording_access_logs', 'recording_requests', 'quality_reviews'];
    }

    public function export(string $personId, ExportBundle $bundle): void
    {
        $this->copy->write(self::KEY, $personId, $bundle);
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        // Without a number a row must name who came (call_invites_whom_check): an invitation nobody took is only a number, so it goes.
        // Both as values and not as a join, so each finds its rows by its own index.
        $own = 'consult_id = ANY (ARRAY(SELECT id FROM consults WHERE person_id = ?))';
        $toThem = 'phone_hash = (SELECT u.phone_hash FROM users u WHERE u.id = ?)';
        $gone = ErasureLog::delete($ctx, 'call_invites', "DELETE FROM call_invites WHERE ({$own} OR {$toThem}) AND invited_user_id IS NULL RETURNING id", [$personId, $ctx->userId]);
        $numbers = ErasureLog::anonymise($ctx, 'call_invites', "UPDATE call_invites SET phone_hash = NULL, phone_last3 = NULL
            WHERE phone_hash IS NOT NULL AND invited_user_id IS NOT NULL AND ({$own} OR {$toThem} OR invited_user_id = ?) RETURNING id", [$personId, $ctx->userId, $ctx->userId]);

        $wishes = $this->forgetWishes($personId, $ctx);
        $remarks = ErasureLog::anonymise($ctx, 'quality_reviews', "UPDATE quality_reviews SET comments_enc = NULL WHERE {$own} AND comments_enc IS NOT NULL RETURNING id", [$personId]);

        return (new ErasureReport)
            ->deleted('call_invites', $gone)
            ->anonymised('call_invites', $numbers, ['phone_hash', 'phone_last3'])
            ->kept('consults', DB::table('consults')->where('person_id', $personId)->count(), self::RECORD)
            ->kept('call_messages', self::ofConsults('call_messages', $personId)->count(), self::RECORD)
            ->kept('call_participants', DB::table('call_participants')->whereIn('call_session_id', self::ofConsults('call_sessions', $personId)->select('id'))->count(), self::RECORD)
            ->kept('recordings', self::ofConsults('recordings', $personId)->whereNull('deleted_at')->count(), self::RECORDING)
            ->kept('recording_access_logs', DB::table('recording_access_logs')->where('user_id', $ctx->userId)->count(), self::RECORDING)
            ->anonymised('recording_requests', $wishes, ['reason_enc', 'decision_reason'])
            ->kept('recording_requests', DB::table('recording_requests')->whereIn('recording_id', self::ofConsults('recordings', $personId)->select('id'))->count(), self::RECORDING)
            ->anonymised('quality_reviews', $remarks, ['comments_enc'])
            ->kept('quality_reviews', self::ofConsults('quality_reviews', $personId)->count(), self::RECORD);
    }

    /** The words of the requests about these consults, whoever wrote them, and those this person wrote about the consult of somebody else. */
    private function forgetWishes(string $personId, ErasureContext $ctx): int
    {
        return ErasureLog::anonymise($ctx, 'recording_requests', <<<'SQL'
            UPDATE recording_requests SET reason_enc = ?, decision_reason = CASE WHEN decision_reason IS NULL THEN NULL ELSE ? END
            WHERE requested_by = ? OR recording_id = ANY (ARRAY(SELECT r.id FROM recordings r JOIN consults c ON c.id = r.consult_id WHERE c.person_id = ?)) RETURNING id
            SQL, [Crypt::encryptString(self::ERASED), self::ERASED, $ctx->userId, $personId]);
    }

    private static function ofConsults(string $table, string $personId): Builder
    {
        return DB::table($table)->whereIn('consult_id', DB::table('consults')->select('id')->where('person_id', $personId));
    }
}
