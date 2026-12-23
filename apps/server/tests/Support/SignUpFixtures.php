<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/** The public doctor sign-up as a browser walks it (plan-WP-11 decisions 5 and 6). */
final class SignUpFixtures
{
    public const string START = '/console/sign-up';

    public const string ACCOUNT = '/console/sign-up/account';

    /** @return TestResponse<Response> the answer to "send me a code" */
    public static function sendCode(string $phone): TestResponse
    {
        return ApplyFixtures::send('POST', '/console/sign-up/code', ['phone' => $phone], from: self::START);
    }

    /** @return TestResponse<Response> */
    public static function verify(string $phone, string $code): TestResponse
    {
        return ApplyFixtures::send('POST', '/console/sign-up/verify', ['phone' => $phone, 'code' => $code], from: self::START);
    }

    /** From the number to the account page; the number that was proven. */
    public static function proven(?string $phone = null): string
    {
        $phone ??= FlowsFixtures::phone();
        self::sendCode($phone)->assertStatus(303);
        self::verify($phone, (string) FlowsFixtures::code($phone))->assertStatus(303)->assertRedirect(self::ACCOUNT);

        return $phone;
    }

    /**
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>
     */
    public static function form(array $change = []): array
    {
        return ['name' => 'Sample Nasrin Akter', 'sex' => 'female', 'languages' => ['bn', 'en'], 'bmdc_number' => 'sample-90210',
            'pin' => FlowsFixtures::PIN, 'pin_confirmation' => FlowsFixtures::PIN, ...$change];
    }

    /**
     * @param  array<string, mixed>  $change
     * @return TestResponse<Response>
     */
    public static function register(array $change = []): TestResponse
    {
        return ApplyFixtures::send('POST', self::ACCOUNT, self::form($change), from: self::ACCOUNT);
    }

    public static function setting(string $key, mixed $value): void
    {
        // The console may write a setting, and only while no page of this test is being answered.
        app()->instance('request', Request::create('/'));
        app(SettingsService::class)->asSystem()->set($key, $value, SettingScope::global(), 'The sign-up test');
    }

    /** One wrong digit. */
    public static function wrong(string $code): string
    {
        return substr($code, 0, 5).((int) $code[5] === 9 ? '0' : (string) ((int) $code[5] + 1));
    }
}
