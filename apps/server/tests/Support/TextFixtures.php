<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Http\ETag;
use App\Core\Notify\Models\NotificationTemplate;
use App\Models\User;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/** What the tests of the message texts share (plan-WP-15 decision 19): one text with its versions, and the page as Inertia sends it. */
final class TextFixtures
{
    public const string KEY = 'booking.confirmed';

    public static function boot(): void
    {
        AccessFixtures::boot();
        test()->seed(NotificationTemplateSeeder::class);
    }

    public static function editor(): User
    {
        $user = AccessFixtures::staff(['CE'], 'Rima Writer');
        AccessFixtures::signIn($user, stepUp: false);

        return $user;
    }

    public static function admin(bool $stepUp = true): User
    {
        $user = AccessFixtures::staff(['ADM'], 'Anis Admin');
        AccessFixtures::signIn($user, $stepUp);

        return $user;
    }

    public static function live(string $key = self::KEY, string $channel = 'sms', string $locale = 'en'): NotificationTemplate
    {
        return NotificationTemplate::query()->where(['key' => $key, 'channel' => $channel, 'locale' => $locale, 'status' => 'published'])->sole();
    }

    /** The number of the page as it stands now, as the page would carry it. */
    public static function shown(NotificationTemplate $text): string
    {
        $rows = DB::table('notification_templates')->where(['key' => $text->key, 'channel' => $text->channel->value, 'locale' => $text->locale])
            ->where('status', '<>', 'retired')->pluck('id')->all();

        return ETag::ofSet("message_text:{$text->key}:{$text->channel->value}:{$text->locale}", array_map(fn (mixed $id): string => (string) ETag::of('notification_templates', (string) $id), $rows));
    }

    /** @return list<string> "number status" of every version, oldest first */
    public static function versions(NotificationTemplate $text): array
    {
        return DB::table('notification_templates')->where(['key' => $text->key, 'channel' => $text->channel->value, 'locale' => $text->locale])
            ->orderBy('version')->get()->map(fn (object $one): string => "{$one->version} {$one->status}")->all();
    }

    /**
     * A write of the page: from the page, with a new key for the one press.
     *
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    public static function post(NotificationTemplate $text, string $rest, array $data, ?string $key = null): TestResponse
    {
        $url = "/admin/message-texts/{$text->id}";
        $response = test()->withHeaders([...SettingsFixtures::inertia(url($url)), 'Idempotency-Key' => $key ?? (string) Str::uuid()])->post($url.$rest, $data);
        test()->flushHeaders();

        return $response;
    }

    /** @param  array<string, mixed>  $change */
    public static function save(NotificationTemplate $text, string $body, array $change = []): TestResponse
    {
        return self::post($text, '', ['title' => $text->title, 'body' => $body, 'version' => self::shown($text), ...$change]);
    }

    /** @param  array<string, mixed>  $change */
    public static function publish(NotificationTemplate $text, array $change = []): TestResponse
    {
        return self::post($text, '/publish', ['version' => self::shown($text), ...$change]);
    }

    /** @return array<string, mixed> the own props of a page, checked against its type */
    public static function page(string $url, string $component, string $type, string $file): array
    {
        $response = test()->withHeaders(SettingsFixtures::inertia())->get($url);
        test()->flushHeaders();
        $response->assertOk();
        expect($response->json('component'))->toBe($component);
        $contract = new PagesContract([$file, 'kit/data/list-query.ts']);
        $own = array_filter((array) $response->json('props'), fn (string $key): bool => $contract->declares($type, $key), ARRAY_FILTER_USE_KEY);
        expect($contract->mismatches($type, $own))->toBe([]);

        return $own;
    }

    /** Without the ids and the marks of our own key: by chance they hold any three or four digits a test looks for. */
    public static function withoutIds(string $text): string
    {
        return (string) preg_replace('/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}|hmac-sha256:[0-9a-f]{64}/', '', $text);
    }

    /** What an audit line says, without its hash (bytes). */
    public static function line(object $line): string
    {
        return json_encode(array_filter((array) $line, is_scalar(...)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string, mixed> */
    public static function show(NotificationTemplate $text): array
    {
        return self::page("/admin/message-texts/{$text->id}", 'admin/message-texts/show', 'MessageTextPage', 'pages/admin/message-texts/types.ts');
    }

    /** @return array<string, mixed> */
    public static function index(string $query = ''): array
    {
        return self::page('/admin/message-texts'.$query, 'admin/message-texts/index', 'MessageTextsPage', 'pages/admin/message-texts/types.ts');
    }
}
