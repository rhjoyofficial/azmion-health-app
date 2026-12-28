<?php

declare(strict_types=1);

use App\Modules\Payments\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * The finance pages and the jobs of refunds read an index and never a whole table. The questions are the ones they really send, caught on
 * the way to the database.
 */

const PAY13_MONEY_TABLES = ['payments', 'refunds', 'refund_requests', 'money_approvals', 'money_differences'];

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$user, $person] = BookingFixtures::signedUp();
    $this->payment = Pay::paid($user, Pay::booked($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'))->id);
    /** @return list<string> the questions to our tables that read a whole one */
    $this->whole = function (Closure $do): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $do();
        DB::disableQueryLog();
        $tables = implode('|', PAY13_MONEY_TABLES);
        $asked = array_filter(DB::getQueryLog(), static fn (array $one): bool => preg_match("/^select .* from \"({$tables})\"/is", $one['query']) === 1);
        expect($asked)->not->toBe([]);

        return array_values(array_filter(array_map(static fn (array $one): string => $one['query']."\n".IndexPlan::of($one['query'], $one['bindings']), $asked),
            static fn (string $plan): bool => preg_match("/Seq Scan on ({$tables})/", $plan) === 1));
    };
});

it('for every page', function (string $address): void {
    Back::signIn(OfficeFixtures::office(['FIN'], 'Ann Office'));
    $url = str_replace(['{id}', '{number}'], [$this->payment->id, $this->payment->tran_id], $address);
    expect(($this->whole)(fn () => OfficeFixtures::visit($url)->assertOk()))->toBe([]);
})->with(['/admin/money', '/admin/money/payments', '/admin/money/payments?filter[status]=on_hold', '/admin/money/payments?filter[number]={number}', '/admin/money/payments/{id}',
    '/admin/money/refunds', '/admin/money/refunds?filter[status]=failed']);

it('for the job that sends and asks', function (): void {
    expect(($this->whole)(fn () => Back::due()))->toBe([])->and(Payment::query()->count())->toBe(1);
});
