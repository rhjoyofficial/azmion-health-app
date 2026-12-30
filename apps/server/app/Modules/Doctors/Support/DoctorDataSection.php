<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\UserDataSection;
use App\Core\Time\Clock;
use App\Modules\Doctors\Actions\Review\EraseDoctorApplication;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Enums\ErasureOutcome;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Payments\Contracts\PayoutAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * `doctors.profile` (plan-WP-11 decision 19): what a doctor login's own data is, and how it is erased. A doctor has no
 * person, so this is a user section: the runs of WP-08 never call it, the retention sweep of WP-25 will.
 *
 * It erases by what the doctor is: an application that never became a doctor goes whole (EraseDoctorApplication); of a
 * doctor who left the working data goes (LeftDoctorData). Who signed the prescriptions stays for
 * `retention.doctors.years_after_leave`; removing that after the years is the sweep's own step.
 */
final class DoctorDataSection implements UserDataSection
{
    public const string KEY = 'doctors.profile';

    public function __construct(
        private readonly EraseDoctorApplication $application,
        private readonly LeftDoctorData $left,
        private readonly Clock $clock,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['doctors', 'doctor_consent_records', 'duty_shift_swap_requests'];
    }

    public function exportForUser(string $userId): array
    {
        $doctor = Doctor::query()->where('user_id', $userId)->first();
        if ($doctor === null) {
            return [];
        }

        return [
            'profile' => [
                'name' => $doctor->full_name, 'title' => $doctor->title, 'bmdc_number' => $doctor->bmdc_number, 'sex' => $doctor->sex,
                'languages' => $doctor->languages, 'bio_bn' => $doctor->bio_bn, 'bio_en' => $doctor->bio_en,
                'waiting_bio_bn' => $doctor->pending_bio_bn, 'waiting_bio_en' => $doctor->pending_bio_en,
                'contact_phone' => $doctor->contact_phone, 'payout_account' => PayoutAccount::read($doctor->payout_account_enc)?->facts() ?? $doctor->payout_account_enc,
                'photo_file_id' => $doctor->photo_file_id, 'waiting_photo_file_id' => $doctor->pending_photo_file_id,
                'status' => $doctor->status, 'submitted_at' => CarbonImmutable::make($doctor->submitted_at)?->toIso8601ZuluString(),
            ],
            'degrees' => $this->rows('SELECT degree, institute, year FROM doctor_qualifications WHERE doctor_id = ? ORDER BY sort, id', $doctor->id),
            'specialities' => $this->rows('SELECT s.name_bn, s.name_en, d.is_primary FROM doctor_specialities d JOIN specialities s ON s.id = d.speciality_id
                WHERE d.doctor_id = ? ORDER BY d.is_primary DESC, s.name_en', $doctor->id),
            'documents' => $this->documents($doctor->id),
            'decisions' => $this->decisions($doctor),
            'consents' => $this->rows('SELECT t.version, t.locale, c.recorded_at AS at FROM doctor_consent_records c JOIN consent_documents t ON t.id = c.consent_document_id
                WHERE c.doctor_id = ? ORDER BY c.recorded_at, c.id', $doctor->id),
            'weekly_plan' => $this->rows('SELECT weekday, start_time, end_time, slot_minutes, valid_from, valid_to FROM schedule_templates WHERE doctor_id = ? ORDER BY weekday, start_time', $doctor->id),
            'days_off' => $this->rows('SELECT kind, starts_at, ends_at, note FROM schedule_exceptions WHERE doctor_id = ? ORDER BY starts_at, id', $doctor->id),
            'shifts' => $this->rows('SELECT s.kind, s.starts_at, s.ends_at, s.status, m.role, m.checked_in_at, m.checked_out_at FROM duty_shift_members m
                JOIN duty_shifts s ON s.id = m.duty_shift_id WHERE m.doctor_id = ? ORDER BY s.starts_at, m.id', $doctor->id),
            'fee_offers' => $this->rows('SELECT s.name_en AS speciality, o.mode, o.made_by_side, o.fee_taka, o.applies_from, o.note, o.status, o.answer_reason, o.created_at
                FROM doctor_fee_offers o JOIN specialities s ON s.id = o.speciality_id WHERE o.doctor_id = ? ORDER BY o.created_at, o.id', $doctor->id),
            'swap_requests' => $this->rows('SELECT kind, status, note, decided_reason AS answer, created_at, decided_at FROM duty_shift_swap_requests
                WHERE requested_by = ? ORDER BY created_at, id', $userId),
        ];
    }

    public function eraseForUser(string $userId, ErasureRun $run): void
    {
        $doctor = Doctor::query()->where('user_id', $userId)->first();
        if ($doctor === null) {
            return;
        }
        $outcome = $doctor->status === DoctorStatus::Left->value
            ? $this->left->handle($doctor->id, $run)
            : $this->application->handle($doctor->id, fn (): ErasureRun => $run);
        if ($outcome === ErasureOutcome::Kept) {
            throw new RuntimeException("doctor {$doctor->id} cannot be erased yet");
        }
    }

    /** @return list<array<string, mixed>> each document with its facts, and its files by id, kind and size for whoever packs them */
    private function documents(string $doctorId): array
    {
        $files = [];
        foreach (DB::select('SELECT p.credential_id, f.id, f.mime, f.size_bytes, f.created_at FROM doctor_credential_files p
            JOIN doctor_credentials c ON c.id = p.credential_id JOIN files f ON f.id = p.file_id
            WHERE c.doctor_id = ? AND f.deleted_at IS NULL ORDER BY p.sort', [$doctorId]) as $file) {
            $files[(string) data_get($file, 'credential_id')][] = self::plain(array_diff_key((array) $file, ['credential_id' => true]));
        }
        // The note of a document that was not refused is for colleagues (CredentialChoice): the form of the reviewer says so.
        $documents = $this->rows('SELECT id, type, number, issued_on, expires_on, status,
            CASE WHEN status = \'rejected\' THEN check_note END AS check_note, created_at FROM doctor_credentials
            WHERE doctor_id = ? ORDER BY created_at, id', $doctorId);

        return array_map(fn (array $document): array => [...$document, 'files' => $files[(string) $document['id']] ?? []], $documents);
    }

    /** @return list<array<string, mixed>> without who decided, and without a round that still runs: a first yes of two would show here (decision 21) */
    private function decisions(Doctor $doctor): array
    {
        $isRunning = in_array($doctor->status, [DoctorStatus::Applied->value, DoctorStatus::UnderReview->value], true);
        $until = ($isRunning ? CarbonImmutable::make($doctor->submitted_at) : null) ?? $this->clock->now();

        return $this->rows('SELECT decision, reason, decided_at AS at FROM doctor_approval_reviews WHERE doctor_id = ? AND decided_at <= ? ORDER BY decided_at, id',
            $doctor->id, $until->format('Y-m-d H:i:s.uP'));
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql, string ...$values): array
    {
        return array_values(array_map(fn (object $row): array => self::plain((array) $row), DB::select($sql, array_values($values))));
    }

    /**
     * Every instant in one form: the columns that end in `at`.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function plain(array $row): array
    {
        foreach ($row as $name => $value) {
            if (is_string($value) && ($name === 'at' || str_ends_with($name, '_at'))) {
                $row[$name] = CarbonImmutable::parse($value)->utc()->toIso8601ZuluString();
            }
        }

        return $row;
    }
}
