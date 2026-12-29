<?php

declare(strict_types=1);

namespace Tests\Feature\Core\Notify;

use App\Core\Notify\Models\NotificationTemplate;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Shared helpers for the notification feature tests (not a test file itself).
 */
final class NotifyFixtures
{
    public const string KEY = 'booking.confirmed';

    /** Settings the Notifier reads (lang.digits). */
    public static function seedSettings(): void
    {
        (new SettingDefinitionSeeder)->run();
    }

    /** One template version; published unless said otherwise. Returns its id. */
    public static function template(
        string $channel,
        string $locale,
        string $body,
        ?string $title = null,
        string $key = self::KEY,
        int $version = 1,
        string $status = 'published',
    ): string {
        $id = (string) DB::selectOne('SELECT uuidv7() AS id')->id;
        DB::table('notification_templates')->insert([
            'id' => $id,
            'key' => $key,
            'channel' => $channel,
            'locale' => $locale,
            'version' => $version,
            'title' => $title,
            'body' => $body,
            'status' => $status,
            'edited_by' => NotificationTemplate::SEEDED_BY,
        ]);

        return $id;
    }

    /** The booking templates of the tests: in_app in both languages, push and email in English, SMS in Bangla. */
    public static function bookingTemplates(): void
    {
        self::template('in_app', 'en', 'Your consult with {{doctor_name}} is confirmed for {{starts}}. Serial {{serial}}.', 'Booking confirmed', version: 3);
        self::template('in_app', 'bn', '{{doctor_name}} এর সাথে আপনার পরামর্শ {{starts}} সময়ে নিশ্চিত। সিরিয়াল {{serial}}।', 'বুকিং নিশ্চিত', version: 2);
        self::template('push', 'en', 'Booking confirmed for {{starts}}.', 'Booking confirmed');
        self::template('email', 'en', "Dear patient,\nyour consult with {{doctor_name}} is confirmed for {{starts}}.", 'Your booking is confirmed');
        self::template('sms', 'bn', 'বুকিং নিশ্চিত: {{starts}}');
    }

    /** The person of this login: what is about a booking goes to the side of a person. Not a sample one, whom no service may text. */
    public static function personOf(User $user): string
    {
        return Person::factory()->create(['user_id' => $user->id, 'is_sample' => false])->id;
    }

    /** @return array{doctor_name: string, starts: string, serial: int} */
    public static function bookingValues(): array
    {
        return ['doctor_name' => 'Dr. Rahman', 'starts' => '15/01/2027 12:00', 'serial' => 12];
    }
}
