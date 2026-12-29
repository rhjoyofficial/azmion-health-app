<?php

declare(strict_types=1);

namespace Database\Sample;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Ids\SystemActor;
use App\Core\Sample\SampleData;
use App\Core\Sample\SampleMode;
use App\Core\Sample\SampleTally;
use App\Core\Time\Clock;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Jobs\ReconcileDoctorSlotsJob;
use App\Modules\Doctors\Models\DutyShiftMember;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Shared base of the WP-05 sample parts (plan-WP-05 decisions 25 to 27).
 *
 * - Production guard, layer (d): seed() and reset() check sample mode again (the runner checked it once).
 * - Repeatable: ensure() inserts a row only when no row with its natural key exists, so a second seed adds nothing
 *   and never rewrites an immutable row (tier terms, earn rules). Ids are left to uuidv7().
 * - A reset removes only what the part seeded: rows with is_sample = true, or rows with its fixed keys.
 */
abstract class SamplePart implements SampleData
{
    protected const int PICTURE_WIDTH = 640;

    protected const int PICTURE_HEIGHT = 420;

    public function __construct(
        protected readonly SampleMode $mode,
        protected readonly Clock $clock,
    ) {}

    final public function seed(SampleTally $tally): void
    {
        $this->mode->assertOn('Seeding sample data ('.class_basename(static::class).')');
        $this->write($tally);
    }

    final public function reset(SampleTally $tally): void
    {
        $this->mode->assertOn('Removing sample data ('.class_basename(static::class).')');
        $this->remove($tally);
    }

    abstract protected function write(SampleTally $tally): void;

    abstract protected function remove(SampleTally $tally): void;

    /**
     * The id of the row with this natural key, inserted with $values when missing.
     *
     * @param  array<string, mixed>  $key
     * @param  array<string, mixed>  $values
     */
    protected function ensure(SampleTally $tally, string $table, array $key, array $values = []): string
    {
        $id = DB::table($table)->where($key)->value('id');
        if (is_string($id)) {
            return $id;
        }

        $id = DB::table($table)->insertGetId([...$key, ...$values]);
        $tally->add($table, 1);

        return (string) $id;
    }

    /**
     * Insert a row of a table without an id column (composite keys) when missing.
     *
     * @param  array<string, mixed>  $key
     * @param  array<string, mixed>  $values
     */
    protected function ensureKeyed(SampleTally $tally, string $table, array $key, array $values = []): void
    {
        if (! DB::table($table)->where($key)->exists()) {
            DB::table($table)->insert([...$key, ...$values]);
            $tally->add($table, 1);
        }
    }

    /**
     * Has one of these doctors a time in these hours that somebody booked or is about to pay for? Such a time comes before a
     * duty shift, and the database refuses the shift: a seed on a later day leaves that shift out.
     *
     * @param  list<string>  $doctorIds
     */
    protected function hasTakenTime(array $doctorIds, CarbonImmutable $from, CarbonImmutable $to): bool
    {
        return DB::table('slots')->whereIn('doctor_id', $doctorIds)->whereIn('status', ['held', 'booked'])
            ->where('starts_at', '<', $to)->where('ends_at', '>', $from)->exists();
    }

    /** @param  Closure(Builder): Builder  $where */
    protected function delete(SampleTally $tally, string $table, Closure $where): void
    {
        $removed = $where(DB::table($table))->delete();
        if ($removed > 0) {
            $tally->add($table, $removed);
        }
    }

    /**
     * An approved, bookable sample doctor with a verified BMDC credential expiring $credentialDays after $today.
     *
     * The order is the database's (plan-WP-11 decision 24): the doctor starts not bookable, the verified registration
     * gives the end date through its trigger, and only then can the doctor be made bookable. A doctor an earlier seed
     * made is left as it is now, bookable or not.
     *
     * @param  list<string>  $specialities  slugs, the first is primary
     */
    protected function doctor(SampleTally $tally, string $userId, string $bmdc, string $name, string $sex, array $specialities, string $today, int $credentialDays): string
    {
        $now = $this->clock->now();
        $isNew = DB::table('doctors')->where('bmdc_number', $bmdc)->doesntExist();
        $doctorId = $this->ensure($tally, 'doctors', ['bmdc_number' => $bmdc], [
            'user_id' => $userId, 'full_name' => Str::after($name, 'Dr. '), 'title' => 'Dr.', 'sex' => $sex, 'languages' => self::textArray(['bn', 'en']),
            'bio_en' => 'Sample doctor for testing.', 'bio_bn' => 'পরীক্ষার জন্য নমুনা ডাক্তার।', 'status' => 'approved', 'is_bookable' => false,
            'approved_at' => $now, 'approved_by' => SystemActor::ID, 'is_sample' => true,
        ]);
        foreach ($specialities as $index => $slug) {
            $specialityId = DB::table('specialities')->where('slug', $slug)->value('id');
            if (! is_string($specialityId)) {
                throw new RuntimeException("Sample doctors need the speciality {$slug}: CatalogueSample must run first.");
            }
            $this->ensureKeyed($tally, 'doctor_specialities', ['doctor_id' => $doctorId, 'speciality_id' => $specialityId], ['is_primary' => $index === 0]);
        }

        $this->ensureKeyed($tally, 'doctor_calendars', ['doctor_id' => $doctorId]);

        if ($isNew) {
            $day = CarbonImmutable::parse($today);
            $this->paper($tally, $doctorId, $userId, 'bmdc_registration', [
                'number' => $bmdc, 'issued_on' => $day->subYears(5)->toDateString(), 'expires_on' => $day->addDays($credentialDays)->toDateString(),
                'status' => 'verified', 'verified_by' => SystemActor::ID, 'verified_at' => $now,
            ]);
            DB::table('doctors')->where('id', $doctorId)->update(['is_bookable' => true]);
        }

        return $doctorId;
    }

