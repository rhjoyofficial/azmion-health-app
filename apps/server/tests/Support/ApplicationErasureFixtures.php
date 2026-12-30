<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\DataRights\ErasureRun;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Doctors\Actions\Review\EraseDoctorApplication;
use App\Modules\Doctors\Enums\ErasureOutcome;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorConsentRecord;
use App\Modules\Doctors\Models\DoctorQualification;
use App\Modules\Doctors\Support\DoctorPhotoFiles;
use Database\Factories\Payments\DoctorFeeOfferFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * An application with something in every table an erasure touches (plan-WP-11 decision 58). A class, not Pest helper
 * functions (CLAUDE.md trap).
 */
final class ApplicationErasureFixtures
{
    public const string NAME = 'Farida Yasmin Chowdhury';

    public const string KEPT = 'staff.doctor_application_not_erased';

    public const string FILES_LEFT = 'accounts.erased_files_left';

    /** The clock of the tests: noon in Dhaka on 15 January 2027. */
    public const string NOW = '2027-01-15 06:00:00';

    /**
     * @param  array<string, mixed>  $values
     * @param  string  $rejectedAt  when the newest rejection was written; only for the status rejected
     */
    public static function application(string $status = 'rejected', array $values = [], string $rejectedAt = '2026-07-01 06:00:00+00'): Doctor
    {
        $doctor = ApplyFixtures::applicant($status, ['full_name' => self::NAME, 'contact_phone' => '+8801700000123', 'bio_en' => 'I treat children.', ...$values]);
        if ($status === 'rejected') {
            ApplyFixtures::reviewed($doctor, 'reject', $rejectedAt, 'The registration could not be found');
        }

        return $doctor;
    }

    /**
     * The same with rows and files everywhere, and a login that is used.
     *
     * `pages`: the files of the one document, in the order of its pages. The files of the photo have random ids, so the order of `files`
     * says nothing.
     *
     * @return array{doctor: Doctor, files: list<StoredFile>, pages: list<string>, records: array<string, list<string>>} records: table => the ids that go
     */
    public static function everywhere(string $status = 'rejected'): array
    {
        $doctor = self::application($status, ['title' => 'Prof.', 'bio_bn' => 'শিশু দেখি।', 'pending_bio_en' => 'New words.', 'payout_account_enc' => '0123456789']);
        $user = $doctor->user;
        $speciality = ApplyFixtures::speciality($doctor);
        $degree = DoctorQualification::factory()->create(['doctor_id' => $doctor->id]);
        $nid = ApplyFixtures::stored($doctor, ObjectPath::doctorCredential($doctor->id), 'an NID picture', 'image/jpeg');
        $back = ApplyFixtures::stored($doctor, ObjectPath::doctorCredential($doctor->id), 'its back side', 'image/jpeg');
        $paper = ApplyFixtures::paper($doctor, 'nid', values: ['file_id' => $nid->id]);
        $second = (string) Str::uuid7();
        DB::table('doctor_credential_files')->insert(['id' => $second, 'credential_id' => $paper->id, 'file_id' => $back->id, 'sort' => 2]);
        $photo = app(DoctorPhotoFiles::class)->store($doctor->id, ApplyFixtures::picture(), $user->id);
        DB::table('doctors')->where('id', $doctor->id)->update(['photo_file_id' => $photo->id]);
        $offer = DoctorFeeOfferFactory::new()->create(['doctor_id' => $doctor->id, 'speciality_id' => $speciality->id, 'made_by' => $user->id, 'made_by_side' => 'doctor']);
        DB::table('doctor_calendars')->insertOrIgnore(['doctor_id' => $doctor->id]);
        DoctorConsentRecord::factory()->create(['doctor_id' => $doctor->id, 'given_by_user_id' => $user->id]);
        FactorsFixtures::device($user, current: false);
        $notice = (string) Str::uuid7();
        DB::table('notifications')->insert(['id' => $notice, 'user_id' => $user->id, 'template_key' => 'doctor.application_received',
            'template_version' => 1, 'channels' => '{in_app}', 'title' => 'Sent', 'body_enc' => 'x', 'data' => '{}', 'created_at' => self::NOW]);

        return [
            'doctor' => $doctor->refresh(),
            'files' => array_values(StoredFile::query()->where('uploaded_by', $user->id)->orderBy('id')->get()->all()),
            'pages' => [$nid->id, $back->id],
            'records' => [
                'doctor_calendars' => [$doctor->id],
                'doctor_credential_files' => [(string) $paper->pages()->where('sort', 1)->value('id'), $second],
                'doctor_credentials' => [$paper->id],
                'doctor_fee_offers' => [$offer->id],
                'doctor_qualifications' => [$degree->id],
                // The link has no id of its own: the log names the speciality.
                'doctor_specialities' => [$speciality->id],
                'notifications' => [$notice],
            ],
        ];
    }

    public static function run(string $trigger = 'data_rights', string $rule = 'doctors.application.withdrawn', string $value = 'own request'): ErasureRun
    {
        return new ErasureRun($trigger, $rule, $value, (string) Str::uuid7());
    }

    /** The Action, with a rule that always says yes. */
    public static function erase(Doctor $doctor, ?ErasureRun $run = null): ErasureOutcome
    {
        $run ??= self::run();

        return app(EraseDoctorApplication::class)->handle($doctor->id, fn (): ErasureRun => $run);
    }

    /** @return list<object> the log rows of one run, by table and record */
    public static function log(ErasureRun $run): array
    {
        return DB::table('deletion_logs')->where('job_run_id', $run->jobRunId)->orderBy('data_type')->orderBy('record_id')->get()->all();
    }

    public static function setting(string $key, mixed $value): void
    {
        app(SettingsService::class)->asSystem()->set($key, $value, SettingScope::global(), 'A test needs this value');
    }

    public static function isErased(Doctor $doctor): bool
    {
        return DB::table('doctors')->where('id', $doctor->id)->whereNotNull('erased_at')->exists();
    }

    /** @return string every value of the row, for a search */
    public static function rowText(string $table, string $id): string
    {
        $row = (array) DB::table($table)->where('id', $id)->first();

        return json_encode(array_map(fn (mixed $value): mixed => is_resource($value) ? bin2hex((string) stream_get_contents($value)) : $value, $row), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** A patient login that uses the same number as this doctor login. */
    public static function patientWithTheNumberOf(User $doctorLogin): User
    {
        [$patient] = PeopleFixtures::patient();
        DB::table('users')->where('id', $patient->id)->update(['phone_enc' => DB::table('users')->where('id', $doctorLogin->id)->value('phone_enc')]);
        DB::update('UPDATE users SET phone_hash = (SELECT d.phone_hash FROM users d WHERE d.id = ?) WHERE id = ?', [$doctorLogin->id, $patient->id]);

        return $patient->refresh();
    }
}
