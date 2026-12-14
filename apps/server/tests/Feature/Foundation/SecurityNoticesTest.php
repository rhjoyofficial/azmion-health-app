<?php

declare(strict_types=1);

use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NotifyChannel;
use App\Models\User;
use App\Modules\Foundation\Actions\ChangePin;
use App\Modules\Foundation\Actions\DisableTwoStep;
use App\Modules\Foundation\Actions\EnableTwoStep;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Actions\ResetPin;
use App\Modules\Foundation\Actions\ResetSecondStep;
use App\Modules\Foundation\Actions\VerifyPin;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

// plan-WP-07 decision 25, R12: every security change tells the account owner, with a published template per key.

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

function securityNoticesSent(User $user, string $key): int
{
    return DB::table('notifications')->where('user_id', $user->id)->where('template_key', $key)->count();
}

it('every security.* key the code sends has a published in_app template in Bangla and English', function (): void {
    $used = [];
    foreach (File::allFiles(app_path('Modules')) as $file) {
        preg_match_all("/'(security\.[a-z_]+)'/", $file->getContents(), $found);
        $used = [...$used, ...$found[1]];
    }
    // Not notices: the two flash keys of the security page and setting keys of the security.* family.
    $settingKeys = DB::table('setting_definitions')->where('key', 'like', 'security.%')->pluck('key')->all();
    $used = array_values(array_diff(array_unique($used), ['security.totp', 'security.recovery_codes'], $settingKeys));
    sort($used);

    expect($used)->not->toBe([]);
    foreach ($used as $key) {
        foreach (['bn', 'en'] as $locale) {
            expect(NotificationTemplate::query()->publishedFor($key, NotifyChannel::InApp, $locale)->exists())->toBeTrue("{$key} {$locale}");
        }
    }
    expect(array_diff($used, array_keys(NotificationTemplateSeeder::SECURITY)))->toBe([]);
});

it('no security template carries a code, a PIN, a ticket or a phone placeholder (R12)', function (): void {
    $bodies = DB::table('notification_templates')->where('key', 'like', 'security.%')->pluck('body')->implode("\n");

    expect($bodies)->not->toMatch('/\{\{\s*(code|pin|ticket|phone|token|otp)\s*\}\}/i');
});

it('tells the owner of each security change (decision 25)', function (string $change, string $key): void {
    $doctor = in_array($change, ['second step reset'], true);
    $user = $doctor ? FlowsFixtures::login(['DOC']) : FlowsFixtures::patient(twoStepOn: $change !== 'two-step on');
    FactorsFixtures::actWithStepUp($user);
    $admin = FactorsFixtures::user(['ADM']);
    FactorsFixtures::user(['ADM']);

    match ($change) {
        'two-step off' => app(DisableTwoStep::class)->handle($user, FlowsFixtures::PIN),
        'two-step on' => app(EnableTwoStep::class)->handle($user, FlowsFixtures::PIN),
        'pin changed' => app(ChangePin::class)->handle($user, FlowsFixtures::PIN, '927361', '927361'),
        'pin reset' => app(ResetPin::class)->handle($user, '927361', '927361'),
        'pin locked' => (function () use ($user): void {
            for ($i = 0; $i < 5; $i++) {
                FactorsFixtures::problem(fn () => app(VerifyPin::class)->handle($user->refresh(), '000999'));
            }
        })(),
        'account locked' => app(LockAccount::class)->handle($admin, $user->id, 'Reported stolen phone'),
        'second step reset' => app(ResetSecondStep::class)->handle($admin, $user, 'Lost phone'),
    };

    // The second-step reset is told to every active admin (group B, R7), the other changes to the owner.
    expect(securityNoticesSent($doctor ? $admin : $user, $key))->toBe(1);
})->with([
    ['two-step off', 'security.two_step_off'],
    ['two-step on', 'security.two_step_on'],
    ['pin changed', 'security.pin_changed'],
    ['pin reset', 'security.pin_reset'],
    ['pin locked', 'security.pin_locked'],
    ['account locked', 'security.account_locked'],
    ['second step reset', 'security.second_step_reset'],
]);

it('a sign-in on a new device tells the owner, a known device does not (decision 25)', function (): void {
    $user = FlowsFixtures::patient();
    FlowsFixtures::apiSignIn($user)->assertJsonPath('next_step', 'signed_in');
    expect(securityNoticesSent($user, 'security.new_sign_in'))->toBe(0); // the first device: nobody else to warn

    FlowsFixtures::apiSignIn($user)->assertJsonPath('next_step', 'signed_in');

    expect(securityNoticesSent($user, 'security.new_sign_in'))->toBe(1);
});

it('a security change that rolls back sends nothing (notices go after commit)', function (): void {
    $user = FlowsFixtures::patient();
    FactorsFixtures::actWithStepUp($user);

    try {
        DB::transaction(function () use ($user): void {
            app(ChangePin::class)->handle($user, FlowsFixtures::PIN, '927361', '927361');
            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
    }

    expect(securityNoticesSent($user, 'security.pin_changed'))->toBe(0);
});
