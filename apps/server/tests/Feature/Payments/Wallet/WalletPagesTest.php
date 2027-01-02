<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Actions\Wallet\AdjustWallet;
use App\Modules\Payments\Actions\Wallet\AskWalletPayout;
use App\Modules\Payments\Actions\Wallet\DecideWalletPayout;
use App\Modules\Payments\Http\Support\WalletPages;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\WalletPayout;
use App\Modules\Payments\Support\PayoutAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PaymentPagesContract;
use Tests\Support\PeopleFixtures;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * The pages of the wallet and of the dues, for the patient, for finance and for the app (plan-WP-13 decisions 28 to 33). Every write is a
 * real request with its PIN; a stranger's id is a 404; no page names a doctor or anything about health.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    [$this->ann, $this->bob] = [OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['FIN'], 'Bob Office')];
    $this->doctorId = CalendarFixtures::doctor();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctorId, '2027-01-17 09:00'));
    /** @return array<string, mixed> */
    $this->open = function (string $path, string $component, ?User $who = null): array {
        PeopleFixtures::web($who ?? $this->user);
        [$found, $props] = PeopleFixtures::page($path);
        expect($found)->toBe($component)->and(PaymentPagesContract::mismatches($component, $props))->toBe([]);

        return $props;
    };
    $this->wallet = fn (string $query = ''): array => ($this->open)('/app/wallet'.$query, 'patient/payments/wallet');
    $this->post = function (string $path, array $data = [], ?User $who = null, bool $stepUp = true): TestResponse {
        PeopleFixtures::web($who ?? $this->user, $stepUp);

        return tap(PeopleFixtures::form('post', $path, $data, '/app/wallet'), static fn () => Pay::commitChecks());
    };
    $this->mobile = fn (string $method, string $path, array $sent = [], ?User $who = null): TestResponse => PeopleFixtures::api($method, "/api/v1{$path}", $sent,
        [...PeopleFixtures::app($who ?? $this->user), 'Idempotency-Key' => (string) Str::uuid7()]);
    /** 500 taka by card, and all of it back into the wallet. */
    $this->intoWallet = function (): void {
        Pay::paid($this->user, $this->booking->id);
        MyBookingFixtures::cancel($this->user, $this->booking->id, 10000, 'wallet');
        app(SettleBookingDebts::class)->handle($this->booking->id);
        Pay::commitChecks();
    };
    $this->owes = function (int $newTaka = 700): PatientDue {
        Pay::paid($this->user, $this->booking->id);

        return Pay::pass($this->booking->refresh(), $newTaka);
    };
    $this->form = ['name' => 'Rahima Begum', 'bank' => 'Sample Bank', 'branch' => 'Mirpur', 'number' => '১২৩৪ 5678-90123'];
});

