<?php

declare(strict_types=1);

use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataRegistry;
use App\Modules\Calls\Actions\Room\AnswerEnough;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Payments\Contracts\ConsultFinal;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Perks\DataRights\PerksSection;
use App\Modules\Perks\Models\PerkCredit;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\CallScene;
use Tests\Support\MyBookingFixtures;

uses(RefreshDatabase::class);

/*
 * A finished consult begins to count for what its payer earns (plan-WP-14 decision 6): one row that waits seven days. The counting itself
 * comes with 14b.
 */

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    $this->basket = MyBookingFixtures::basket($this->scene->bookingRow());
    $this->end = function (int $seconds = 330): void {
        $this->scene->talking($seconds);
        app()->forgetScopedInstances();
        app(EndCall::class)->byDoctor($this->scene->consultId, $this->scene->doctorLogin);
    };
    $this->answer = function (bool $isEnough): void {
        app()->forgetScopedInstances();
        app(AnswerEnough::class)->byDoctor($this->scene->doctorLogin, $this->scene->consultId, $isEnough, $isEnough ? null : 'The picture was gone.');
    };
});

it('writes one row for the payer that waits seven days from the end of the consult', function (): void {
    ($this->end)();
    $credit = PerkCredit::query()->sole();
    $ended = $this->scene->consultRow()->ended_at;

    expect($credit)->checkout_id->toBe($this->basket->id)->user_id->toBe($this->scene->patient->id)->state->toBe('waiting')->tokens->toBeNull()
        ->and($credit->consult_ended_at->equalTo($ended))->toBeTrue()->and($credit->ready_at->equalTo($ended->addDays(7)))->toBeTrue();
});

it('counts a consult that is finished twice once', function (): void {
    ($this->end)(240);
    expect(PerkCredit::query()->count())->toBe(0); // Nobody has said yet whether it was enough.
    ($this->answer)(true);
    ($this->answer)(true);
    app(ConsultFinal::class)->credit($this->scene->bookingId);

    expect(PerkCredit::query()->count())->toBe(1);
});

it('waits for a "not enough" too: what was kept of the money is asked when it counts', function (): void {
    ($this->end)(60);
    ($this->answer)(false);
    expect(PerkCredit::query()->sole()->state)->toBe('waiting');
});

it('writes nothing for a consult that nobody paid money for', function (): void {
    // What is paid stands for ever, so the test writes past the guards.
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::table('checkouts')->where('id', $this->basket->id)->update(['money_paid_taka' => 0, 'total_taka' => 0, 'subtotal_taka' => 0]);
    DB::statement('SET LOCAL session_replication_role = DEFAULT');
    ($this->end)();
    expect(PerkCredit::query()->count())->toBe(0)->and($this->scene->state()[0])->toBe('ended');
});

it('never stops the end of the consult: an error is reported', function (): void {
    Exceptions::fake();
    DB::statement('ALTER TABLE perk_credits RENAME TO perk_credits_away');
    ($this->end)();

    expect($this->scene->state())->toBe(['ended', 'enough', 'completed', 'enough']);
    Exceptions::assertReportedCount(1);
});

describe('the database', function (): void {
    it('takes no row for a consult that is not over', function (): void {
        expect(fn () => DB::table('perk_credits')->insert(['checkout_id' => $this->basket->id, 'user_id' => $this->scene->patient->id, 'consult_ended_at' => now(), 'ready_at' => now()]))
            ->toThrow(QueryException::class, 'is not over');
    });

    it('lets nothing count before its day, nor changes whose it is, nor takes it away', function (Closure $try, string $why): void {
        ($this->end)();
        expect(fn () => DB::transaction(fn () => $try(DB::table('perk_credits'))))->toThrow(QueryException::class, $why);
    })->with([
        'before its day' => [function ($rows): void {
            // The database asks the real clock, so the day must lie ahead of the real day, whenever this runs.
            $rows->update(['ready_at' => DB::raw("greatest(ready_at, now() + interval '1 day')")]);
            $rows->update(['state' => 'counted', 'base_taka' => 500, 'tokens' => 500, 'counted_at' => now()]);
        }, 'do not count'],
        'sooner' => [fn ($rows) => $rows->update(['ready_at' => '2026-01-01 00:00:00+00']), 'never sooner'],
        'gone' => [fn ($rows) => $rows->delete(), 'never removed'],
    ]);
});

it('stands in the copy of the data of the payer, without the consult', function (): void {
    ($this->end)();
    $bundle = new ExportBundle;
    app(PersonDataRegistry::class)->section(PerksSection::KEY)?->export($this->scene->person->id, $bundle);
    expect($bundle->sections()[PerksSection::KEY]['lines'])->toBe([['label' => 'perk_credit', 'parts' => ['2027-01-15', ['word' => 'perk_credit.waiting']]]])
        ->and(Checkout::query()->count())->toBe(1);
});