    /**
     * A document of a sample doctor with its one page: a picture in the vault, as a real upload keeps it.
     *
     * @param  array<string, mixed>  $values
     */
    protected function paper(SampleTally $tally, string $doctorId, string $userId, string $type, array $values): string
    {
        $file = app(FileStore::class)->storeGenerated(ObjectPath::doctorCredential($doctorId), self::picture($type, (string) ($values['number'] ?? '')), 'image/jpeg', createdBy: $userId);
        $tally->add('files', 1);
        $credentialId = (string) DB::table('doctor_credentials')->insertGetId(['doctor_id' => $doctorId, 'type' => $type, 'file_id' => $file->id, ...$values]);
        $tally->add('doctor_credentials', 1);
        $this->ensure($tally, 'doctor_credential_files', ['credential_id' => $credentialId, 'sort' => 1], ['file_id' => $file->id]);

        return $credentialId;
    }

    /** A small placeholder that says SAMPLE across it, so that nobody takes it for somebody's document. */
    protected static function picture(string $type, string $number): string
    {
        $image = imagecreatetruecolor(self::PICTURE_WIDTH, self::PICTURE_HEIGHT);
        $paper = (int) imagecolorallocate($image, 250, 248, 240);
        $ink = (int) imagecolorallocate($image, 60, 70, 90);
        $mark = (int) imagecolorallocate($image, 200, 60, 60);
        imagefilledrectangle($image, 0, 0, self::PICTURE_WIDTH - 1, self::PICTURE_HEIGHT - 1, $paper);
        imagerectangle($image, 12, 12, self::PICTURE_WIDTH - 13, self::PICTURE_HEIGHT - 13, $ink);
        imagestring($image, 5, 40, 40, strtoupper(str_replace('_', ' ', $type)), $ink);
        imagestring($image, 4, 40, 70, $number === '' ? 'No number' : $number, $ink);
        foreach ([130, 200, 270, 340] as $line => $top) {
            imagestring($image, 5, 40 + 60 * $line, $top, 'SAMPLE   SAMPLE   SAMPLE   SAMPLE', $mark);
        }
        ob_start();
        imagejpeg($image, null, 70);

        return (string) ob_get_clean();
    }

    /**
     * Remove the doctor rows of these sample users and all that hangs on them, children first (plan-WP-11 decision 49).
     * The frozen tables among them (offers, fees, reviews, history, consent, duty events) let a row go only while the
     * reset runs through SampleRunner, which holds their door open.
     *
     * @param  array<array-key, mixed>  $users
     */
    protected function removeDoctors(SampleTally $tally, array $users): void
    {
        $doctors = DB::table('doctors')->whereIn('user_id', $users)->where('is_sample', true)->pluck('id')->all();
        // A shift these logins made and nobody sits in is found by its maker only: it goes too. One with a seat of another
        // doctor stays, and LoginsSample keeps its maker.
        $shifts = DB::table('duty_shift_members')->whereIn('doctor_id', $doctors)->distinct()->pluck('duty_shift_id')
            ->merge(DB::table('duty_shifts')->whereIn('created_by', $users)
                ->whereNotExists(fn (Builder $m) => $m->from('duty_shift_members')->whereColumn('duty_shift_members.duty_shift_id', 'duty_shifts.id'))
                ->pluck('id'))->unique()->values()->all();
        $credentials = DB::table('doctor_credentials')->whereIn('doctor_id', $doctors)->pluck('id')->all();
        $files = self::filesOf($doctors);
        $ofDoctors = fn (Builder $q): Builder => $q->whereIn('doctor_id', $doctors);

        $this->delete($tally, 'duty_shift_swap_requests', fn (Builder $q) => $q->whereIn('duty_shift_id', $shifts)
            ->orWhereIn('to_doctor_id', $doctors)->orWhereIn('replaced_by_doctor_id', $doctors));
        $this->callOffWithoutSupervisor($doctors);
        $this->delete($tally, 'duty_status_events', fn (Builder $q) => $q->whereIn('duty_shift_member_id',
            fn (Builder $m) => $m->from('duty_shift_members')->select('id')->whereIn('doctor_id', $doctors)));
        $this->delete($tally, 'duty_shift_members', $ofDoctors);
        $this->delete($tally, 'duty_shifts', fn (Builder $q) => $q->whereIn('id', $shifts)
            ->whereNotExists(fn (Builder $m) => $m->from('duty_shift_members')->whereColumn('duty_shift_members.duty_shift_id', 'duty_shifts.id')));
        $this->delete($tally, 'doctor_fee_offers', $ofDoctors);
        $this->delete($tally, 'fee_schedules', $ofDoctors);
        $this->delete($tally, 'doctor_credential_files', fn (Builder $q) => $q->whereIn('credential_id', $credentials));
        foreach (['doctor_credentials', 'doctor_approval_reviews', 'doctor_status_history', 'doctor_consent_records', 'slots',
            'schedule_exceptions', 'schedule_templates', 'doctor_calendars', 'doctor_specialities', 'doctor_qualifications'] as $table) {
            $this->delete($tally, $table, $ofDoctors);
        }
        $this->delete($tally, 'doctors', fn (Builder $q) => $q->whereIn('id', $doctors));
        // The object before its row, so that nothing stays in the storage without a name.
        foreach (StoredFile::query()->whereIn('id', $files)->orderBy('id')->get() as $file) {
            app(FileStore::class)->delete($file, 'sample data removed');
        }
        $this->delete($tally, 'files', fn (Builder $q) => $q->whereIn('id', $files));
        $this->delete($tally, 'notifications', fn (Builder $q) => $q->whereIn('user_id', $users));
    }