describe('the wallet of a patient', function (): void {
    it('is empty and says so', function (): void {
        expect(($this->wallet)())->toMatchArray(['freeTaka' => 0, 'heldTaka' => 0, 'dues' => [], 'payouts' => [],
            'out' => ['mostTaka' => 0, 'dueTaka' => 0, 'cardTaka' => 0, 'waitHours' => 48, 'whyNot' => 'empty', 'askUrl' => null]]);
    });

    it('says for every movement what it was, newest first', function (): void {
        ($this->intoWallet)();
        app(AdjustWallet::class)->handle($this->ann, $this->user->id, 'up', 100, 'The call broke down twice.');
        app(AdjustWallet::class)->handle($this->ann, $this->user->id, 'down', 40, 'It was sixty that we promised.');
        $next = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctorId, '2027-01-18 09:00'));
        Pay::start($this->user, $next->id, useWallet: true, shown: 0);
        $page = ($this->wallet)();
        expect(array_map(static fn (array $one): array => [$one['what'], $one['taka']], $page['moves']['data']))->toBe([['paid', -500], ['corrected', -40], ['gift', 100], ['refund', 500]])
            ->and($page['freeTaka'])->toBe(60)->and(($this->wallet)('?limit=3')['moves']['meta'])->toMatchArray(['has_more' => true]);
    });

    it('shows what is still to pay, with the way to pay it', function (): void {
        $due = ($this->owes)();
        expect(($this->wallet)()['dues'])->toBe([['id' => $due->id, 'taka' => 200, 'at' => $due->created_at->utc()->format('Y-m-d\TH:i:s\Z'), 'isAtBank' => false, 'payUrl' => "/app/dues/{$due->id}/pay"]]);
    });

    it('asks for the money with the PIN, and lets it be stopped without', function (): void {
        ($this->intoWallet)();
        Pay::wallet($this->user->id, 120);
        ($this->post)('/app/wallet/payouts', ['taka' => 620, 'account' => $this->form], stepUp: false)->assertSessionHas('auth_problem.code', 'step_up_required');
        expect(WalletPayout::query()->count())->toBe(0);

        expect(PeopleFixtures::errors(($this->post)('/app/wallet/payouts', ['taka' => 620, 'account' => null])))->toHaveKey('account');
        ($this->post)('/app/wallet/payouts', ['taka' => 620, 'account' => $this->form])->assertRedirect('/app/wallet')->assertSessionHasNoErrors();
        [$toAccount, $toCard] = ($this->wallet)()['payouts'];
        expect($toCard)->toMatchArray(['state' => 'initiated', 'taka' => 500, 'lastFour' => null, 'stopUrl' => null])
            ->and($toAccount)->toMatchArray(['state' => 'requested', 'taka' => 120, 'lastFour' => '0123'])
            ->and(PayoutAccount::read(WalletPayout::query()->findOrFail($toAccount['id'])->account_enc)['number'] ?? null)->toBe('1234567890123')
            // The whole number stands on no page, in no log and in no notice.
            ->and(json_encode(($this->wallet)()).Back::written())->not->toContain('1234567890123');

        ($this->post)((string) $toAccount['stopUrl'], who: $this->user, stepUp: false)->assertRedirect('/app/wallet')->assertSessionHasNoErrors();
        expect(WalletPayout::query()->findOrFail($toAccount['id'])->status)->toBe('refused');
    });

    it('takes only an account that can be one', function (array $wrong, string $field): void {
        ($this->intoWallet)();
        expect(PeopleFixtures::errors(($this->post)('/app/wallet/payouts', ['taka' => 500, 'account' => [...$this->form, ...$wrong]])))->toHaveKey($field)->and(WalletPayout::query()->count())->toBe(0);
    })->with([
        'no number' => [['number' => '12 34'], 'account.number'],
        'letters' => [['number' => 'IBAN12345678'], 'account.number'],
        'no name' => [['name' => ''], 'account.name'],
        'something more' => [['swift' => 'SAMPLE'], 'account'],
    ]);

    it('keeps no part of the account in the session after a refused form', function (): void {
        ($this->intoWallet)();
        ($this->post)('/app/wallet/payouts', ['taka' => 500, 'account' => [...$this->form, 'name' => '']])->assertSessionHasErrors('account.name');
        expect(session('_old_input'))->toBe(['taka' => 500])
            ->and(json_encode(session()->all()))->not->toMatch('/Mirpur|Sample Bank|5678/');
    });

    it('is stopped by nobody else', function (): void {
        Pay::wallet($this->user->id, 120);
        $row = app(AskWalletPayout::class)->handle($this->user, 120, new PayoutAccount('Rahima Begum', 'Sample Bank', 'Mirpur', '1234567890123'))[0];
        [$stranger] = BookingFixtures::signedUp();
        ($this->post)("/app/wallet/payouts/{$row->id}/stop", who: $stranger)->assertNotFound();
    });
});

