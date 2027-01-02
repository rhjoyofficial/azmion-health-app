<?php

declare(strict_types=1);

use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Payouts\ItemFailed;
use App\Modules\Payments\Actions\Payouts\PayItem;
use App\Modules\Payments\Actions\Payouts\StopPayouts;
use App\Modules\Payments\Http\Support\WaitingRows;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\PayoutHold;
use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Models\PayoutRun;
use App\Modules\Payments\Models\WithdrawalRequest;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\DoctorMoneyPagesContract;
use Tests\Support\IndexPlan;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;
use Tests\Support\RefundFixtures as Back;

/*
 * The finance pages about the money of doctors (plan-WP-13 decisions 38 to 40): the requests, the batches and the stopped payouts, each as a
 * real request. The whole number of an account stands only on the page of a batch, for who pays it, and each look is written down.
 */

const PAY13C_NOTE = 'Spoke to the doctor today.';

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Queue::fake();
    [$this->ann, $this->ben, $this->admin] = [OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['FIN'], 'Ben Office'), OfficeFixtures::office(['ADM'], 'Ada Admin')];
    $this->doctor = Earn::doctor(3000);
    $this->page = function (string $url, string $component, ?User $by = null): array {
        app()->forgetScopedInstances();
        Back::signIn($by ?? $this->ann);
        $page = json_decode((string) json_encode(OfficeFixtures::visit($url)->assertOk()->viewData('page')), true);
        expect($page['component'])->toBe($component)->and(DoctorMoneyPagesContract::mismatches($component, $page['props']))->toBe([]);

        return $page['props'];
    };
    $this->requests = fn (?User $by = null): array => ($this->page)('/admin/money/withdrawals', 'admin/money/withdrawals', $by);
    $this->batch = fn (PayoutRun|string $run, ?User $by = null): array => ($this->page)('/admin/money/batches/'.(is_string($run) ? $run : $run->id), 'admin/money/batch', $by);
    $this->press = function (string $path, array $data = [], ?User $by = null): TestResponse {
        app()->forgetScopedInstances();
        Back::signIn($by ?? $this->ann);

        return Back::write("/admin/money/{$path}", $data, '/admin/money/withdrawals');
    };
    $this->said = function (TestResponse $answer, string $toast): void {
        $answer->assertStatus(303)->assertSessionHasNoErrors();
        expect((string) json_encode(session()->all(), JSON_UNESCAPED_UNICODE))->toContain(Words::get("money_office.toast.{$toast}"));
    };
    $this->refused = fn (TestResponse $answer): string => (string) (PeopleFixtures::errors($answer->assertStatus(303))['form'] ?? '');
});

/** @return list<array{0: string, 1: array<string, mixed>}> every write of these pages, with a body that could be right */
function pay13c_writes(): array
{
    $id = (string) Str::uuid7();
    $note = ['note' => PAY13C_NOTE];

    return [["withdrawals/{$id}/decide", ['agrees' => true]], ["payout-holds/{$id}", $note], ["last-payouts/{$id}", $note], ["payout-holds/{$id}/lift", $note], ["batches/{$id}/approve", []], ["batches/{$id}/cancel", []],
        ["batches/{$id}/items/{$id}/paid", ['reference' => 'BANK-1']], ["batches/{$id}/items/{$id}/failed", $note], ["batches/{$id}/items/{$id}/returned", $note]];
}

