<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\Partitions;
use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Time\DhakaTime;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Models\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * The journeys of WP-11 that cross its groups (plan-WP-11, Proof): every step is a page that is opened or a button that is
 * pressed, through the real address with the real role. A row is written directly only for what WP-11 does not build itself:
 * the hold of a patient (WP-12), and the state a journey starts from.
 */
final class JourneyFixtures
{
    /** Noon in Dhaka on Friday 15 January 2027, with the real words of every notice. */
    public static function boot(): TestClock
    {
        return SwapFixtures::boot();
    }

    /** Another moment, as a Dhaka wall clock time. On the server a job makes the months of the logs ahead of time. */
    public static function at(string $wallClock): void
    {
        test()->clock->set(DhakaTime::fromDhaka($wallClock));
        SmallAccount::aside(fn () => app(Partitions::class)->ensureAll());
    }

    /** A scheduled job, run once. */
    public static function night(object $job): void
    {
        app()->call([$job, 'handle']);
    }

    /**
     * A doctor who works here, with every document accepted, the onboarding text agreed to and 500 taka for video and audio.
     *
     * @param  list<string>  $duty  DUT, SUP
     */
    public static function doctor(string $name, array $duty = [], string $validUntil = '2030-12-31'): Doctor
    {
        $doctor = ReviewFixtures::doctor($validUntil, ['full_name' => $name, 'title' => 'Dr.', 'contact_phone' => '+8801700999888']);
        self::price(CalendarFixtures::primary($doctor->id));
        foreach ($duty as $code) {
            UserRole::factory()->code($code)->create(['user_id' => $doctor->user_id]);
        }

        return $doctor;
    }

    public static function price(string $specialityId, int $taka = 500): void
    {
        foreach (['video', 'audio'] as $mode) {
            FeeFixtures::price($specialityId, $taka, values: ['mode' => $mode]);
        }
    }

    public static function asDoctor(Doctor $doctor): User
    {
        return ApplyFixtures::signIn(User::query()->findOrFail($doctor->user_id));
    }

    /** On the admin side, with the PIN given again a moment ago. */
    public static function asStaff(User $staff): void
    {
        AccessFixtures::signIn($staff);
    }

    /** @return array<string, mixed> the own props of a page, checked against its type */
    public static function open(string $url, string $component): array
    {
        return ApplyFixtures::props($url, $component);
    }

    /**
     * A button of a page that works.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    public static function press(string $method, ?string $url, array $data = [], array $headers = []): void
    {
        expect($url)->not->toBeNull("no button for {$method}");
        $answer = ApplyFixtures::send($method, (string) $url, $data, $headers);
        expect([$answer->getStatusCode(), $answer->getStatusCode() === 303 ? ApplyFixtures::errors() : mb_substr((string) $answer->baseResponse->getContent(), 0, 400)])
            ->toBe([303, []], "{$method} {$url}");
    }

    /**
     * A second click, or a button of an old page: refused with this code.
     *
     * @param  array<string, mixed>  $data
     */
    public static function refused(string $code, string $method, string $url, array $data = [], int $status = 409): void
    {
        $answer = test()->json($method, $url, $data);
        expect([$answer->getStatusCode(), $answer->json('code')])->toBe([$status, $code], "{$method} {$url}");
    }

    /** The same block on every day of the week. @return list<array<string, mixed>> */
    public static function everyDay(string $start, string $end): array
    {
        return array_map(fn (int $day): array => ScheduleFixtures::block($day, $start, $end), range(1, 7));
    }

    /** The doctor saves these hours on the own page. @param  list<array<string, mixed>>  $blocks */
    public static function savePlan(Doctor $doctor, array $blocks, string $from = '2027-01-15'): void
    {
        self::asDoctor($doctor);
        $page = self::open('/console/schedule', 'console/schedule/index');
        self::press('PUT', $page['actions']['save'], ['effective_from' => $from, 'blocks' => $blocks, 'version' => $page['plan']['version']]);
    }

    /** @return array<string, mixed>|null the card of the public list; null when the doctor is not in it */
    public static function card(Doctor $doctor): ?array
    {
        $listed = collect(test()->getJson('/api/v1/doctors?limit='.PublicDoctorDirectory::MAX_LIMIT)->assertOk()->json('data'))->firstWhere('id', $doctor->id);
        // The list and the page of one doctor say the same.
        test()->getJson("/api/v1/doctors/{$doctor->id}")->assertStatus($listed === null ? 404 : 200);

        return $listed;
    }

    /** The first free time the public sees, as a Dhaka wall clock time. */
    public static function nextFree(Doctor $doctor): ?string
    {
        $at = self::card($doctor)['next_free_at'] ?? null;

        return $at === null ? null : DhakaTime::toDhaka(CarbonImmutable::parse($at))->format('Y-m-d H:i');
    }

    /** @return array<string, int> mode => taka of a booked consult, as the public page of the doctor shows them */
    public static function publicFees(Doctor $doctor): array
    {
        $fees = collect(test()->getJson("/api/v1/doctors/{$doctor->id}")->assertOk()->json('data.fees'));

        return $fees->where('kind', 'scheduled')->pluck('fee_taka', 'mode')->all();
    }

    /** @return list<string> the notices of this person, oldest first */
    public static function told(User|Doctor $who): array
    {
        return ReviewFixtures::notices($who instanceof Doctor ? $who->user_id : $who->id);
    }

    /** The whole audit log as one text, to look for what must not stand in it. */
    public static function auditText(): string
    {
        $plain = fn (mixed $value): mixed => is_resource($value) ? bin2hex((string) stream_get_contents($value)) : $value;

        return json_encode(DB::table('audit_logs')->get()->map(fn (object $row): array => array_map($plain, (array) $row))->all(),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** No audit row holds one of these; each is looked for in a log that is not empty. */
    public static function keepsPrivate(string ...$secrets): void
    {
        $log = self::auditText();
        expect($log)->not->toBe('[]');
        foreach ($secrets as $secret) {
            expect(str_contains($log, $secret))->toBeFalse("the audit log holds \"{$secret}\"");
        }
    }

    /** One row of an open tab of the review desk. @return array<string, mixed>|null */
    public static function waiting(string $tab, string $list, string $name): ?array
    {
        $rows = self::open('/admin/doctor-applications'.($tab === '' ? '' : "?tab={$tab}"), 'admin/doctor-applications/index')[$list]['data'];

        return collect($rows)->firstWhere($list === 'applications' ? 'name' : 'doctorName', $name);
    }
}
