<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Http\RateLimits;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Sms\SmsBinding;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\Surface;
use Carbon\CarbonImmutable;
use Database\Seeders\Accounts\ConsentDocumentSeeder;
use Database\Seeders\Admin\AreaSeeder;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Fixtures for the WP-07 group C (sign-in flows) tests. A class, not Pest helper functions, so every test file can use
 * them without two files declaring the same global function (CLAUDE.md trap).
 */
final class FlowsFixtures
{
    public const string PIN = FactorsFixtures::PIN;

    /** Settings, permissions, consent documents, security templates, areas; the clock; the SMS log and limiters. */
    public static function boot(string $at = '2027-01-15 06:00:00'): TestClock
    {
        FactorsFixtures::boot();
        test()->seed(PermissionCatalogueSeeder::class);
        test()->seed(ConsentDocumentSeeder::class);
        test()->seed(NotificationTemplateSeeder::class);
        test()->seed(AreaSeeder::class);
        $clock = TestClock::install($at);
        SmsBinding::register(app());
        RateLimits::register();

        return $clock;
    }

    /** A random Bangladesh mobile number in E.164. */
    public static function phone(): string
    {
        return '+88017'.random_int(10000000, 99999999);
    }

    /** The newest code the message log holds for a phone (what a tester reads on /dev/messages), or null. */
    public static function code(string $phone): ?string
    {
        $body = MessageLog::query()->where('to_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))
            ->orderByDesc('created_at')->orderByDesc('id')->value('body_enc');
        if (! is_string($body) || preg_match('/\b(\d{6})\b/', $body, $match) !== 1) {
            return null;
        }

        return $match[1];
    }

    /** A patient with a PIN, the own profile and (by default) current sign-up consent. */
    public static function patient(bool $twoStepOn = true, bool $consent = true): User
    {
        $user = self::login(['PAT'], twoStepOn: $twoStepOn);
        $personId = self::person($user);
        if ($consent) {
            self::consent($user, $personId);
        }

        return $user;
    }

    /**
     * A login of any role (FactorsFixtures::user) with a phone a real sign-in accepts (the factory's random number may
     * use an operator prefix the phone rule refuses).
     *
     * @param  list<string>  $roles
     */
    public static function login(array $roles, string $method = 'pin', bool $twoStepOn = true, ?string $phone = null): User
    {
        $user = FactorsFixtures::user($roles, method: $method, twoStepOn: $twoStepOn);
        $phone ??= self::phone();
        $user->forceFill(['phone_enc' => $phone, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $phone)])->save();

        return $user->refresh();
    }

    /** The own `persons` row of an account. */
    public static function person(User $user): string
    {
        $id = (string) Str::uuid7();
        DB::table('persons')->insert([
            'id' => $id, 'user_id' => $user->id, 'display_name' => 'Rahima Begum', 'sex' => 'female', 'birth_date' => '1990-04-12',
            'preferred_language' => 'bn', 'completeness_pct' => 50, 'created_by' => $user->id,
        ]);

        return $id;
    }

    /** Sign-up consent given on the current documents. */
    public static function consent(User $user, string $personId, string $action = 'given'): void
    {
        $at = CarbonImmutable::now()->subMinute()->format('Y-m-d H:i:s.uP');
        foreach (app(ConsentStatus::class)->current('bn') as $doc) {
            DB::table('consent_records')->insert([
                'id' => (string) Str::uuid7(), 'person_id' => $personId, 'given_by_user_id' => $user->id, 'method' => 'in_app_tick',
                'consent_document_id' => $doc->getKey(), 'action' => $action, 'context' => 'signup', 'recorded_at' => $at,
            ]);
        }
    }

    /**
     * A device of the user known by a trust token (decision 21): a live, trusted row of that app, signed out (R4).
     *
     * @return string the trust token the device holds
     */
    public static function trustedDevice(User $user, string $app = 'web'): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        DeviceSession::factory()->create([
            'user_id' => $user->id, 'app' => $app, 'platform' => $app === 'web' ? 'web' : 'android', 'device_name' => 'Old device',
            'trusted_at' => CarbonImmutable::now()->subDay(), 'trust_token_hash' => hash('sha256', $token, true),
            'ended_at' => CarbonImmutable::now()->subHour(), 'last_seen_at' => CarbonImmutable::now()->subHour(),
        ]);

