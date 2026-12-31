<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Notify\Models\Notification;
use App\Core\Notify\NotifyChannel;
use App\Models\User;
use App\Modules\Foundation\SignIn\Surface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Rows of the notice centre and the three websites that show them (WP-15a group B). */
final class NoticeFixtures
{
    public const array PREFIX = ['patient_web' => 'app', 'console' => 'console', 'admin' => 'admin'];

    /**
     * One notice as the Notifier writes it, a second after the last one of this test.
     *
     * @param  array{title?: string|null, body?: string, type?: string, id?: string, person?: string|null, at?: string, read?: string|null}  $over
     */
    public static function row(User $to, string $key = 'security.pin_changed', array $over = []): Notification
    {
        $last = DB::table('notifications')->max('created_at');
        $at = isset($over['at']) ? CarbonImmutable::parse($over['at'], 'UTC') : ($last === null ? CarbonImmutable::now()->subHour() : CarbonImmutable::parse((string) $last)->addSecond());

        return Notification::query()->forceCreate([
            'user_id' => $to->id, 'person_id' => $over['person'] ?? null, 'template_key' => $key, 'template_version' => 1,
            'channels' => [NotifyChannel::InApp], 'delivered_channels' => [NotifyChannel::InApp],
            'title' => array_key_exists('title', $over) ? $over['title'] : "Title of {$key}", 'body_enc' => $over['body'] ?? "Text of {$key}",
            'data' => isset($over['type']) ? ['type' => $over['type'], 'id' => $over['id'] ?? (string) Str::uuid7()] : (object) [],
            'read_at' => $over['read'] ?? null, 'created_at' => $at, 'updated_at' => $at,
        ])->refresh();
    }

    /** Many unread rows at once. */
    public static function many(User $to, int $count, string $before = '2027-01-15 05:00:00'): void
    {
        $body = Notification::query()->make(['body_enc' => 'Many'])->getAttributes()['body_enc'];
        DB::statement("INSERT INTO notifications (id, user_id, template_key, template_version, channels, delivered_channels, title, body_enc, data, created_at, updated_at)
            SELECT uuidv7(), ?, 'security.pin_changed', 1, '{in_app}', '{in_app}', 'Many', ?, '{}', t, t
            FROM (SELECT ?::timestamptz - n * interval '1 second' AS t FROM generate_series(1, ?) n) times", [$to->id, $body, $before.'+00', $count]);
    }

    /** Signs in on the website of this login. */
    public static function in(User $user): string
    {
        $surface = match ($user->account_kind) {
            'doctor' => Surface::Console,
            'staff', 'partner' => Surface::Admin,
            default => Surface::PatientWeb,
        };
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();
        test()->actingAs($user)->withSession(FlowsFixtures::webSession($user, $surface));

        return self::PREFIX[$surface->value];
    }

    /** The page of this login. @return array<string, mixed> its props */
    public static function page(User $user, string $query = ''): array
    {
        $prefix = self::in($user);

        return test()->get("/{$prefix}/notices{$query}", SettingsFixtures::inertia())->assertOk()->json('props');
    }

    /** The one notice of this key on the page of this login. @return array<string, mixed> */
    public static function shown(User $user, string $key): array
    {
        return self::only(self::page($user)['list']['data'], $key);
    }

    /** The same notice for the app. @return array<string, mixed> */
    public static function inApp(User $user, string $key): array
    {
        return self::only(self::api($user)->assertOk()->json('data'), $key);
    }

    public static function api(User $user, string $method = 'GET', string $path = '', array $data = []): TestResponse
    {
        $token = FlowsFixtures::bareToken($user, [$user->account_kind === 'doctor' ? 'app:doctor' : 'app:patient']);

        return PeopleFixtures::api($method, '/api/v1/me/notifications'.$path, $data, ['Authorization' => 'Bearer '.$token]);
    }

    /** @param  array<string, mixed>  $data */
    public static function read(User $user, array $data): TestResponse
    {
        $prefix = self::in($user);

        return test()->postJson("/{$prefix}/notices/read", $data);
    }

    public static function readAt(Notification $notice): ?string
    {
        return $notice->refresh()->read_at?->utc()->format('Y-m-d H:i:s');
    }

    /** @param  list<array<string, mixed>>  $rows @return array<string, mixed> */
    private static function only(array $rows, string $key): array
    {
        return collect($rows)->sole(fn (array $row): bool => $row['title'] === "Title of {$key}");
    }
}
