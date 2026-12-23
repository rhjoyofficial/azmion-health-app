<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Http\ETag;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorConsentRecord;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorSpeciality;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Support\DoctorProblem;
use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Applications for the review tests of WP-11 group B: complete ones, which only a decision separates from an approval, so a
 * test takes one thing away and sees that thing refused. A class and no Pest helpers: several files use it.
 */
final class ReviewFixtures
{
    /** What a general practitioner must send, in the order of the admin's list. */
    public const array DOCUMENTS = ['bmdc_registration', 'degree_certificate', 'nid', 'background'];

    /**
     * A complete application of a general practitioner: every document waits, the consent is given.
     *
     * @param  array<string, mixed>  $values
     */
    public static function application(string $status = 'applied', array $values = [], bool $consent = true): Doctor
    {
        $doctor = self::create(['status' => $status, 'user_id' => FactorsFixtures::user([], kind: 'doctor')->id, ...$values]);
        self::primary($doctor);
        foreach (self::DOCUMENTS as $type) {
            self::paper($doctor, $type);
        }
        if ($consent) {
            DoctorConsentRecord::factory()->create(['doctor_id' => $doctor->id]);
        }

        return $doctor->refresh();
    }

    /**
     * A doctor who works here: approved and bookable, with every document accepted and the role DOC.
     *
     * @param  array<string, mixed>  $values
     */
    public static function doctor(string $validUntil = '2030-12-31', array $values = []): Doctor
    {
        $doctor = self::create(['user_id' => FactorsFixtures::user(['DOC'], kind: 'doctor')->id, ...$values]);
        self::primary($doctor);
        foreach (self::DOCUMENTS as $type) {
            self::paper($doctor, $type, 'verified', $type === 'bmdc_registration' ? ['expires_on' => $validUntil] : []);
        }
        DoctorConsentRecord::factory()->create(['doctor_id' => $doctor->id]);
        if ($doctor->status === 'approved' && ! $doctor->is_hidden) {
            DB::table('doctors')->where('id', $doctor->id)->update(['is_bookable' => true]);
        }

        return $doctor->refresh();
    }

    /**
     * A number without SAMPLE- belongs to a real doctor (doctors_sample_bmdc_check), and a real doctor can only start as a
     * draft. So the row starts as a sample and gets its real number afterwards.
     *
     * @param  array<string, mixed>  $values
     */
    private static function create(array $values): Doctor
    {
        $number = $values['bmdc_number'] ?? null;
        $isReal = $number !== null && ! str_starts_with((string) $number, 'SAMPLE-');
        if ($isReal) {
            unset($values['bmdc_number'], $values['is_sample']);
        }
        $doctor = Doctor::factory()->create(['is_bookable' => false, ...$values]);
        if ($isReal) {
            DB::table('doctors')->where('id', $doctor->id)->update(['bmdc_number' => $number, 'is_sample' => false]);
        }

        return $doctor->refresh();
    }

    public static function primary(Doctor $doctor, bool $isGp = true): Speciality
    {
        $speciality = Speciality::factory()->create(['is_gp' => $isGp]);
        DoctorSpeciality::factory()->create(['doctor_id' => $doctor->id, 'speciality_id' => $speciality->id, 'is_primary' => true]);

        return $speciality;
    }

    /**
     * A registration shows the number the doctor claims, as an honest one does.
     *
     * @param  array<string, mixed>  $values
     */
    public static function paper(Doctor $doctor, string $type, string $status = 'pending', array $values = []): DoctorCredential
    {
        $isRegistration = $type === 'bmdc_registration';

        return DoctorCredential::factory()->create([
            'doctor_id' => $doctor->id, 'type' => $type, 'status' => $status,
            'number' => $isRegistration ? $doctor->bmdc_number : null,
            'issued_on' => $isRegistration ? '2020-01-01' : null,
            'expires_on' => $isRegistration ? '2030-12-31' : null,
            ...$values,
        ]);
    }

    /** @return list<string> the key of every item, as the page sends the ticks back */
    public static function ticks(): array
    {
        $items = app(SettingsService::class)->fresh('doctors.approval_checklist');

        return array_map(fn (string $text): string => substr(hash('sha256', $text), 0, 16), array_values((array) $items));
    }

    /**
     * Every waiting document accepted, as the page sends it; the dates are the ones the doctor gave.
     *
     * @param  array<string, array<string, string|null>>  $changes  type => fields of the choice
     * @return array<string, array<string, string|null>> credential id => choice
     */
    public static function choices(Doctor $doctor, array $changes = []): array
    {
        $choices = [];
        foreach (DoctorCredential::query()->where('doctor_id', $doctor->id)->where('status', 'pending')->orderBy('id')->get() as $paper) {
            $choices[$paper->id] = [
                'decision' => 'verified', 'issued_on' => $paper->issued_on?->format('Y-m-d'), 'expires_on' => $paper->expires_on?->format('Y-m-d'),
                ...($changes[$paper->type] ?? []),
            ];
        }

        return $choices;
    }

    public static function version(string $table, string $id): string
    {
        return ETag::of($table, $id) ?? throw new RuntimeException("no {$table} row {$id}");
    }

    public static function setting(string $key, mixed $value): void
    {
        app(SettingsService::class)->asSystem()->set($key, $value, SettingScope::global(), 'test');
    }

    /** A template with no placeholder for each key, so a notice leaves its row; the seeded ones stay as they are. */
    public static function templates(string ...$keys): void
    {
        foreach ($keys as $key) {
            foreach (['bn', 'en'] as $locale) {
                DB::table('notification_templates')->insertOrIgnore([
                    'key' => $key, 'channel' => 'in_app', 'locale' => $locale, 'version' => 1, 'status' => 'published',
                    'title' => $key, 'body' => $key, 'edited_by' => NotificationTemplate::SEEDED_BY,
                ]);
            }
        }
    }

    /** @return list<string> the notices of this login, oldest first */
    public static function notices(string $userId): array
    {
        return array_values(DB::table('notifications')->where('user_id', $userId)->orderBy('id')->pluck('template_key')->all());
    }

    /** What the Action refused with: `[code, status]`; fails when it did not refuse. */
    public static function refusal(Closure $work): array
    {
        try {
            $work();
        } catch (DoctorProblem $e) {
            return [$e->problem, $e->status];
        }
        throw new RuntimeException('nothing was refused');
    }
}
