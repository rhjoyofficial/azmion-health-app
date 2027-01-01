<?php

declare(strict_types=1);

namespace App\Modules\Calls\DataRights;

use App\Core\DataRights\HealthRecord\HealthRecordEnding;
use App\Core\DataRights\HealthRecord\HealthRecordPart;
use Illuminate\Support\Facades\Crypt;

/** What was written beside a call and what the doctor said about its end. The consult stays: money and consents point at it. */
final readonly class CallRecord implements HealthRecordPart
{
    private const string OF_CONSULTS = 'consult_id IN (SELECT id FROM consults WHERE person_id = ?)';

    /** Words of the doctor or the office that a consult holds itself. */
    private const string WORDS = 'words_gone_at IS NULL AND num_nonnulls(close_reason_enc, service_outcome_note) > 0';

    public function order(): int
    {
        return 50;
    }

    public function rows(): array
    {
        return [
            'call_messages words JOIN consults talk ON talk.id = words.consult_id WHERE talk.person_id = persons.id',
            'consults talk WHERE talk.person_id = persons.id AND '.self::WORDS,
        ];
    }

    public function end(HealthRecordEnding $ending): void
    {
        $person = $ending->personId;
        $ending->delete('call_messages', self::OF_CONSULTS);
        // The numbers of the family who were asked in, whether they came or not.
        $ending->delete('call_invites', self::OF_CONSULTS);
        $ending->empty('quality_reviews', 'comments_enc = NULL', 'comments_enc IS NOT NULL AND '.self::OF_CONSULTS, [$person]);
        $ending->empty('consults', 'words_gone_at = ?, close_reason_enc = CASE WHEN close_reason_enc IS NULL THEN NULL ELSE ? END,
            service_outcome_note = CASE WHEN service_outcome_note IS NULL THEN NULL ELSE ? END', 'person_id = ? AND '.self::WORDS,
            [$ending->at->format('Y-m-d H:i:s.uP'), Crypt::encryptString(HealthRecordEnding::ERASED), HealthRecordEnding::ERASED, $person]);
    }
}
