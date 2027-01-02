<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Notify\AskAgain;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Notify\Jobs\LookAfterMessage;
use App\Core\Notify\Jobs\SendMessage;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\NothingToAsk;
use App\Core\Notify\Outbox;
use App\Core\Notify\OutgoingSms;
use App\Core\Notify\Pot;
use App\Core\Notify\Sms\SmsBinding;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/** What the tests of the messages share (plan-WP-15, 15a): the clock at noon in Dhaka, a service that does as it is told, rows. */
final class MessageFixtures
{
    public const string NUMBER = '+8801711000099';

    public static function boot(string $at = '2027-01-15 06:00:00'): TestClock
    {
        test()->seed([SettingDefinitionSeeder::class, NotificationTemplateSeeder::class]);
        SmsBinding::register(app());

        return TestClock::install($at);
    }

    public static function setting(string $key, mixed $value): void
    {
        SmallAccount::aside(fn () => DB::table('setting_definitions')->where('key', $key)->update(['default_value' => json_encode($value)]));
        app(SettingsService::class)->forget([$key]);
    }

    /** @param  array<string, int>  $over */
    public static function parts(array $over): void
    {
        self::setting('sms.daily_parts', $over + ['code_staff' => 300, 'code_known' => 2000, 'code_new' => 700, 'critical' => 200, 'urgent' => 500, 'night_alarm' => 100, 'normal' => 2000]);
    }

    public static function login(string $phone = self::NUMBER): User
    {
        return User::factory()->withPhone($phone)->create()->refresh();
    }

    /** A text for this login, not one of our own keys, so no rule but that of its pot is on it. */
    public static function to(User $user, Pot $pot = Pot::Normal, ?CarbonImmutable $validUntil = null, bool $mustArrive = false, string $key = 'test.message', string $body = 'A message is waiting.'): OutgoingSms
    {
        return OutgoingSms::toLogin($user->id, $key, $body, $pot, about: self::thing(), validUntil: $validUntil, mustArrive: $mustArrive);
    }

    /** What a text of a test is about: something that is always true. A text about nothing at all is not sent. */
    public static function thing(): MessageAbout
    {
        app(AskAgain::class)->about('test_thing', fn (): StillTrue => new NothingToAsk);

        return new MessageAbout('test_thing', (string) Str::uuid7());
    }

    /** The row is written, and the job that would send it is lost. */
    public static function rowOnly(OutgoingSms $sms): string
    {
        return (string) Queue::fakeFor(fn (): ?string => app(Outbox::class)->sms($sms));
    }

    /** Its job, at once. */
    public static function send(string $id): void
    {
        SendMessage::dispatchSync($id);
    }

    public static function row(string $id): MessageLog
    {
        return MessageLog::query()->whereKey($id)->firstOrFail();
    }

    /** The job of every minute; the jobs it hands out run at once (queue `sync`). */
    public static function minute(): void
    {
        Artisan::call('messages:run');
    }

    public static function lookAfter(string $id): void
    {
        LookAfterMessage::dispatchSync($id);
    }
}
