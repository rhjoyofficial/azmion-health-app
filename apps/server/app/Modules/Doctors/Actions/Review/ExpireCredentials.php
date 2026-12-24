<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Enums\CredentialStatus;
use App\Modules\Doctors\Models\DoctorCredential;
use Illuminate\Support\Facades\DB;

/**
 * The accepted documents of one doctor whose last day is over (plan-WP-11 decision 17). When the registration is among
 * them, the doctor loses the right to work in the same transaction, unless a newer one stands. A renewal that a reviewer
 * accepts at the same moment and this meet on the `doctors` row: whoever comes second reads what the first one wrote.
 */
final class ExpireCredentials
{
    public function __construct(
        private readonly Clock $clock,
        private readonly TakeWorkAway $takeAway,
        private readonly AuditLogger $audit,
    ) {}

    /** @return int how many ended */
    public function handle(string $doctorId): int
    {
        return DB::transaction(function () use ($doctorId): int {
            $doctor = DB::selectOne('UPDATE doctors SET updated_at = updated_at WHERE id = ?::uuid AND erased_at IS NULL RETURNING is_bookable', [$doctorId]);
            if ($doctor === null) {
                return 0;
            }
            $ended = DoctorCredential::query()->where('doctor_id', $doctorId)->where('status', CredentialStatus::Verified->value)
                ->where('expires_on', '<', DhakaTime::date($this->clock->now()))->orderBy('id')->get();
            foreach ($ended as $credential) {
                $credential->update(['status' => CredentialStatus::Expired->value]);
                $this->audit->audit('doctor_credential.expired', $credential, ['status' => CredentialStatus::Verified->value], ['status' => CredentialStatus::Expired->value]);
            }
            // The copy on the row is NULL now when no registration stands any more; the trigger wrote it.
            if ($ended->isNotEmpty() && DB::table('doctors')->where('id', $doctorId)->value('credentials_valid_until') === null) {
                $this->takeAway->handle($doctorId, 'expired', (bool) $doctor->is_bookable);
            }

            return $ended->count();
        }, 3);
    }
}