    /**
     * Every file of these doctors: the documents, the photos, and what lies in their folders without a row that shows it.
     *
     * @param  array<array-key, mixed>  $doctors
     * @return list<string>
     */
    private static function filesOf(array $doctors): array
    {
        $linked = DB::table('doctor_credentials')->whereIn('doctor_id', $doctors)->select('file_id')
            ->union(DB::table('doctor_credential_files as p')->join('doctor_credentials as c', 'c.id', '=', 'p.credential_id')->whereIn('c.doctor_id', $doctors)->select('p.file_id'))
            ->union(DB::table('doctors')->whereIn('id', $doctors)->whereNotNull('photo_file_id')->select('photo_file_id'))
            ->union(DB::table('doctors')->whereIn('id', $doctors)->whereNotNull('pending_photo_file_id')->select('pending_photo_file_id'));
        $inFolders = DB::table('files as f')->whereExists(fn (Builder $d) => $d->selectRaw('1')->from('doctors as d')->whereIn('d.id', $doctors)
            ->whereRaw("(starts_with(f.object_key, 'doctor-credentials/' || d.id || '/') OR starts_with(f.object_key, 'doctors/' || d.id || '/'))"));

        return array_values($linked->pluck('file_id')->merge($inFolders->pluck('f.id'))->map(strval(...))->unique()->all());
    }

    /**
     * A published shift with a doctor of the running service whose supervisor leaves with the sample data is called off: the
     * database refuses a live shift without a supervisor, and the real doctor's seat and duty history may not go.
     *
     * @param  array<array-key, mixed>  $doctors  the sample doctors that are about to go
     */
    private function callOffWithoutSupervisor(array $doctors): void
    {
        $seats = fn (Builder $m): Builder => $m->from('duty_shift_members')->whereColumn('duty_shift_members.duty_shift_id', 'duty_shifts.id');
        $shifts = DB::table('duty_shifts')->whereNotNull('published_at')->whereIn('status', ['planned', 'active'])
            ->whereExists(fn (Builder $m) => $seats($m)->where('role', 'supervisor')->whereIn('doctor_id', $doctors))
            ->whereExists(fn (Builder $m) => $seats($m)->whereNotIn('doctor_id', $doctors))->orderBy('id')->pluck('id')->all();
        $left = DutyShiftMember::query()->whereIn('duty_shift_id', $shifts)->whereNotIn('doctor_id', $doctors)->orderBy('id')->get();
        foreach ($left as $seat) {
            if ($seat->availability !== DutyAvailability::Off->value) {
                $seat->transitionTo(DutyAvailability::Off, 'sample data removed');
            }
        }
        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        DB::table('duty_shifts')->whereIn('id', $shifts)->update([
            'status' => 'cancelled', 'cancelled_at' => $now, 'cancelled_by' => SystemActor::ID, 'cancel_reason' => 'The supervisor was sample data.', 'updated_at' => $now,
        ]);
        // The own hours of the doctors who stay come back on sale.
        ReconcileDoctorSlotsJob::queueFor(array_values($left->pluck('doctor_id')->unique()->all()));
    }

    /**
     * A PostgreSQL text[] literal.
     *
     * @param  list<string>  $values
     */
    protected static function textArray(array $values): string
    {
        return '{'.implode(',', array_map(fn (string $v): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"', $values)).'}';
    }

    /**
     * A PostgreSQL uuid[] literal.
     *
     * @param  list<string>  $ids
     */
    protected static function uuidArray(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }

    /** @return array<string, string> upazila name (English) => area id, from the reference areas (AreaSeeder) */
    protected static function upazilas(): array
    {
        /** @var array<string, string> $ids */
        $ids = DB::table('areas')->where('level', 'upazila')->orderBy('sort')->pluck('id', 'name_en')->all();

        return $ids;
    }
}
