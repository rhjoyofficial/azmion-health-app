<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NotifyChannel;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Foundation\Actions\VerifyPin;
use Illuminate\Support\Facades\DB;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

/*
 * Security notices that also go by SMS (verifier round 1, LOW 5): spec/03 5.2 "the account is locked for 30 minutes
 * and the user is told by SMS log" (`security.pin_locked`) and 6.2 "a new device sends a new sign-in notice to the
 * other devices (push + SMS log)" (`security.new_sign_in`). The SMS is a row of the Outbox (the message log on a
 * developer PC in sample mode, behind the R15 sample guard), not of the Notifier's log channel; no SMS body
 * holds a code, PIN, ticket or full phone number.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/** @return list<string> the SMS bodies the message log holds for this user's number and template */
function noticeSmsBodies(User $user, string $key): array
{
    return MessageLog::query()->where('channel', 'sms')->where('template_key', $key)
        ->where('to_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, (string) $user->phone_enc)))
        ->get()->map(fn (MessageLog $row): string => (string) $row->body_enc)->all();
}

function noticeSmsLock(object $test, User $user): void
{
    for ($i = 1; $i <= 5; $i++) {
        $test->clock->advance('1 second');
        FactorsFixtures::problem(fn () => app(VerifyPin::class)->handle($user, '000999'));
    }
    expect(FactorsFixtures::events($user, 'pin_locked'))->toHaveCount(1);
}

function noticeSmsSampleMode(bool $on): void
{
    DB::table('setting_definitions')->where('key', 'system.sample_mode')->update(['default_value' => json_encode($on)]);
    app(SettingsService::class)->forget(['system.sample_mode']);
}

it('seeds an sms template in Bangla and English for each notice spec/03 sends by SMS', function (string $key): void {
    foreach (['bn', 'en'] as $locale) {
        expect(NotificationTemplate::query()->publishedFor($key, NotifyChannel::Sms, $locale)->exists())->toBeTrue("{$key} {$locale}");
    }
})->with(['security.pin_locked', 'security.new_sign_in']);

it('a PIN lock texts the owner: one SMS in the message log with the minutes, no PIN, code or number in it', function (): void {
    $user = FlowsFixtures::patient();

    noticeSmsLock($this, $user);

    $bodies = noticeSmsBodies($user, 'security.pin_locked');
    $digits = substr(preg_replace('/\D/', '', (string) $user->phone_enc), -10);
    expect($bodies)->toHaveCount(1)
        ->and($bodies[0])->toMatch('/30|৩০/u')
        ->and($bodies[0])->not->toContain($digits)
        ->and($bodies[0])->not->toContain('000999')
        ->and($bodies[0])->not->toContain(FactorsFixtures::PIN)
        // The in-app notice stays; the SMS is not sent a second time through the Notifier's log channel.
        ->and(DB::table('notifications')->where('user_id', $user->id)->where('template_key', 'security.pin_locked')->pluck('channels')->all())
        ->toBe(['{in_app}']);
});

it('a sign-in on a new device texts the owner too (spec/03 6.2)', function (): void {
    $user = FlowsFixtures::patient();
    FactorsFixtures::device($user, current: false);

    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');

    expect(noticeSmsBodies($user, 'security.new_sign_in'))->toHaveCount(1);
});

it('keeps the sample guard: with sample mode off a sample account is never texted, a real one not without a service, and the lock stands', function (): void {
    noticeSmsSampleMode(false);
    $sample = FlowsFixtures::patient();
    $sample->forceFill(['is_sample' => true])->save();
    $real = FlowsFixtures::patient();

    noticeSmsLock($this, $sample);
    noticeSmsLock($this, $real);

    $row = fn (User $user): array => MessageLog::query()->where('user_id', $user->id)->where('template_key', 'security.pin_locked')->sole()->only(['status', 'reason']);
    expect($row($sample))->toBe(['status' => 'skipped', 'reason' => 'sample'])
        ->and($row($real))->toBe(['status' => 'skipped', 'reason' => 'no_service'])
        ->and($real->refresh()->pin_locked_until)->not->toBeNull()
        ->and(DB::table('notifications')->where('user_id', $real->id)->where('template_key', 'security.pin_locked')->count())->toBe(1);
});