describe('what is still to pay', function (): void {
    it('is listed for the person, and paid alone', function (): void {
        $due = ($this->owes)();
        $path = "/app/people/{$this->person->id}/dues";
        expect(($this->open)($path, 'patient/payments/dues'))->toMatchArray(['barName' => null, 'walletUrl' => '/app/wallet'])->dues->data->toHaveCount(1);

        $page = ($this->open)("/app/dues/{$due->id}/pay", 'patient/payments/pay');
        expect($page['withoutWallet'])->toBe(['lines' => [['kind' => 'due', 'taka' => 200]], 'to_pay_taka' => 200])->and($page)->toMatchArray(['payUrl' => "/app/dues/{$due->id}/pay", 'bookingUrl' => '/app/wallet', 'isDueAlone' => true]);

        $started = ($this->post)("/app/dues/{$due->id}/pay", ['use_wallet' => false, 'total' => 200]);
        expect($started->headers->get('Location').$started->headers->get('X-Inertia-Location'))->toContain('/practice-bank/')->and($due->refresh()->in_checkout_id)->not->toBeNull();
        expect(($this->open)($path, 'patient/payments/dues')['dues']['data'][0])->toMatchArray(['isAtBank' => true, 'payUrl' => null]);

        $attempt = (string) DB::table('payments')->where('status', 'pending')->value('id');
        Pay::press($attempt);
        Pay::check($attempt);
        expect($due->refresh()->status)->toBe('paid')->and(($this->open)($path, 'patient/payments/dues')['dues']['data'])->toBe([]);
        // The page of the due is gone with it.
        PeopleFixtures::visit("/app/dues/{$due->id}/pay")->assertRedirect('/app/wallet');
        // It bought no consult, and leads to the one it belongs to.
        expect(($this->open)('/app/payments/'.$due->paid_checkout_id, 'patient/payments/show')['bookingUrl'])->toBe("/app/people/{$this->person->id}/bookings/{$this->booking->id}");
    });

    it('is paid from the wallet without the bank', function (): void {
        $due = ($this->owes)();
        Pay::wallet($this->user->id, 250);
        ($this->post)("/app/dues/{$due->id}/pay", ['use_wallet' => true, 'total' => 0])->assertRedirect('/app/wallet')->assertSessionHasNoErrors();
        expect($due->refresh()->status)->toBe('paid')->and(array_map(static fn (array $one): array => [$one['what'], $one['taka']], ($this->wallet)()['moves']['data']))->toContain(['due_paid', -200]);
    });

    it('is paid by a caregiver with the scope, and its owner hears of it', function (): void {
        $due = ($this->owes)();
        $caregiver = BookingFixtures::caregiver($this->person, ['payments']);
        expect(($this->open)("/app/people/{$this->person->id}/dues", 'patient/payments/dues', $caregiver)['barName'])->not->toBeNull();
        Pay::wallet($caregiver->id, 200);
        ($this->post)("/app/dues/{$due->id}/pay", ['use_wallet' => true, 'total' => 0], $caregiver)->assertSessionHasNoErrors();
        expect($due->refresh()->status)->toBe('paid')->and(Back::told($this->user))->toContain('money.due_paid')->and(Back::told($caregiver))->not->toContain('money.due_paid');
    });

    it('is hidden from everybody else', function (string $who): void {
        $due = ($this->owes)();
        $other = $who === 'a stranger' ? BookingFixtures::signedUp()[0] : BookingFixtures::caregiver($this->person, ['bookings']);
        PeopleFixtures::web($other);
        PeopleFixtures::visit("/app/people/{$this->person->id}/dues")->assertNotFound();
        PeopleFixtures::visit("/app/dues/{$due->id}/pay")->assertNotFound();
        ($this->post)("/app/dues/{$due->id}/pay", ['use_wallet' => false, 'total' => 200], $other)->assertNotFound();

        // Nobody learns from the answer whether the number exists.
        $said = static fn (TestResponse $answer): array => [$answer->status(), preg_replace('/nonce="[^"]*"|[0-9a-f]{8}-[0-9a-f-]{27}/', '', (string) $answer->getContent())];
        $none = (string) Str::uuid7();
        expect($said(PeopleFixtures::visit("/app/dues/{$due->id}/pay")))->toBe($said(PeopleFixtures::visit("/app/dues/{$none}/pay")))
            ->and($said(($this->post)("/app/dues/{$due->id}/pay", ['use_wallet' => false, 'total' => 200], $other)))
            ->toBe($said(($this->post)("/app/dues/{$none}/pay", ['use_wallet' => false, 'total' => 200], $other)));
    })->with(['a stranger', 'a caregiver without the scope']);
});

