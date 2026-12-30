<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Payments\Models\WithdrawalRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\FlowsFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;

/* The own money of a doctor in the app (spec/05 M08): the sums of the website, and the same refusals. */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Queue::fake();
    $this->doctor = Earn::doctor(5000);
    $this->login = Earn::working($this->doctor);
    $this->call = function (string $method, string $path, array $data = [], ?User $login = null, bool $hasStepUp = true, string $ability = 'app:doctor'): TestResponse {
        $login ??= $this->login;
        $headers = ['Authorization' => 'Bearer '.FlowsFixtures::bareToken($login, [$ability]), 'Accept-Language' => 'en', 'Idempotency-Key' => (string) Str::uuid7()];
        DeviceSession::query()->where('user_id', $login->id)->update(['step_up_at' => $hasStepUp ? Carbon::now() : null]);

        return PeopleFixtures::api($method, "/api/v1/doctor/me/{$path}", $data, $headers);
    };
});

it('gives the sums and the withdrawals', function (): void {
    $sums = ($this->call)('get', 'earnings')->assertOk()->assertJsonPath('data.available_taka', 5000)->assertJsonPath('data.needed_taka', 0)->assertJsonPath('data.minimum_taka', 1000);
    OpenApiAnswer::assertMatches('/doctor/me/earnings', 'get', $sums);

    $asked = ($this->call)('post', 'withdrawals', ['amount_taka' => 1500])->assertCreated()->assertJsonPath('data.status', 'requested');
    OpenApiAnswer::assertMatches('/doctor/me/withdrawals', 'post', $asked);

    $list = ($this->call)('get', 'withdrawals')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.amount_taka', 1500);
    OpenApiAnswer::assertMatches('/doctor/me/withdrawals', 'get', $list);
});

it('asks for the second step, and takes one request at a time', function (): void {
    ($this->call)('post', 'withdrawals', ['amount_taka' => 1500], hasStepUp: false)->assertForbidden()->assertJsonPath('code', 'step_up_required');
    ($this->call)('post', 'withdrawals', ['amount_taka' => 1500])->assertCreated();
    ($this->call)('post', 'withdrawals', ['amount_taka' => 1500])->assertStatus(409)->assertJsonPath('code', 'withdrawal_open');
    expect(WithdrawalRequest::query()->count())->toBe(1);
});

it('is closed to a patient and to the token of another app', function (): void {
    [$user] = BookingFixtures::signedUp();
    ($this->call)('get', 'earnings', login: $user)->assertForbidden();
    ($this->call)('get', 'earnings', ability: 'app:patient')->assertForbidden();
});
