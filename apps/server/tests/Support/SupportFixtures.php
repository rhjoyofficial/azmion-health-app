<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Phone\BdPhone;
use App\Core\RuleSets\RuleSetKind;
use App\Core\Settings\AlarmPhoneNumbers;
use App\Core\Settings\Checks\AlarmPhones;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Support\Models\SupportTask;
use App\Modules\Support\Models\SupportThread;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * What the tests of support and complaints share (plan-WP-15, 15b): real requests with the session of their website, a published list of
 * danger signs, phones that are woken. A class, not Pest helper functions, so every test file can use it (CLAUDE.md trap).
 */
final class SupportFixtures
{
    /** Phrases of the published list below, as a frightened person types them. */
    public const string DANGER = 'My father has CHEST  pain since this morning';

    public const string DANGER_BN = 'আমার বাবা শ্বাস নিতে পারছেন না';

    public const array WAKES = ['+8801711000001', '+8801711000002', '+8801711000003', '+8801711000004', '+8801711000005'];

    /** Noon in Dhaka: we are open. */
    public static function boot(string $at = '2027-01-15 06:00:00'): TestClock
    {
        $clock = FlowsFixtures::boot($at);
        // What the pages are given is what counts here, not their built files.
        test()->withoutVite();
        self::dangerList();

        return $clock;
    }

    public static function dangerList(): void
    {
        RuleSetFixtures::activeSet(RuleSetKind::DangerSigns, [
            ['code' => 'chest_pain', 'ai_trigger_phrases_bn' => '{"বুকে ব্যথা"}', 'ai_trigger_phrases_en' => '{"chest pain","can\'t breathe"}'],
            ['code' => 'breathing', 'ai_trigger_phrases_bn' => '{"শ্বাস নিতে পারছ"}', 'ai_trigger_phrases_en' => '{"short of breath"}'],
        ]);
    }

    public static function patient(string $name = 'Rahima Begum'): User
    {
        return PeopleFixtures::patient($name)[0];
    }

    /** @param  list<string>  $roles */
    public static function staff(array $roles = ['OPS'], string $name = 'Nadia Office'): User
    {
        return AccessFixtures::staff($roles, $name);
    }

    public static function in(User $user): void
    {
        OfficeFixtures::signIn($user, match ($user->account_kind) {
            'patient' => Surface::PatientWeb, 'doctor' => Surface::Console, default => Surface::Admin
        });
    }

    /** What the page of this address was given. @return array<string, mixed> */
    public static function page(User $user, string $url): array
    {
        self::in($user);

        return json_decode((string) json_encode(OfficeFixtures::visit($url)->assertOk()->viewData('page')), true)['props'];
    }

    public static function get(User $user, string $url): TestResponse
    {
        self::in($user);

        return OfficeFixtures::visit($url);
    }

    /** @param  array<string, mixed>  $data */
    public static function post(User $user, string $url, array $data = [], ?string $key = null): TestResponse
    {
        self::in($user);
        app()->forgetScopedInstances();

        return test()->flushHeaders()->post($url, $data, [
            'X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'referer' => url('/back'), 'Idempotency-Key' => $key ?? (string) Str::uuid7(),
        ]);
    }

    public static function chatOf(User $user, string $kind = 'chat'): SupportThread
    {
        return SupportThread::query()->where('user_id', $user->id)->where('kind', $kind)->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();
    }

    /** The danger word that the page of this conversation shows now; it goes back with "I have seen it" and with an answer. */
    public static function shown(User $reader, SupportThread $chat): ?string
    {
        return self::page($reader, "/admin/support/threads/{$chat->id}")['thread']['urgentAt'];
    }

    public static function task(string $kind): SupportTask
    {
        return SupportTask::query()->where('kind', $kind)->firstOrFail();
    }

    /** @param  int  $phones  how many of ours are woken */
    public static function wakes(int $phones): void
    {
        $wakes = array_slice(self::WAKES, 0, $phones);
        array_map(app(AlarmPhoneNumbers::class)->keep(...), $wakes);
        MessageFixtures::setting(AlarmPhones::KEY, array_map(fn (string $phone): array => ['name' => 'On call', 'phone' => BdPhone::mask($phone), 'proof' => AlarmPhones::proofOf($phone)], $wakes));
    }

    /** The texts of the alarm in the log, oldest first. @return list<string> */
    public static function rung(): array
    {
        return array_map(fn (string $sealed): string => (string) decrypt($sealed, false), DB::table('message_logs')->where('template_key', 'staff.danger_words')->orderBy('created_at')->orderBy('id')->pluck('to_enc')->filter()->all());
    }
}