describe('the app', function (): void {
    it('says the same', function (): void {
        $due = ($this->owes)();
        Pay::wallet($this->user->id, 250);
        $wallet = ($this->mobile)('get', '/me/wallet')->assertOk();
        expect($wallet->json('data'))->toBe(['free_taka' => 250, 'held_taka' => 0, 'dues_taka' => 200, 'payouts' => []]);
        OpenApiAnswer::assertMatches('/me/wallet', 'get', $wallet);
        OpenApiAnswer::assertMatches('/me/wallet/entries', 'get', ($this->mobile)('get', '/me/wallet/entries')->assertOk());
        $dues = ($this->mobile)('get', '/me/dues')->assertOk();
        expect($dues->json('data.0.id'))->toBe($due->id);
        OpenApiAnswer::assertMatches('/me/dues', 'get', $dues);

        $paid = ($this->mobile)('post', "/me/dues/{$due->id}/pay", ['use_wallet' => true, 'total' => 0])->assertCreated();
        OpenApiAnswer::assertMatches('/me/dues/{due}/pay', 'post', $paid);
        expect($paid->json('data.is_paid'))->toBeTrue()->and($due->refresh()->status)->toBe('paid');
        ($this->mobile)('post', "/me/dues/{$due->id}/pay", ['use_wallet' => true, 'total' => 0], BookingFixtures::signedUp()[0])->assertNotFound();
    });
});

