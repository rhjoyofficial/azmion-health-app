<?php

declare(strict_types=1);

use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Payouts\ApproveBatch;
use App\Modules\Payments\Actions\Payouts\CancelBatch;
use App\Modules\Payments\Actions\Payouts\ItemFailed;
use App\Modules\Payments\Actions\Payouts\LiftPayoutHold;
use App\Modules\Payments\Actions\Payouts\MakeBatch;
use App\Modules\Payments\Actions\Payouts\PayItem;
use App\Modules\Payments\Actions\Withdrawals\AskWithdrawal;
use App\Modules\Payments\Actions\Withdrawals\CancelWithdrawal;
use App\Modules\Payments\Actions\Withdrawals\DecideWithdrawal;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\PayoutHold;
use App\Modules\Payments\Support\PaymentProblem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;

uses(RefreshDatabase::class);

/*
 * Random stories of doctors who take their money out (plan-WP-13 "Proof", the part of the payouts): requests, answers, batches, what the bank
 * does with each item, refunds that take money back in between, and stopped payouts, in any order. After every step each taka is in exactly
 * one place. PAYOUT_STORY_SEED=<seed> plays one again, PAYOUT_STORIES says how many. The way of the money to the doctor is in MoneyStoriesTest.
 */

const PAY13_PAYOUT_STEPS = 40;

/** One story. */
final class Pay13PayoutStory
{
    /** @var list<string> */
    public array $said = [];

    private readonly Randomizer $dice;

    /** @var array<string, int> by doctor: what they earned, less what refunds took */
    private array $earned = [];

    public function __construct(public readonly int $seed)
    {
        $this->dice = new Randomizer(new Mt19937($seed));
    }

    public function play(object $test): void
    {
        $staff = [OfficeFixtures::office(['FIN'], 'Finance One'), OfficeFixtures::office(['FIN'], 'Finance Two'), OfficeFixtures::office(['ADM'], 'Admin Three')];
        foreach (range(1, 3) as $ignored) {
            $taka = $this->number(800, 6000);
            $this->earned[Earn::doctor($taka)] = $taka;
        }
        $did = 0;
        for ($step = 0; $step < PAY13_PAYOUT_STEPS; $step++) {
            $what = $this->one(['earn', 'refund', 'ask', 'ask', 'ask', 'agree', 'agree', 'agree', 'refuse', 'giveUp', 'batch', 'batch', 'batch', 'approve', 'approve', 'drop', 'paid', 'paid', 'failed', 'answer', 'answer', 'stop', 'days']);
            $this->said[] = $what;
            app()->forgetScopedInstances();
            $problem = $this->{$what}($this->one($staff), $test);
            $problem === null ? $did++ : $this->said[] = "({$problem})";
            $this->isRight();
        }
        expect($did)->toBeGreaterThan(5, "story {$this->seed}: hardly anything happened");
    }

    private function earn(): ?string
    {
        [$doctor, $taka] = [$this->doctor(), $this->number(1, 3000)];
        Earn::ready($doctor, $taka);
        $this->earned[$doctor] += $taka;

        return null;
    }

    /** What a refund after the release does: it takes from the ready money, below zero if it must. */
    private function refund(): ?string
    {
        [$doctor, $taka] = [$this->doctor(), $this->number(1, 1500)];
        Earn::ready($doctor, -$taka);
        $this->earned[$doctor] -= $taka;

        return null;
    }

    private function ask(): ?string
    {
        return $this->may(fn () => app(AskWithdrawal::class)->handle(Earn::login($this->doctor()), $this->number(500, 4000)));
    }

    private function agree(object $by): ?string
    {
        return $this->with('withdrawal_requests', 'requested', fn (string $id) => app(DecideWithdrawal::class)->approve($by, $id));
    }

    private function refuse(object $by): ?string
    {
        return $this->with('withdrawal_requests', $this->one(['requested', 'approved']), fn (string $id) => app(DecideWithdrawal::class)->reject($by, $id, 'Please look at your account again.'));
    }

    private function giveUp(): ?string
    {
        return $this->with('withdrawal_requests', $this->one(['requested', 'approved', 'in_payout']),
            fn (string $id) => app(CancelWithdrawal::class)->handle(Earn::login((string) DB::table('withdrawal_requests')->where('id', $id)->value('doctor_id')), $id));
    }

    private function batch(object $by): ?string
    {
        $ids = DB::table('withdrawal_requests')->where('status', 'approved')->orderBy('id')->limit($this->number(1, 3))->pluck('id')->map(strval(...))->all();

        return $ids === [] ? 'nothing there' : $this->may(fn () => app(MakeBatch::class)->handle($by, array_values($ids), '2027-03-01'));
    }

    private function approve(object $by): ?string
    {
        return $this->with('payout_runs', 'draft', fn (string $id) => app(ApproveBatch::class)->handle($by, $id));
    }

    private function drop(object $by): ?string
    {
        return $this->with('payout_runs', $this->one(['draft', 'approved']), fn (string $id) => app(CancelBatch::class)->handle($by, $id));
    }

