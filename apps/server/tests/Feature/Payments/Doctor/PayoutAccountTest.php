<?php

declare(strict_types=1);

use App\Core\Notify\Models\MessageLog;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Payments\Actions\Payouts\StopPayouts;
use App\Modules\Payments\Contracts\PayoutAccount;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\DoctorMoneyPagesContract;
use Tests\Support\FlowsFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\SettingsFixtures;

/*
 * Where the money of a doctor goes (plan-WP-13 decision 39): entered by the doctor alone, kept encrypted, shown as four digits, told on every way.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Queue::fake();
    $this->seed(NotificationTemplateSeeder::class);
    $this->doctor = CalendarFixtures::doctor();
    $this->login = Earn::working($this->doctor);
    $session = FlowsFixtures::webSession($this->login, Surface::Console);
    DeviceSession::query()->where('user_id', $this->login->id)->update(['step_up_at' => Carbon::now()]);
    $this->actingAs($this->login)->withSession($session);
    $this->bank = ['method' => 'bank', 'holder' => ' Dr  Test ', 'provider' => 'City Bank', 'branch' => 'Dhanmondi', 'number' => '1234-5678 90123'];
    $this->save = function (array $values = []): TestResponse {
        app()->forgetScopedInstances();

        return $this->putJson('/console/earnings/account', [...$this->bank, ...$values]);
    };
    $this->kept = fn (): ?PayoutAccount => PayoutAccount::read(Doctor::query()->findOrFail($this->doctor)->payout_account_enc);
});

it('keeps the account encrypted, writes who did it, and shows four digits', function (): void {
    ($this->save)()->assertRedirect('/console/earnings');

    $raw = DB::table('doctors')->where('id', $this->doctor)->first(['payout_account_enc', 'payout_account_changed_at']);
    expect((string) $raw->payout_account_enc)->not->toContain('1234567890123')->and($raw->payout_account_changed_at)->not->toBeNull()
        ->and(($this->kept)()?->toText())->toBe((new PayoutAccount('bank', 'Dr Test', 'City Bank', 'Dhanmondi', '1234567890123'))->toText());
    $row = DB::table('audit_logs')->where('action', 'doctor.payout_account_changed')->sole(['before', 'after', 'reason']);
    expect(json_encode($row, JSON_THROW_ON_ERROR))->not->toContain('1234567890123')->not->toContain('City Bank');

    app()->forgetScopedInstances();
    $answer = $this->withHeaders(SettingsFixtures::inertia())->get('/console/earnings/account')->assertOk();
    $props = $answer->json('props');
    expect($props['account'])->toBe(['method' => 'bank', 'holder' => 'Dr Test', 'provider' => 'City Bank', 'branch' => 'Dhanmondi', 'last4' => '0123'])
        ->and(DoctorMoneyPagesContract::mismatches('console/earnings/account', $props))->toBe([])
        ->and($answer->getContent())->not->toContain('1234567890123');
});

it('tells the doctor in the app and by SMS, without the number', function (): void {
    ($this->save)()->assertRedirect();

    expect(AccessFixtures::notices($this->login, 'security.payout_account_changed'))->toBe(1);
    $sms = MessageLog::query()->where('channel', 'sms')->where('template_key', 'security.payout_account_changed')->sole();
    expect((string) $sms->body_enc)->not->toContain('90123')->not->toContain('City Bank');
});

it('is no change when it is the same account again', function (): void {
    ($this->save)();
    $since = Doctor::query()->findOrFail($this->doctor)->payout_account_changed_at;
    $this->clock->advance('1 hour');
    ($this->save)()->assertRedirect();

    expect(Doctor::query()->findOrFail($this->doctor)->payout_account_changed_at?->equalTo($since))->toBeTrue()
        ->and(DB::table('audit_logs')->where('action', 'doctor.payout_account_changed')->count())->toBe(1);
});

it('takes a bKash or Nagad number, also in Bangla digits', function (): void {
    ($this->save)(['method' => 'mfs', 'provider' => 'bkash', 'number' => '০১৭১২ ৩৪৫৬৭৮'])->assertUnprocessable()->assertJsonValidationErrors('branch');
    app()->forgetScopedInstances();
    $this->putJson('/console/earnings/account', ['method' => 'mfs', 'holder' => 'Dr Test', 'provider' => 'bkash', 'number' => '০১৭১২ ৩৪৫৬৭৮'])->assertRedirect();

    expect(($this->kept)()?->number)->toBe('01712345678')->and(($this->kept)()?->method)->toBe('mfs');
});

it('refuses what is no account', function (array $values, string $field): void {
    ($this->save)($values)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(($this->kept)())->toBeNull();
})->with([
    [['number' => '12345'], 'number'], [['number' => '=1+1'], 'number'], [['holder' => ' '], 'holder'], [['provider' => ''], 'provider'],
    [['branch' => ''], 'branch'], [['method' => 'cash'], 'method'], [['method' => 'mfs', 'provider' => 'paypal'], 'provider'], [['number' => ['1']], 'number'],
]);

it('keeps nothing of a refused form for the next page', function (): void {
    app()->forgetScopedInstances();
    $this->from('/console/earnings/account')->withHeaders(SettingsFixtures::inertia())->put('/console/earnings/account', [...$this->bank, 'number' => '1234567890123', 'method' => 'cash'])->assertSessionHasErrors('method');

    expect((string) json_encode(session()->all()))->not->toContain('1234567890123')->not->toContain('City Bank')->not->toContain('Dhanmondi');
});

it('takes no new account after the number and the second step were both changed, until finance has spoken to the doctor', function (): void {
    Earn::account($this->doctor);
    app(StopPayouts::class)->afterRecovery($this->doctor);

    ($this->save)(['number' => '9999999999'])->assertStatus(409)->assertJsonPath('code', 'account_stopped');
    app()->forgetScopedInstances();
    expect(($this->kept)()?->number)->toBe(Earn::NUMBER)
        ->and($this->withHeaders(SettingsFixtures::inertia())->get('/console/earnings/account')->json('props.saveUrl'))->toBeNull();
});