describe('finance', function (): void {
    beforeEach(function (): void {
        $this->press = function (string $path, array $data = [], ?User $by = null, bool $stepUp = true): TestResponse {
            Back::signIn($by ?? $this->ann, $stepUp);

            return Back::write("/admin/money/{$path}", $data);
        };
        $this->see = function (string $path, string $component, ?User $who = null): array {
            Back::signIn($who ?? $this->ann, stepUp: false);

            return Back::page("/admin/money/{$path}", "admin/money/{$component}");
        };
        $this->note = ['note' => 'The name on the account is right.'];
    });

    it('sees the dues and lets one go', function (): void {
        $due = ($this->owes)();
        $row = ($this->see)('dues', 'dues')['dues']['data'][0];
        expect($row)->toMatchArray(['id' => $due->id, 'status' => 'open', 'taka' => 200, 'waiveUrl' => "/admin/money/dues/{$due->id}/waive", 'whyNot' => null]);
        ($this->press)("dues/{$due->id}/waive", $this->note)->assertStatus(303)->assertSessionHasNoErrors();
        expect(($this->see)('dues', 'dues')['dues']['data'])->toBe([])->and(($this->see)('dues?filter[status]=waived', 'dues')['dues']['data'])->toHaveCount(1);
    });

    it('changes a wallet from the page of a payment', function (): void {
        $payment = Pay::paid($this->user, $this->booking->id);
        $wallet = ($this->see)("payments/{$payment->id}", 'payment')['wallet'];
        expect($wallet)->toMatchArray(['freeTaka' => 0, 'adjustUrl' => "/admin/money/wallets/{$this->user->id}/adjust"]);
        ($this->press)("wallets/{$this->user->id}/adjust", ['direction' => 'up', 'taka' => 50, 'note' => 'The call broke down twice.'])->assertStatus(303)->assertSessionHasNoErrors();
        expect(($this->see)("payments/{$payment->id}", 'payment')['wallet']['freeTaka'])->toBe(50);
    });

    it('takes a payout from the request to the reference of the bank', function (): void {
        Pay::wallet($this->user->id, 120);
        $row = app(AskWalletPayout::class)->handle($this->user, 120, new PayoutAccount('Rahima Begum', 'Sample Bank', 'Mirpur', '1234567890123'))[0];
        $first = fn (?User $who = null): array => ($this->see)('wallet-payouts', 'wallet-payouts', $who)['open']['rows'][0];
        expect($first())->toMatchArray(['asks' => 'pay', 'accountUrl' => null, 'paidUrl' => null, 'accountName' => 'Rahima Begum', 'lastFour' => '0123']);

        ($this->press)("wallet-payouts/{$row->id}/ask", [...$this->note, 'what' => 'pay'])->assertStatus(303)->assertSessionHasNoErrors();
        expect($first())->toMatchArray(['isAsked' => true, 'askUrl' => null]);
        $waiting = ($this->see)('refunds', 'refunds', $this->bob)['waiting']['rows'][0];
        expect($waiting)->toMatchArray(['asks' => 'payout', 'amountTaka' => 120, 'whyNot' => null]);
        ($this->press)(Str::after((string) $waiting['approveUrl'], '/admin/money/'), [], $this->bob)->assertStatus(303)->assertSessionHasNoErrors();
        // Two have agreed, and the 48 hours run: nobody sees the whole number before it is needed.
        expect($first())->toMatchArray(['status' => 'approved', 'accountUrl' => null, 'paidUrl' => null, 'asks' => 'failed']);

        $this->clock->advance('48 hours');
        expect($first())->toMatchArray(['accountUrl' => "/admin/money/wallet-payouts/{$row->id}/account", 'paidUrl' => "/admin/money/wallet-payouts/{$row->id}/paid"]);
        ($this->press)("wallet-payouts/{$row->id}/paid", ['reference' => 'BEFTN 4711'])->assertStatus(303)->assertSessionHasNoErrors();
        $page = ($this->see)('wallet-payouts', 'wallet-payouts');
        expect($page['open']['rows'])->toBe([])->and($page['payouts']['data'][0])->toMatchArray(['status' => 'paid', 'reference' => 'BEFTN 4711', 'accountUrl' => null, 'asks' => 'returned']);
    });

    it('gives the whole account number for one payout after the PIN, to whoever pays it now, and writes down who read it', function (): void {
        Pay::wallet($this->user->id, 120);
        $row = app(AskWalletPayout::class)->handle($this->user, 120, new PayoutAccount('Rahima Begum', 'Sample Bank', 'Mirpur', '1234567890123'))[0];
        $read = function (?User $who = null, ?string $id = null, bool $stepUp = true) use ($row): TestResponse {
            Back::signIn($who ?? $this->ann, $stepUp);

            return $this->postJson('/admin/money/wallet-payouts/'.($id ?? $row->id).'/account');
        };
        $list = fn (): string => (string) json_encode(($this->see)('wallet-payouts', 'wallet-payouts'));
        $read()->assertStatus(409)->assertJsonPath('code', 'nothing_waits');
        app(DecideApproval::class)->handle($this->bob, app(DecideWalletPayout::class)->ask($this->ann, $row->id, 'pay', 'The name on the account is right.')->id, true);
        $read()->assertStatus(409)->assertJsonPath('code', 'payout_too_early');
        $this->clock->advance('48 hours');
        expect($read(stepUp: false)->assertJsonPath('code', 'step_up_required')->getContent())->not->toContain('567890')
            ->and(AccessFixtures::audits('wallet_payout.account_read'))->toHaveCount(0);

        $answer = $read()->assertOk()->assertExactJson(['bank' => 'Sample Bank', 'branch' => 'Mirpur', 'number' => '1234567890123']);
        expect($answer->headers->get('Cache-Control'))->toContain('no-store')->and(AccessFixtures::audits('wallet_payout.account_read'))->toHaveCount(1)
            ->and($list())->toContain('0123')->not->toContain('567890')->not->toContain('Mirpur')->and(Back::written())->not->toContain('567890');

        expect($read(OfficeFixtures::office(['OPS'], 'Cem Office'))->status())->toBe(403)->and($read(id: (string) Str::uuid7())->status())->toBe(404);
        Pay::samePhone($this->bob, $this->user);
        $read($this->bob)->assertStatus(409)->assertJsonPath('code', 'own_money');
        app(DecideWalletPayout::class)->paid($this->ann, $row->id, 'BEFTN 4711');
        $read()->assertStatus(409)->assertJsonPath('code', 'nothing_waits');
        expect(AccessFixtures::audits('wallet_payout.account_read'))->toHaveCount(1);
    });

    it('has no button for the own side', function (): void {
        Pay::wallet($this->user->id, 120);
        app(AskWalletPayout::class)->handle($this->user, 120, new PayoutAccount('Rahima Begum', 'Sample Bank', 'Mirpur', '1234567890123'));
        Pay::samePhone($this->ann, $this->user);
        expect(($this->see)('wallet-payouts', 'wallet-payouts')['open']['rows'][0])->toMatchArray(['whyNot' => 'own_side', 'askUrl' => null, 'refuseUrl' => null, 'paidUrl' => null, 'accountUrl' => null, 'panelUrl' => null]);
    });

    it('asks for the PIN, says 404 to an unknown id, and is shut for everybody else, at every door', function (): void {
        $id = (string) Str::uuid7();
        foreach ([
            ["dues/{$id}/waive", $this->note], ["wallets/{$id}/adjust", [...$this->note, 'direction' => 'up', 'taka' => 1]], ["wallet-payouts/{$id}/ask", [...$this->note, 'what' => 'pay']],
            ["wallet-payouts/{$id}/refuse", []], ["wallet-payouts/{$id}/paid", ['reference' => 'BEFTN 4711']], ["wallet-payouts/{$id}/panel", [...$this->note, 'arrived' => true]],
        ] as [$path, $data]) {
            expect(($this->press)($path, $data)->status())->toBe(404, $path);
            ($this->press)($path, $data, stepUp: false)->assertSessionHas('auth_problem.code', 'step_up_required');
            expect(($this->press)($path, $data, OfficeFixtures::office(['OPS'], 'Cem Office'))->status())->toBe(403, $path);
        }
    });
});

