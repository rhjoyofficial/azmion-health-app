<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DateFormat;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Support\DoctorNotices;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Tells one doctor once that a document ends soon, and once that it has ended (plan-WP-11 decision 17). `warned_at` is the
 * mark of both: a mark made before the last day was over was the first notice. The mark is taken by one UPDATE, so two runs
 * of the job never tell twice. Nobody is asked for what is already there: a renewal that waits, or a newer document.
 */
final class WarnCredentials
{
    private const string DUE = <<<'SQL'
        UPDATE doctor_credentials c SET warned_at = :now::timestamptz
          FROM doctors d
         WHERE d.id = c.doctor_id AND d.id = :doctor::uuid AND d.status IN ('approved','suspended')
           AND c.status = 'verified' AND c.warned_at IS NULL AND c.expires_on >= :today::date AND c.expires_on <= :until::date
           AND NOT EXISTS (SELECT 1 FROM doctor_credentials r WHERE r.replaces_id = c.id AND r.status = 'pending')
        RETURNING c.id, c.type, c.expires_on
        SQL;

    private const string EXPIRED = <<<'SQL'
        UPDATE doctor_credentials c SET warned_at = :now::timestamptz
          FROM doctors d
         WHERE d.id = c.doctor_id AND d.id = :doctor::uuid AND d.status IN ('approved','suspended')
           AND c.status = 'expired'
           AND (c.warned_at IS NULL OR c.warned_at < (c.expires_on + 1)::timestamp AT TIME ZONE 'Asia/Dhaka')
           AND NOT EXISTS (SELECT 1 FROM doctor_credentials n WHERE n.doctor_id = c.doctor_id AND n.type = c.type AND n.status IN ('pending','verified') AND n.id <> c.id)
        RETURNING c.id, c.type, c.expires_on
        SQL;

    public function __construct(private readonly Clock $clock, private readonly SettingsService $settings) {}

    /** @return array{due: int, expired: int} */
    public function handle(string $doctorId): array
    {
        return DB::transaction(function () use ($doctorId): array {
            $now = $this->clock->now();
            $today = DhakaTime::date($now);
            $bindings = ['now' => $now->format('Y-m-d H:i:s.uP'), 'doctor' => $doctorId];
            $expired = DB::select(self::EXPIRED, $bindings);
            $due = DB::select(self::DUE, [...$bindings, 'today' => $today,
                'until' => CarbonImmutable::parse($today, 'UTC')->addDays($this->settings->int('doctors.credential_warn_days'))->format('Y-m-d')]);
            $userId = $expired === [] && $due === [] ? null : (string) DB::table('doctors')->where('id', $doctorId)->value('user_id');
            foreach (['doctor.credential_expired' => $expired, 'doctor.credential_due' => $due] as $key => $rows) {
                foreach ($rows as $row) {
                    DoctorNotices::sendAfterCommit((string) $userId, $key, ['date' => DateFormat::date(CarbonImmutable::parse($row->expires_on, 'Asia/Dhaka'))]);
                }
            }

            return ['due' => count($due), 'expired' => count($expired)];
        }, 3);
    }
}
