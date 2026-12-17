<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NotifyChannel;
use App\Modules\Accounts\Actions\ConfirmPhoneChange;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\FlowsFixtures;

// plan-WP-07 decision 38, spec/03 6.4 (verifier round 2, seen outside the plan): after a phone move BOTH numbers are
// told. The old number gets the "this was not me" SMS with the freeze link; the new number gets an SMS that the
// account now uses it. No code, PIN, ticket, link or full phone number in the SMS to the new number.

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/** @return list<string> the SMS bodies the message log holds for this number and template */
function phoneMoveNoticeBodies(string $phone, string $key): array
{
    return MessageLog::query()->where('channel', 'sms')->where('template_key', $key)
        ->where('to_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))
        ->get()->map(fn (MessageLog $row): string => (string) $row->body_enc)->all();
}

it('seeds an sms template in Bangla and English for the notice to the new number', function (): void {
    foreach (['bn', 'en'] as $locale) {
        expect(NotificationTemplate::query()->publishedFor('security.phone_changed', NotifyChannel::Sms, $locale)->exists())->toBeTrue($locale);
    }
});

it('a finished phone move texts both numbers: the freeze link to the old one, a plain notice to the new one', function (string $locale): void {
    $user = FlowsFixtures::patient();
    $user->forceFill(['locale' => $locale])->save();
    $old = (string) $user->phone_enc;
    $new = FlowsFixtures::phone();
    $started = app(StartPhoneChange::class)->handle($user, Surface::PatientApp, $new, $locale);
    $oldCode = AccountsFlowsFixtures::codeFor($old);
    $newCode = AccountsFlowsFixtures::codeFor($new);

    app(ConfirmPhoneChange::class)->handle($user, Surface::PatientApp, $started['ticket'], $started['requestId'], $oldCode, $newCode, null);

    $toOld = phoneMoveNoticeBodies($old, 'security.phone_change_not_me');
    $toNew = phoneMoveNoticeBodies($new, 'security.phone_changed');
    expect($toOld)->toHaveCount(1)
        ->and($toOld[0])->toContain('/freeze/')
        ->and($toNew)->toHaveCount(1)
        ->and($toNew[0])->toStartWith($locale === 'en' ? 'Dorodi:' : 'দরদী:')
        ->and($toNew[0])->not->toContain('/freeze/')
        ->and($toNew[0])->not->toContain('http')
        ->and($toNew[0])->not->toContain($oldCode)
        ->and($toNew[0])->not->toContain($newCode)
        ->and($toNew[0])->not->toContain(substr($old, -10))
        ->and($toNew[0])->not->toContain(substr($new, -10))
        ->and($toNew[0])->not->toContain(FlowsFixtures::PIN)
        // The freeze link never goes to the new number, and the in-app notice of the account is still written once.
        ->and(phoneMoveNoticeBodies($new, 'security.phone_change_not_me'))->toBe([])
        ->and(DB::table('notifications')->where('user_id', $user->id)->where('template_key', 'security.phone_changed')->count())->toBe(1);
})->with(['bn', 'en']);

it('a phone move that is refused texts nobody', function (): void {
    $user = FlowsFixtures::patient();
    $old = (string) $user->phone_enc;
    $new = FlowsFixtures::phone();
    $started = app(StartPhoneChange::class)->handle($user, Surface::PatientApp, $new, 'bn');
    $wrong = AccountsFlowsFixtures::codeFor($new) === '000000' ? '111111' : '000000';

    try {
        app(ConfirmPhoneChange::class)->handle($user, Surface::PatientApp, $started['ticket'], $started['requestId'],
            AccountsFlowsFixtures::codeFor($old), $wrong, null);
    } catch (Throwable) {
        // refused: the wrong code of the new number
    }

    expect(phoneMoveNoticeBodies($new, 'security.phone_changed'))->toBe([])
        ->and(phoneMoveNoticeBodies($old, 'security.phone_change_not_me'))->toBe([]);
});
