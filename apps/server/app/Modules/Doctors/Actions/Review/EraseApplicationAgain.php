<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\DataRights\AgainOutcome;
use App\Core\DataRights\ErasesAgain;
use App\Core\DataRights\ErasureRun;
use App\Models\User;
use App\Modules\Doctors\Actions\Application\WithdrawApplication;
use App\Modules\Doctors\Enums\ErasureOutcome;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\ApplicationFiles;
use App\Modules\Doctors\Support\ErasureDay;
use Illuminate\Support\Facades\DB;

/** An application that was erased after the copy (plan-WP-25 decision 14): it was due then, so its day is not asked again. The legal hold is. */
final readonly class EraseApplicationAgain implements ErasesAgain
{
    /** Of the login: what EraseDoctorApplication and TombstoneLogin take. */
    private const array OF_THE_LOGIN = ['notifications', 'scheduled_notifications', 'idempotency_keys', 'auth_tickets', 'device_sessions', 'message_logs'];

    public function __construct(private EraseDoctorApplication $erase) {}

    public function type(): string
    {
        return 'doctors';
    }

    public function rules(): array
    {
        return [WithdrawApplication::RULE, ErasureDay::DRAFT_RULE, ErasureDay::REJECTED_RULE, ErasureDay::OVERRIDE_RULE];
    }

    /** One night buries many applications in one run, so its lines do not say whose each was; the rows in the copy do. */
    public function hangsOn(string $recordId): array
    {
        $doctor = Doctor::query()->findOrFail($recordId);
        $ids = static fn (string $table, string $column, string $value, string $id = 'id'): array => array_values(DB::table($table)->where($column, $value)->pluck($id)->map(strval(...))->all());

        return [
            'users' => [$doctor->user_id],
            'files' => ApplicationFiles::of($doctor->id),
            'doctor_credentials' => $papers = $ids('doctor_credentials', 'doctor_id', $doctor->id),
            'doctor_credential_files' => array_values(DB::table('doctor_credential_files')->whereIn('credential_id', $papers)->pluck('id')->map(strval(...))->all()),
            'doctor_qualifications' => $ids('doctor_qualifications', 'doctor_id', $doctor->id),
            'doctor_fee_offers' => $ids('doctor_fee_offers', 'doctor_id', $doctor->id),
            // These two have no id of their own: the log names the speciality, and the doctor.
            'doctor_specialities' => $ids('doctor_specialities', 'doctor_id', $doctor->id, 'speciality_id'),
            'doctor_calendars' => [$doctor->id],
            ...array_map(static fn (string $table): array => $ids($table, 'user_id', $doctor->user_id), array_combine(self::OF_THE_LOGIN, self::OF_THE_LOGIN)),
        ];
    }

    /**
     * Whatever its review status in the copy: the list outside says that it was erased. Whoever applied anew after that did it with a new login and a new
     * record, because nobody applies with a buried one, so nothing of theirs is lost.
     */
    public function eraseAgain(string $recordId, ErasureRun $run, ?User $confirmedBy): AgainOutcome
    {
        return $this->erase->again($recordId, $run) === ErasureOutcome::Kept ? AgainOutcome::held() : AgainOutcome::buried();
    }
}