describe('every door', function (): void {
    it('says 404 for an id that is not there', function (): void {
        foreach (pay13c_writes() as [$path, $data]) {
            expect(($this->press)($path, $data)->status())->toBe(404, $path);
        }
    });

    it('asks for the PIN, and is shut for the office', function (): void {
        $office = OfficeFixtures::office(['OPS'], 'Cem Office');
        foreach ([...pay13c_writes(), ['batches', ['request_ids' => [(string) Str::uuid7()], 'scheduled_for' => '2027-01-18']]] as [$path, $data]) {
            Back::signIn($this->ann, stepUp: false);
            Back::write("/admin/money/{$path}", $data)->assertSessionHas('auth_problem.code', 'step_up_required');
            expect(($this->press)($path, $data, $office)->status())->toBeIn([403, 404], $path);
        }
    });

    it('takes an item only at the address of its own batch', function (): void {
        $item = Earn::sent($this->ann, $this->ben, Earn::approved($this->ann, $this->doctor, 1000));
        $other = PayoutRun::factory()->create();

        expect(($this->press)("batches/{$other->id}/items/{$item->id}/paid", ['reference' => 'BANK-1'])->status())->toBe(404)->and($item->refresh()->status)->toBe('pending');
    });
});

describe('the requests', function (): void {
    it('shows the oldest first, with the name on the account beside the name of the doctor, and no whole number', function (): void {
        $first = Earn::ask($this->doctor, 2000);
        $this->clock->advance('1 minute');
        $second = Earn::ask(Earn::doctor(1500), 1500);
        $props = ($this->requests)();

        expect(array_column($props['requests']['data'], 'id'))->toBe([$first->id, $second->id])
            ->and($props['requests']['data'][0])->toMatchArray(['amountTaka' => 2000, 'readyTaka' => 3000, 'problem' => null, 'isOwnSide' => false,
                'account' => ['method' => 'bank', 'holder' => 'Dr Test', 'provider' => 'City Bank', 'branch' => 'Dhanmondi', 'last4' => '0123'],
                'decideUrl' => "/admin/money/withdrawals/{$first->id}/decide", 'stopUrl' => "/admin/money/payout-holds/{$this->doctor}"])
            ->and($props)->toMatchArray(['approved' => ['rows' => [], 'hasMore' => false], 'holds' => ['rows' => [], 'hasMore' => false], 'batchUrl' => '/admin/money/batches', 'today' => '2027-01-15'])
            ->and((string) json_encode($props))->not->toContain(Earn::NUMBER);
    });

    it('pages the requests', function (): void {
        foreach (range(1, 3) as $_) {
            Earn::ask(Earn::doctor(1000), 1000);
        }
        $props = ($this->page)('/admin/money/withdrawals?limit=2', 'admin/money/withdrawals');

        expect($props['requests']['data'])->toHaveCount(2)->and($props['requests']['meta']['next_cursor'] ?? null)->not->toBeNull();
    });

    it('asks the same small number of questions for one request and for five', function (): void {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            ($this->requests)();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        Earn::ask($this->doctor, 1000);
        $one = $count();
        foreach (range(1, 4) as $_) {
            Earn::ask(Earn::doctor(1000), 1000);
        }

        expect($count())->toBeLessThanOrEqual($one);
        // And the same for the doctors who have left.
        DB::table('doctors')->where('id', Earn::doctor(1000))->update(['status' => 'left', 'is_bookable' => false]);
        $one = $count();
        foreach (range(1, 3) as $_) {
            DB::table('doctors')->where('id', Earn::doctor(1000))->update(['status' => 'left', 'is_bookable' => false]);
        }

        expect($count())->toBeLessThanOrEqual($one);
    });

    it('agrees, and it is ready for a batch', function (): void {
        $request = Earn::ask($this->doctor, 2000);
        ($this->said)(($this->press)("withdrawals/{$request->id}/decide", ['agrees' => true]), 'withdrawal_agreed');
        $props = ($this->requests)();

        expect(Earn::status($request))->toBe('approved')->and($props['requests']['data'])->toBe([])->and(array_column($props['approved']['rows'], 'id'))->toBe([$request->id]);
    });

    it('sends it back with a reason, and never without one', function (): void {
        $request = Earn::ask($this->doctor, 2000);
        $errors = PeopleFixtures::errors(($this->press)("withdrawals/{$request->id}/decide", ['agrees' => false])->assertRedirect());
        expect($errors)->toHaveKey('note')->and(Earn::status($request))->toBe('requested');

        ($this->said)(($this->press)("withdrawals/{$request->id}/decide", ['agrees' => false, 'note' => 'The name is not yours.']), 'withdrawal_refused');
        expect($request->refresh()->only(['status', 'reject_reason']))->toBe(['status' => 'rejected', 'reject_reason' => 'The name is not yours.']);
    });

    it('says that a request went back because the money is gone', function (): void {
        $request = Earn::ask($this->doctor, 3000);
        Earn::ready($this->doctor, -500);

        ($this->said)(($this->press)("withdrawals/{$request->id}/decide", ['agrees' => true]), 'withdrawal_not_covered');
        expect(Earn::status($request))->toBe('rejected');
    });

    it('shows a doctor who owes us among the others', function (): void {
        Earn::ask($this->doctor, 2000);
        $this->clock->advance('1 minute');
        Earn::ask(Earn::doctor(1500), 1500);
        Earn::ready($this->doctor, -3600);

        expect(array_map(static fn (array $row): array => [$row['amountTaka'], $row['readyTaka'], $row['problem']], ($this->requests)()['requests']['data']))
            ->toBe([[2000, -600, 'payout_below_zero'], [1500, 1500, null]]);
    });

    it('has no button for the own money, and refuses the press', function (): void {
        $request = Earn::ask($this->doctor, 2000);
        Pay::samePhone($this->ann, Earn::login($this->doctor));
        expect(($this->requests)()['requests']['data'][0])->toMatchArray(['isOwnSide' => true, 'decideUrl' => null, 'stopUrl' => null])
            ->and(($this->refused)(($this->press)("withdrawals/{$request->id}/decide", ['agrees' => true])))->toBe(Words::get('payment_errors.own_money'))
            ->and(Earn::status($request))->toBe('requested');
    });

    it('says why a doctor cannot be paid now', function (string $problem, Closure $happens): void {
        Earn::approved($this->ann, $this->doctor, 2000);
        $happens($this->doctor);

        expect(($this->requests)()['approved']['rows'][0]['problem'])->toBe($problem);
    })->with([
        ['payout_on_hold', fn (string $doctor) => PayoutHold::factory()->create(['doctor_id' => $doctor])],
        ['payout_account_new', fn (string $doctor) => Earn::account($doctor, daysAgo: 1)],
        ['payout_no_account', fn (string $doctor) => DB::table('doctors')->where('id', $doctor)->update(['payout_account_enc' => null])],
        ['payout_below_zero', fn (string $doctor) => Earn::ready($doctor, -1001)],
    ]);
});

