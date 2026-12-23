<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Ids\SystemActor;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Enums\ExceptionKind;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\DB;

/**
 * What the tests of the weekly schedule share (plan-WP-11 group D): the login of a CalendarFixtures doctor, the shapes the
 * Actions take, and the state a refused or previewed change must leave alone.
 */
final class ScheduleFixtures
{
    /** The doctor's own login, with the role the approval gives. */
    public static function login(string $doctorId): User
    {
        $user = User::query()->findOrFail(DB::table('doctors')->where('id', $doctorId)->value('user_id'));
        UserRole::factory()->code('DOC')->create(['user_id' => $user->id]);

        return $user;
    }

    /** Signs the login in on the console. */
    public static function onConsole(User $user): void
    {
        test()->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::Console));
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array{weekday: int, start: string, end: string, slot_minutes: int, modes: list<string>, speciality_id: string|null}
     */
    public static function block(int $weekday, string $start, string $end, int $minutes = 30, array $values = []): array
    {
        return ['weekday' => $weekday, 'start' => $start, 'end' => $end, 'slot_minutes' => $minutes, 'modes' => ['video', 'audio'], 'speciality_id' => null, ...$values];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed> what AddScheduleException takes; the times are Dhaka wall clock
     */
    public static function exception(ExceptionKind $kind, string $from, string $to, array $values = []): array
    {
        $isExtra = $kind === ExceptionKind::ExtraHours;

        return [
            'kind' => $kind, 'starts_at' => DhakaTime::fromDhaka($from), 'ends_at' => DhakaTime::fromDhaka($to), 'note' => null,
            'slot_minutes' => $isExtra ? 30 : null, 'modes' => $isExtra ? ['video', 'audio'] : null, 'speciality_id' => null, ...$values,
        ];
    }

    public static function version(string $doctorId): int
    {
        return (int) DB::table('doctor_calendars')->where('doctor_id', $doctorId)->value('version');
    }

    /** Everything of the doctor's calendar that a refused save or a preview must not change. */
    public static function rows(string $doctorId): array
    {
        $rows = fn (string $table): array => DB::table($table)->where('doctor_id', $doctorId)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();

        return [
            'version' => self::version($doctorId), 'templates' => $rows('schedule_templates'), 'exceptions' => $rows('schedule_exceptions'), 'slots' => $rows('slots'),
            'audit' => DB::table('audit_logs')->count(), 'notices' => DB::table('notifications')->count(),
        ];
    }

    /** @return list<array{0: int, 1: string, 2: string, 3: string, 4: string|null}> weekday, start, end, valid from, valid to */
    public static function plan(string $doctorId): array
    {
        return DB::table('schedule_templates')->where('doctor_id', $doctorId)->orderBy('valid_from')->orderBy('weekday')->orderBy('start_time')->get()
            ->map(fn (object $row): array => [$row->weekday, substr($row->start_time, 0, 5), substr($row->end_time, 0, 5), $row->valid_from, $row->valid_to])->all();
    }

    /** The words of the notice, unless the seeder has them already. */
    public static function notice(string $key): void
    {
        foreach (['bn', 'en'] as $locale) {
            DB::table('notification_templates')->insertOrIgnore([
                'key' => $key, 'channel' => 'in_app', 'locale' => $locale, 'title' => 'Schedule', 'body' => 'Changed by staff', 'version' => 1,
                'status' => 'published', 'edited_by' => SystemActor::ID, 'created_at' => DB::raw('now()'), 'updated_at' => DB::raw('now()'),
            ]);
        }
    }

    public static function noticeCount(string $doctorId, string $key): int
    {
        return DB::table('notifications')->where('user_id', DB::table('doctors')->where('id', $doctorId)->value('user_id'))->where('template_key', $key)->count();
    }

    /** A slot as the reconcile would have left it, also in the past: 30 minutes long. */
    public static function slot(string $doctorId, string $from, string $status = 'open', ?string $blockId = null): string
    {
        $at = CalendarFixtures::at($from);

        return (string) DB::table('slots')->insertGetId([
            'doctor_id' => $doctorId, 'speciality_id' => CalendarFixtures::primary($doctorId), 'starts_at' => $at,
            'ends_at' => DB::raw("timestamptz '{$at}' + interval '30 minutes'"), 'modes' => '{video,audio}', 'status' => $status,
            'release_to' => $status === 'void' ? 'void' : 'open', 'generated_from_template_id' => $blockId,
        ]);
    }
}