    private function paid(object $by): ?string
    {
        return $this->with('payout_items', 'pending', fn (string $id) => app(PayItem::class)->handle($by, $id, 'BANK-'.$this->number(1, 99999)));
    }

    private function failed(object $by): ?string
    {
        $what = $this->one([ItemFailed::FAILED, ItemFailed::RETURNED]);

        return $this->with('payout_items', $what === ItemFailed::FAILED ? 'pending' : 'paid', fn (string $id) => app(ItemFailed::class)->ask($by, $id, $what, 'The bank says the account is closed.'));
    }

    private function answer(object $by): ?string
    {
        $asked = MoneyApproval::query()->where('status', 'pending')->orderBy('id')->first();

        return $asked === null ? 'nothing there' : $this->may(fn () => app(DecideApproval::class)->handle($by, $asked->id, $this->number(1, 100) <= 70));
    }

    private function stop(object $by): ?string
    {
        $doctor = $this->doctor();
        if (PayoutHold::query()->where('doctor_id', $doctor)->whereNull('lifted_at')->exists()) {
            return $this->may(fn () => app(LiftPayoutHold::class)->ask($by, $doctor, 'We called the doctor on the old number.'));
        }
        PayoutHold::factory()->create(['doctor_id' => $doctor]);

        return null;
    }

    private function days(object $by, object $test): ?string
    {
        $test->clock->advance($this->number(1, 4).' days');

        return null;
    }

    private function isRight(): void
    {
        Pay::commitChecks();
        foreach ($this->earned as $doctor => $earned) {
            $mine = static fn (string $table) => DB::table($table)->where('doctor_id', $doctor);
            $onItsWay = (int) $mine('withdrawal_requests')->whereIn('status', ['approved', 'in_payout'])->sum('amount_taka');
            $gone = (int) $mine('payout_items')->where('status', 'paid')->whereNull('returned_at')->sum('amount_taka');
            $this->same('what is ready', $earned - $onItsWay - $gone, Earn::books($doctor)[1]);
            $this->same('what is on its way', $onItsWay, Earn::books($doctor)[2]);
            $this->same('one open request at most', true, $mine('withdrawal_requests')->whereIn('status', ['requested', 'approved', 'in_payout'])->count() <= 1);
        }
        $balances = Pay::balances();
        $this->same('both sides of the books', $balances[1000] ?? 0, ($balances[2110] ?? 0) + ($balances[2120] ?? 0));
        $this->same('a batch is the sum of its items', [], DB::select('SELECT r.id FROM payout_runs r LEFT JOIN payout_items i ON i.payout_run_id = r.id GROUP BY r.id HAVING r.total_taka <> coalesce(sum(i.amount_taka), 0)'));
        $this->same('a batch is over when its last item is', [], DB::select("SELECT r.id FROM payout_runs r WHERE r.status IN ('approved', 'paid')
            AND (r.status = 'paid') = EXISTS (SELECT 1 FROM payout_items i WHERE i.payout_run_id = r.id AND i.status = 'pending')"));
        $this->same('a request ends as its item does', [], DB::select("SELECT w.id FROM withdrawal_requests w JOIN payout_items i ON i.id = w.payout_item_id
            WHERE (w.status = 'paid') <> (i.status = 'paid')"));
    }

    private function same(string $what, mixed $want, mixed $is): void
    {
        expect($is)->toBe($want, "story {$this->seed}: {$what}. ".implode(', ', $this->said).'. '.json_encode(Pay::balances()));
    }

    /** @param Closure(string): mixed $do */
    private function with(string $table, string $status, Closure $do): ?string
    {
        $ids = DB::table($table)->where('status', $status)->orderBy('id')->pluck('id')->map(strval(...))->all();

        return $ids === [] ? 'nothing there' : $this->may(fn () => $do($this->one(array_values($ids))));
    }

    /** What the app refuses to do changes nothing; everything else that is thrown is a fault. */
    private function may(Closure $do): ?string
    {
        try {
            $do();
        } catch (PaymentProblem $e) {
            return $e->problem;
        } catch (ValidationException) {
            return 'not valid';
        } catch (AuthorizationException) {
            return 'no right';
        }

        return null;
    }

    private function doctor(): string
    {
        return $this->one(array_keys($this->earned));
    }

    private function number(int $from, int $to): int
    {
        return $this->dice->getInt($from, $to);
    }

    /**
     * @template T
     *
     * @param  non-empty-list<T>  $of
     * @return T
     */
    private function one(array $of): mixed
    {
        return $of[$this->number(0, count($of) - 1)];
    }
}

it('has every taka of a doctor in one place in a random story', function (int $seed): void {
    $this->clock = Pay::boot();
    $story = new Pay13PayoutStory($seed);
    try {
        $story->play($this);
    } catch (Throwable $e) {
        throw new RuntimeException("story {$seed} [".implode(', ', $story->said).']: '.$e->getMessage(), previous: $e);
    }
})->with(function (): array {
    $one = getenv('PAYOUT_STORY_SEED');

    return $one !== false ? [(int) $one] : range(20261229, 20261229 + max(1, (int) (getenv('PAYOUT_STORIES') ?: 20)) - 1);
});