describe('a doctor who has left', function (): void {
    beforeEach(function (): void {
        DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'left', 'is_bookable' => false]);
        $this->left = fn (?User $by = null): array => ($this->requests)($by)['left'];
    });

    it('stands there with what is ready until it is paid out, and nobody else does', function (): void {
        Earn::doctor(1500);
        $row = ($this->left)()['rows'][0];
        expect(($this->left)()['rows'])->toHaveCount(1)->and($row)->toMatchArray(['id' => $this->doctor, 'readyTaka' => 3000, 'waitingTaka' => 0, 'problem' => null, 'isAsked' => false,
            'askUrl' => "/admin/money/last-payouts/{$this->doctor}"])->and((string) json_encode($row))->not->toContain(Earn::NUMBER)
            ->and(($this->left)($this->admin)['rows'][0]['askUrl'])->toBeNull();

        ($this->said)(($this->press)("last-payouts/{$this->doctor}", ['note' => PAY13C_NOTE]), 'waits');
        expect(($this->left)()['rows'][0])->toMatchArray(['isAsked' => true, 'askUrl' => null]);

        app()->forgetScopedInstances();
        app(DecideApproval::class)->handle($this->ben, MoneyApproval::query()->sole()->id, true);
        expect(($this->left)()['rows'])->toBe([])->and(($this->requests)()['approved']['rows'])->toHaveCount(1);
    });

    it('gets another account from one person with a reason, and the second person sees which one', function (): void {
        $row = ($this->left)()['rows'][0];
        expect($row)->toMatchArray(['isAccountAsked' => false, 'changeAccountUrl' => "/admin/money/left-doctors/{$this->doctor}/account"])->and(($this->left)($this->admin)['rows'][0]['changeAccountUrl'])->toBeNull();

        $typed = ['method' => 'bank', 'holder' => 'Dr Test', 'provider' => 'Other Bank', 'branch' => 'Mirpur', 'number' => '9999 9888 88777', 'note' => 'The doctor came in and showed the NID card.'];
        ($this->said)(($this->press)("left-doctors/{$this->doctor}/account", $typed), 'waits');
        expect((string) json_encode(session()->all()))->not->toContain('88777')->not->toContain('Other Bank')
            ->and(($this->left)()['rows'][0])->toMatchArray(['isAccountAsked' => true, 'changeAccountUrl' => null]);

        Back::signIn($this->ben);
        $waits = Back::page('/admin/money', 'admin/money/index')['waiting']['rows'][0];
        expect($waits)->toMatchArray(['asks' => 'left_account', 'amountTaka' => null, 'whose' => $row['doctorName'], 'note' => $typed['note'],
            'account' => ['method' => 'bank', 'holder' => 'Dr Test', 'provider' => 'Other Bank', 'branch' => 'Mirpur', 'last4' => '8777']]);
        $id = MoneyApproval::query()->sole()->id;
        $url = "/admin/money/approvals/{$id}/account";
        $list = function (User $by): array {
            app()->forgetScopedInstances();
            Back::signIn($by);

            return Back::page('/admin/money', 'admin/money/index')['waiting']['rows'][0];
        };
        expect($waits['accountUrl'])->toBe($url)->and((string) json_encode($waits))->not->toContain('9999988888777')->and($list($this->admin)['accountUrl'])->toBe($url);

        // The whole number: with the PIN, one at a time.
        $look = function (bool $stepUp) use ($url): TestResponse {
            app()->forgetScopedInstances();
            Back::signIn($this->ben, stepUp: $stepUp);

            return $this->postJson($url);
        };
        expect($look(false)->json('code'))->toBe('step_up_required');
        $whole = $look(true)->assertOk();
        expect($whole->json('number'))->toBe('9999988888777')->and((string) $whole->headers->get('Cache-Control'))->toContain('no-store')->and(Back::written())->not->toContain('9999988888777');

        // Whoever may not answer sees that something waits, and nothing of the account: the text in the row is not even opened.
        DB::table('doctors')->where('id', $this->doctor)->update(['phone_changed_by' => $this->admin->id, 'phone_changed_at' => '2026-11-01 05:00:00+00']);
        expect($list($this->admin))->toMatchArray(['asks' => 'left_account', 'account' => null, 'accountUrl' => null, 'approveUrl' => null, 'refuseUrl' => null, 'whyNot' => 'recovered']);
        DB::table('doctors')->where('id', $this->doctor)->update(['phone_changed_by' => null, 'phone_changed_at' => null]);

        ($this->press)("approvals/{$id}/approve", [], $this->ben)->assertSessionHasNoErrors();
        expect(($this->left)()['rows'][0])->toMatchArray(['problem' => 'payout_account_new', 'isAccountAsked' => false])->and(($this->left)()['rows'][0]['account']['last4'])->toBe('8777');
    });

    it('does not open the account of a waiting question for somebody of the side of the doctor, or without the right', function (): void {
        ($this->press)("left-doctors/{$this->doctor}/account", ['method' => 'bank', 'holder' => 'Dr Test', 'provider' => 'Other Bank', 'branch' => 'Mirpur', 'number' => '9999988888777', 'note' => PAY13C_NOTE]);
        // A text nobody can open: whoever may read it gets an error, the others never touch it.
        DB::statement('ALTER TABLE money_approvals DISABLE TRIGGER money_approvals_account_guard');
        DB::table('money_approvals')->update(['account_enc' => 'broken']);
        Pay::samePhone($this->ben, Earn::login($this->doctor));

        foreach ([$this->ben, OfficeFixtures::office(['CE'], 'Cara Content')] as $viewer) {
            app()->forgetScopedInstances();
            foreach (app(WaitingRows::class)->list($viewer)['rows'] as $row) {
                expect($row)->toMatchArray(['asks' => 'left_account', 'account' => null, 'accountUrl' => null, 'approveUrl' => null]);
            }
        }
        expect(fn () => app(WaitingRows::class)->list($this->admin))->toThrow(DecryptException::class);
    });

    it('says why the account cannot be changed now', function (string $problem, Closure $happens): void {
        $happens->call($this);

        expect(($this->left)()['rows'][0])->toMatchArray(['accountProblem' => $problem, 'changeAccountUrl' => null]);
    })->with([
        'the viewer moved the number' => ['hold_own_recovery', function (): void {
            DB::table('doctors')->where('id', $this->doctor)->update(['phone_changed_by' => $this->ann->id, 'phone_changed_at' => '2026-11-01 05:00:00+00']);
        }],
        'the number is new' => ['left_account_phone_new', function (): void {
            DB::table('doctors')->where('id', $this->doctor)->update(['phone_changed_by' => $this->admin->id, 'phone_changed_at' => $this->clock->now()]);
        }],
        'the payouts are stopped' => ['payout_on_hold', function (): void {
            app(StopPayouts::class)->afterRecovery($this->doctor);
        }],
    ]);

    it('refuses an account that is not whole, and a change without a reason', function (array $change, string $field): void {
        $typed = [...['method' => 'bank', 'holder' => 'Dr Test', 'provider' => 'Other Bank', 'branch' => 'Mirpur', 'number' => '9999988888777', 'note' => PAY13C_NOTE], ...$change];
        $answer = ($this->press)("left-doctors/{$this->doctor}/account", $typed);

        expect(PeopleFixtures::errors($answer->assertRedirect()))->toHaveKey($field)->and(MoneyApproval::query()->exists())->toBeFalse()
            ->and((string) json_encode(session()->all()))->not->toContain('9999988888777');
    })->with([
        'a number with letters' => [['number' => '12AB'], 'number'],
        'no branch' => [['branch' => ''], 'branch'],
        'a wallet nobody knows' => [['method' => 'mfs', 'provider' => 'rocket', 'branch' => null, 'number' => '01711000000'], 'provider'],
        'no reason' => [['note' => 'short'], 'note'],
    ]);

    it('says why it cannot be sent now', function (string $problem, Closure $happens): void {
        $happens($this->doctor);

        expect(($this->left)()['rows'][0])->toMatchArray(['problem' => $problem, 'askUrl' => null]);
    })->with([
        ['last_payout_too_small', fn (string $doctor) => Earn::ready($doctor, -2001)],
        ['payout_on_hold', fn (string $doctor) => PayoutHold::factory()->create(['doctor_id' => $doctor])],
        ['payout_account_new', fn (string $doctor) => Earn::account($doctor, daysAgo: 1)],
    ]);
});

