<?php

declare(strict_types=1);

namespace App\Modules\Vault\DataRights;

use App\Core\DataRights\HealthRecord\HealthRecordEnding;
use App\Core\DataRights\HealthRecord\HealthRecordPart;
use Illuminate\Support\Facades\DB;

/** Papers, uploads, values, alerts and the timeline. */
final readonly class VaultRecord implements HealthRecordPart
{
    private const string ALERTS = 'observation_id IN (SELECT id FROM observations WHERE person_id = ?)';

    public function order(): int
    {
        return 20;
    }

    public function rows(): array
    {
        return [
            'vault_items papers WHERE papers.person_id = persons.id',
            'upload_sessions uploads WHERE uploads.person_id = persons.id',
            'observations value WHERE value.person_id = persons.id',
            'timeline_entries entries WHERE entries.person_id = persons.id',
        ];
    }

    public function end(HealthRecordEnding $ending): void
    {
        $person = $ending->personId;
        // The values that joined an alert point at it, and the alert points at its first value.
        DB::update('UPDATE observations SET folded_into_alert_id = NULL WHERE person_id = ? AND folded_into_alert_id IS NOT NULL', [$person]);
        $ending->delete('critical_alerts', self::ALERTS);
        $ending->delete('observations', 'person_id = ?');
        $ending->delete('vault_item_pages', 'vault_item_id IN (SELECT id FROM vault_items WHERE person_id = ?) OR upload_session_id IN (SELECT id FROM upload_sessions WHERE person_id = ?)',
            [$person, $person], ['file_id']);
        $ending->delete('upload_sessions', 'person_id = ?', files: ['original_file_id', 'reduced_file_id']);
        $ending->delete('vault_items', 'person_id = ?', files: ['file_id', 'original_file_id']);
        $ending->delete('timeline_entries', 'person_id = ?');
        // Found by their owner too, so a page that never got its row does not stay.
        $ending->filesGo(DB::table('files')->where('owner_person_id', $person)->where('bucket', 'vault')->whereNull('deleted_at')->pluck('id')->all());
    }
}