        return $token;
    }

    /** An app token of a finished sign-in (the flow's own finish), with its device session id. @return array{0: string, 1: string} */
    public static function appToken(User $user, Surface $surface = Surface::PatientApp): array
    {
        $request = Request::create('/api/v1/auth/pin/verify', 'POST', [], [], [], ['HTTP_USER_AGENT' => 'Dorodi/1.0 Android']);
        $result = app(SignInFlow::class)->establish($surface, $user, DeviceInfo::fromRequest($request, $surface), true);

        return [(string) $result->apiToken, (string) $result->deviceSessionId];
    }

    /** The web sign-in of an account through the real routes (code, then the PIN when asked). The last answer. */
    public static function webSignIn(User $user, string $prefix, ?string $pin = self::PIN): TestResponse
    {
        $phone = (string) $user->phone_enc;
        test()->post("/{$prefix}/sign-in/code", ['phone' => $phone])->assertRedirect("/{$prefix}/sign-in");
        $answer = test()->post("/{$prefix}/sign-in/verify", ['code' => (string) self::code($phone)]);
        if ($pin !== null && $answer->headers->get('Location') === url("/{$prefix}/sign-in/second-step")) {
            $answer = test()->post("/{$prefix}/sign-in/second-step", ['pin' => $pin]);
        }

        return $answer;
    }

    /** The app sign-in through the real API (code, then the PIN or second step when asked). The last answer. */
    public static function apiSignIn(User $user, string $app = 'patient', ?string $pin = self::PIN, ?string $trustToken = null): TestResponse
    {
        $phone = (string) $user->phone_enc;
        test()->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'app' => $app])->assertStatus(202);
        $answer = test()->postJson($app === 'doctor' ? '/api/v1/auth/staff/otp/verify' : '/api/v1/auth/otp/verify',
            array_filter(['phone' => $phone, 'code' => (string) self::code($phone), 'trust_token' => $trustToken]));
        if ($pin !== null && $answer->json('next_step') === 'second_step') {
            $answer = test()->postJson($app === 'doctor' ? '/api/v1/auth/two-factor/challenge' : '/api/v1/auth/pin/verify',
                ['ticket' => $answer->json('ticket'), 'pin' => $pin]);
        }

        return $answer;
    }

    /**
     * The session of a finished web sign-in on $surface for tests that sign in with actingAs(): a live device session
     * of the user, the surface and a fresh activity time (what `device-session`, `surface` and `idle` check).
     *
     * @return array<string, mixed> for withSession()
     */
    public static function webSession(User $user, Surface $surface): array
    {
        $device = DeviceSession::factory()->create(['user_id' => $user->id, 'app' => 'web', 'platform' => 'web', 'device_name' => 'Chrome']);

        return [
            SignInFlow::SESSION_DEVICE => (string) $device->getKey(),
            SignInFlow::SESSION_SURFACE => $surface->value,
            SignInFlow::SESSION_LAST_ACTIVITY => CarbonImmutable::now()->getTimestamp(),
        ];
    }

    /** A bearer token with these abilities on a live app device session of the user (what `token-fresh` checks). */
    public static function bareToken(User $user, array $abilities): string
    {
        $device = DeviceSession::factory()->create(['user_id' => $user->id]);
        // A real token always has an expiry (EnsureTokenFresh refuses one without, security finding 5).
        $token = $user->createToken('test', $abilities, CarbonImmutable::now()->addDays(30));
        $token->accessToken->forceFill(['device_session_id' => $device->getKey()])->save();

        return $token->plainTextToken;
    }

    /** Live tokens of a device session. */
    public static function tokens(string $deviceSessionId): int
    {
        return DB::table('personal_access_tokens')->where('device_session_id', $deviceSessionId)->count();
    }
}