describe('the batches', function (): void {
    it('is made by one and approved by another, and each step says who', function (): void {
        $request = Earn::approved($this->ann, $this->doctor, 2000);
        $answer = ($this->press)('batches', ['request_ids' => [$request->id], 'scheduled_for' => '2027-01-18']);
        $run = PayoutRun::query()->sole();
        $answer->assertRedirect("/admin/money/batches/{$run->id}");

        $props = ($this->batch)($run);
        expect($props['batch'])->toMatchArray(['status' => 'draft', 'totalTaka' => 2000, 'itemsCount' => 1, 'scheduledFor' => '2027-01-18', 'madeBy' => 'Ann Office', 'approvedBy' => null])
            ->and($props)->toMatchArray(['isMaker' => true, 'approveUrl' => null, 'cancelUrl' => "/admin/money/batches/{$run->id}/cancel"])
            ->and($props['items'][0])->toMatchArray(['paidUrl' => null, 'failedUrl' => null, 'returnedUrl' => null]);
        expect(($this->refused)(($this->press)("batches/{$run->id}/approve")))->toBe(Words::get('payment_errors.batch_same_person'));

        expect(($this->batch)($run, $this->ben))->toMatchArray(['isMaker' => false, 'approveUrl' => "/admin/money/batches/{$run->id}/approve"]);
        ($this->said)(($this->press)("batches/{$run->id}/approve", [], $this->ben), 'batch_approved');
        expect(($this->batch)($run)['batch'])->toMatchArray(['status' => 'approved', 'approvedBy' => 'Ben Office']);

        $list = ($this->page)('/admin/money/batches', 'admin/money/batches')['batches']['data'];
        expect($list)->toHaveCount(1)->and($list[0])->toMatchArray(['status' => 'approved', 'totalTaka' => 2000, 'itemsCount' => 1, 'url' => "/admin/money/batches/{$run->id}"]);
    });

    it('refuses a day that is over, no request, and too many of them', function (array $change, string $field): void {
        $request = Earn::approved($this->ann, $this->doctor, 2000);
        $errors = PeopleFixtures::errors(($this->press)('batches', ['request_ids' => [$request->id], 'scheduled_for' => '2027-01-18', ...$change])->assertRedirect());

        expect($errors)->toHaveKey($field)->and(PayoutRun::query()->exists())->toBeFalse();
    })->with([
        [['scheduled_for' => '2027-01-14'], 'scheduled_for'], [['scheduled_for' => 'soon'], 'scheduled_for'], [['request_ids' => []], 'request_ids'],
        [['request_ids' => ['x']], 'request_ids.0'], [fn () => ['request_ids' => array_map(static fn (): string => (string) Str::uuid7(), range(1, 201))], 'request_ids'],
    ]);

    it('is dropped as long as nobody has approved it', function (): void {
        $run = Earn::batch($this->ann, $request = Earn::approved($this->ann, $this->doctor, 2000));
        ($this->said)(($this->press)("batches/{$run->id}/cancel"), 'batch_cancelled');

        expect($run->refresh()->status)->toBe('cancelled')->and(Earn::status($request))->toBe('approved')->and(($this->batch)($run))->toMatchArray(['items' => [], 'approveUrl' => null, 'cancelUrl' => null]);
    });

    it('gives the whole number to who pays it, one at a time, writes each look down and keeps it nowhere', function (): void {
        $item = Earn::sent($this->ann, $this->ben, Earn::approved($this->ann, $this->doctor, 2000));
        $looks = fn (): int => DB::table('audit_logs')->where('action', 'payout_item.account_read')->where('subject_id', $item->id)->count();
        $page = ($this->batch)($item->payout_run_id);
        $url = "/admin/money/batches/{$item->payout_run_id}/items/{$item->id}/account";
        expect($page['items'][0])->toMatchArray(['accountUrl' => $url, 'last4' => '0123'])->and((string) json_encode($page))->not->toContain(Earn::NUMBER)
            ->and(($this->batch)($item->payout_run_id, $this->admin)['items'][0])->toMatchArray(['accountUrl' => null, 'paidUrl' => null])->and($looks())->toBe(0);

        $look = function (?User $by = null, bool $stepUp = true) use ($url): TestResponse {
            app()->forgetScopedInstances();
            Back::signIn($by ?? $this->ann, stepUp: $stepUp);

            return $this->postJson($url);
        };
        expect($look(stepUp: false)->json('code'))->toBe('step_up_required')->and($look($this->admin)->status())->toBeIn([403, 404])->and($looks())->toBe(0);
        $answer = $look()->assertOk();
        expect($answer->json('number'))->toBe(Earn::NUMBER)->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store')
            ->and($looks())->toBe(1)->and(Back::written())->not->toContain(Earn::NUMBER);

        ($this->press)("batches/{$item->payout_run_id}/items/{$item->id}/paid", ['reference' => 'BANK-1']);
        expect($look()->assertStatus(409)->json('code'))->toBe('item_moved')->and(($this->batch)($item->payout_run_id)['items'][0]['accountUrl'])->toBeNull();
    });

    it('marks a line as sent, once, with the number of the transfer', function (): void {
        $item = Earn::sent($this->ann, $this->ben, Earn::approved($this->ann, $this->doctor, 2000));
        $url = ($this->batch)($item->payout_run_id)['items'][0]['paidUrl'];
        expect($url)->toBe("/admin/money/batches/{$item->payout_run_id}/items/{$item->id}/paid");
        $path = Str::after($url, '/admin/money/');
        expect(PeopleFixtures::errors(($this->press)($path, ['reference' => ' '])))->toHaveKey('reference');

        ($this->said)(($this->press)($path, ['reference' => 'BANK-77']), 'item_paid');
        expect(($this->refused)(($this->press)($path, ['reference' => 'BANK-78'])))->toBe(Words::get('payment_errors.item_moved'))
            ->and(($this->batch)($item->payout_run_id)['items'][0])->toMatchArray(['status' => 'paid', 'reference' => 'BANK-77', 'paidUrl' => null, 'failedUrl' => null, 'waitsSince' => null,
                'returnedUrl' => "/admin/money/batches/{$item->payout_run_id}/items/{$item->id}/returned"]);
    });

    it('lets a line fail with a second person, who reads the name of the doctor on the first page', function (): void {
        $item = Earn::sent($this->ann, $this->ben, Earn::approved($this->ann, $this->doctor, 2000));
        $name = ($this->batch)($item->payout_run_id)['items'][0]['doctorName'];
        ($this->said)(($this->press)("batches/{$item->payout_run_id}/items/{$item->id}/failed", ['note' => 'The bank refused the number.']), 'waits');
        $asked = MoneyApproval::query()->where('kind', ItemFailed::KIND)->sole();
        $line = ($this->batch)($item->payout_run_id)['items'][0];
        expect($line)->toMatchArray(['waitsSince' => $asked->created_at->toIso8601ZuluString(), 'failedUrl' => null, 'returnedUrl' => null])
            ->and($line['paidUrl'])->not->toBeNull();

        Back::signIn($this->ben);
        $row = Back::page('/admin/money', 'admin/money/index')['waiting']['rows'][0];
        expect($row)->toMatchArray(['asks' => 'item_failed', 'amountTaka' => 2000, 'whose' => $name, 'note' => 'The bank refused the number.', 'askedBy' => 'Ann Office', 'paymentUrl' => null,
            'approveUrl' => "/admin/money/approvals/{$asked->id}/approve", 'whyNot' => null]);
        ($this->press)("approvals/{$asked->id}/approve", [], $this->ben)->assertSessionHasNoErrors();

        expect($item->refresh()->status)->toBe('failed')->and(Earn::books($this->doctor))->toBe([0, 3000, 0]);
    });

    it('has no button in a batch with the own money, and says so', function (): void {
        $run = Earn::batch($this->ann, Earn::approved($this->ann, $this->doctor, 2000));
        Pay::samePhone($this->ben, Earn::login($this->doctor));

        expect(($this->batch)($run, $this->ben))->toMatchArray(['isOwnSide' => true, 'approveUrl' => null, 'cancelUrl' => null]);
    });

    it('says at a line what happened to the doctor since the approval, until it is marked', function (string $notice, Closure $happens): void {
        $item = Earn::sent($this->ann, $this->ben, Earn::approved($this->ann, $this->doctor, 2000));
        $notices = fn (): array => ($this->batch)($item->payout_run_id)['items'][0]['notices'];
        expect($notices())->toBe([]);
        $happens($this->doctor);
        expect($notices())->toBe([$notice]);

        app()->forgetScopedInstances();
        app(PayItem::class)->handle($this->ann, $item->id, 'BANK-1');
        expect($notices())->toBe([]);
    })->with([
        'the payouts were stopped' => ['payouts_stopped', fn (string $doctor) => PayoutHold::factory()->create(['doctor_id' => $doctor])],
        'another account' => ['account_changed', fn (string $doctor) => Earn::account($doctor, '9999999999', daysAgo: 0)],
        'a refund took more than was left' => ['below_zero', fn (string $doctor) => Earn::ready($doctor, -5000)],
    ]);

    it('says in a draft that it has to be made anew after a change of the account, and nothing when the same account was typed again', function (): void {
        $run = Earn::batch($this->ann, Earn::approved($this->ann, $this->doctor, 2000));
        Earn::account($this->doctor, daysAgo: 0);
        expect(($this->batch)($run)['items'][0]['notices'])->toBe([]);

        Earn::account($this->doctor, '9999999999', daysAgo: 0);
        expect(($this->batch)($run)['items'][0]['notices'])->toBe(['make_anew']);
    });
});