it('finds every list by an index, and asks the database as often for one row as for many', function (string $list): void {
    ($this->intoWallet)();
    $next = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctorId, '2027-01-18 09:00'));
    Pay::paid($this->user, $next->id, shown: 500);
    $see = [
        'the dues of a person' => fn () => ($this->open)("/app/people/{$this->person->id}/dues", 'patient/payments/dues'),
        'my dues' => fn () => ($this->mobile)('get', '/me/dues')->assertOk(),
        'the open dues of finance' => function (): void {
            Back::signIn($this->ann, stepUp: false);
            Back::page('/admin/money/dues', 'admin/money/dues');
        },
        'the payouts of finance' => function (): void {
            Back::signIn($this->ann, stepUp: false);
            Back::page('/admin/money/wallet-payouts', 'admin/money/wallet-payouts');
        },
        'the wallet' => fn () => ($this->wallet)(),
    ][$list];
    $table = str_contains($list, 'payouts') || $list === 'the wallet' ? 'wallet_payouts' : 'patient_dues';
    $count = function () use ($see): array {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $see();
        DB::disableQueryLog();

        return DB::getQueryLog();
    };
    Pay::pass($next->refresh(), 700);
    Pay::wallet($this->user->id, 50);
    // One row of each kind, then four: no question to the database may come once per row. What waits to be sent since the money moved goes first.
    $see();
    WalletPayout::factory()->create();
    WalletPayout::factory()->refused()->create(['user_id' => $this->user->id]);
    $howOften = static fn (array $asked): array => array_count_values(array_column($asked, 'query'));
    $one = $howOften($count());
    for ($i = 0; $i < 3; $i++) {
        PatientDue::factory()->create(['person_id' => $this->person->id, 'payer_user_id' => $this->user->id, 'amount_taka' => 10]);
        // One of somebody else that waits, and an own one that has ended: of these only one may be open.
        WalletPayout::factory()->create();
        WalletPayout::factory()->refused()->create(['user_id' => $this->user->id]);
    }
    $asked = $count();
    expect(array_keys(array_filter($howOften($asked), static fn (int $times, string $sql): bool => $times > max(1, $one[$sql] ?? 0), ARRAY_FILTER_USE_BOTH)))->toBe([]);
    foreach ($asked as $query) {
        if (preg_match('/^select .* from "'.$table.'"/', $query['query']) === 1 && str_contains($query['query'], 'order by')) {
            expect(IndexPlan::of($query['query'], $query['bindings']))->toMatch('/(patient_dues|wallet_payouts)_\w+/')->not->toContain('Seq Scan on '.$table);
        }
    }
})->with(['the dues of a person', 'my dues', 'the open dues of finance', 'the payouts of finance', 'the wallet']);

it('shows the same first dues of one moment each time, in the order of their ids', function (): void {
    $ids = array_map(static fn (int $n): string => sprintf('01980000-0000-7000-8000-%012d', $n), range(1, 25));
    foreach (array_reverse($ids) as $id) {
        PatientDue::factory()->create(['id' => $id, 'person_id' => $this->person->id, 'payer_user_id' => $this->user->id, 'amount_taka' => 10, 'created_at' => '2027-01-01 06:00:00+00']);
    }

    expect(array_column(app(WalletPages::class)->facts($this->user)['dues'], 'id'))->toBe(array_slice($ids, 0, 20));
});