describe('the stopped payouts', function (): void {
    it('is stopped by one and goes on with two', function (): void {
        Earn::ask($this->doctor, 2000);
        ($this->said)(($this->press)("payout-holds/{$this->doctor}", ['note' => 'A strange call about the account.']), 'payouts_stopped');
        $props = ($this->requests)();
        expect($props['requests']['data'][0])->toMatchArray(['problem' => 'payout_on_hold', 'stopUrl' => null])
            ->and($props['holds']['rows'][0])->toMatchArray(['reason' => 'by_hand', 'openedBy' => 'Ann Office', 'isAsked' => false, 'liftUrl' => "/admin/money/payout-holds/{$this->doctor}/lift"]);

        ($this->said)(($this->press)("payout-holds/{$this->doctor}/lift", ['note' => PAY13C_NOTE]), 'waits');
        expect(($this->requests)()['holds']['rows'][0])->toMatchArray(['isAsked' => true, 'liftUrl' => null]);

        $asked = MoneyApproval::query()->sole();
        Back::signIn($this->ben);
        expect(Back::page('/admin/money', 'admin/money/index')['waiting']['rows'][0])->toMatchArray(['asks' => 'payout_hold_lift', 'amountTaka' => null, 'whose' => $props['holds']['rows'][0]['doctorName']]);
        ($this->press)("approvals/{$asked->id}/approve", [], $this->ben)->assertSessionHasNoErrors();
        expect(($this->requests)()['holds']['rows'])->toBe([]);
    });

    it('shows an admin the page to stop payouts, without the buttons of finance', function (): void {
        Earn::ask($this->doctor, 2000);

        expect(($this->requests)($this->admin))->toMatchArray(['batchUrl' => null])
            ->and(($this->requests)($this->admin)['requests']['data'][0])->toMatchArray(['decideUrl' => null, 'stopUrl' => "/admin/money/payout-holds/{$this->doctor}"]);
    });
});

it('reads the lists by an index', function (): void {
    Earn::approved($this->ann, $this->doctor, 1000);
    DB::flushQueryLog();
    DB::enableQueryLog();
    ($this->requests)();
    ($this->page)('/admin/money/batches', 'admin/money/batches');
    DB::disableQueryLog();
    $asked = array_filter(DB::getQueryLog(), static fn (array $one): bool => preg_match('/^select .* from "(withdrawal_requests|payout_runs|payout_items|payout_holds|money_approvals)"/is', $one['query']) === 1);

    expect($asked)->not->toBe([]);
    foreach ($asked as $one) {
        expect(IndexPlan::of($one['query'], $one['bindings']))->not->toMatch('/Seq Scan on (withdrawal_requests|payout_runs|payout_items|payout_holds|money_approvals)/', $one['query']);
    }
    expect(WithdrawalRequest::query()->count())->toBe(1)->and(PayoutItem::query()->exists())->toBeFalse();
});
