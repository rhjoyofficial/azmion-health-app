<?php

declare(strict_types=1);

use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataRegistry;
use App\Models\User;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\RefundRequest;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-13 decision 48: "please give me my money back" in the copy of somebody's data and at a deletion. The words of a request are
 * the payer's own: they stand in the copy, and they are gone when the account is deleted. The row stays with the money, for its years.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    DeletionFixtures::everythingIsBuilt();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    DB::table('persons')->where('id', $this->person->id)->update(['preferred_language' => 'en']);
    $this->office = User::factory()->kind('staff')->create();
    $this->ask = function (User $by, User $payer, array $row): RefundRequest {
        $basket = Checkout::factory()->paid()->create(['payer_user_id' => $payer->id]);
        Payment::factory()->paid()->create(['checkout_id' => $basket->id, 'amount_taka' => $basket->total_taka]);

        return RefundRequest::factory()->create(['checkout_id' => $basket->id, 'asked_by' => $by->id, 'for_user_id' => $payer->id, ...$row]);
    };
    ($this->ask)($this->user, $this->user, ['reason' => 'My neighbour Jamal saw that the line was dead']);
    ($this->ask)($this->user, $this->user, ['reason' => 'Paid twice by mistake', 'status' => 'answered', 'answer' => 'Dear Rahima, it went back on Monday']);
    ($this->ask)($this->office, $this->user, ['reason' => 'She rang, sounded upset', 'status' => 'answered', 'answer' => 'We rang you back']);
    [$other] = BookingFixtures::signedUp();
    $this->others = ($this->ask)($other, $other, ['reason' => 'Words of a stranger']);
});

afterEach(fn () => RightsFixtures::cleanFiles());

it('stands in the copy: what the payer wrote and what we answered, not what a colleague noted, and nothing of others', function (): void {
    // They wrote one for somebody else: their words are in it, our answer about the money of the other is not.
    [$payer] = BookingFixtures::signedUp();
    ($this->ask)($this->user, $payer, ['reason' => 'I asked this for my aunt', 'status' => 'answered', 'answer' => 'Dear Karima, it is on its way']);

    [, $job] = RightsFixtures::export($this->user, $this->person);
    expect($job->status)->toBe('ready');
    $page = html_entity_decode(RightsFixtures::zip((string) $job->file_id)['summary.html'], ENT_QUOTES | ENT_HTML5);

    expect($page)->toContain('My neighbour Jamal saw that the line was dead')->toContain('Paid twice by mistake')->toContain('Dear Rahima, it went back on Monday')->toContain('We rang you back')
        ->toContain('Money asked back')->toContain('Our answer')->toContain('I asked this for my aunt')->not->toContain('Karima')->not->toContain('sounded upset')->not->toContain('Words of a stranger')->not->toContain('accounts_export.');
});

it('loses its words at a deletion and keeps the rest with the money', function (): void {
    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

    $rows = RefundRequest::query()->where('for_user_id', $this->user->id)->orderBy('id')->get(['reason', 'answer', 'status', 'asked_by']);
    expect($rows->map->only(['reason', 'answer', 'status'])->all())->toBe([
        ['reason' => '(erased)', 'answer' => null, 'status' => 'open'],
        ['reason' => '(erased)', 'answer' => '(erased)', 'status' => 'answered'],
        ['reason' => '(erased)', 'answer' => '(erased)', 'status' => 'answered'],
    ])
        ->and($this->others->refresh()->reason)->toBe('Words of a stranger')
        ->and(ErasureFixtures::outcome($request)['refund_requests'])->toBe(['3 anonymised (reason,answer)', '3 kept (part of the money records, retention.finance.years, plan-WP-13 decision 48)'])
        ->and(ErasureFixtures::log($this->person)['refund_requests anonymised'])->toBe(3)
        ->and((string) DB::table('audit_logs')->selectRaw("string_agg(row_to_json(audit_logs)::text, ' ') AS line")->value('line'))->not->toContain('Jamal')->not->toContain('Rahima, it');

    $copy = new ExportBundle;
    collect(app(PersonDataRegistry::class)->sections())->firstOrFail(fn ($section): bool => $section->key() === 'payments.money')->export($this->person->id, $copy);
    expect(json_encode($copy->sections()))->not->toContain('Jamal')->not->toContain('twice')->not->toContain('Monday');
});

it('keeps the words with the request of the payer when the colleague who wrote them is deleted', function (): void {
    [$payer] = BookingFixtures::signedUp();
    $open = ($this->ask)($this->user, $payer, ['reason' => 'She cannot type this']);
    $answered = ($this->ask)($this->user, $payer, ['reason' => 'He rang twice', 'status' => 'answered', 'answer' => 'It went back on Monday']);

    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

    // Office work: finance still answers the open one, and the payer keeps our answer. Their own three are emptied, all five are named.
    expect($open->refresh()->only(['reason', 'answer', 'status', 'asked_by', 'for_user_id']))
        ->toBe(['reason' => 'She cannot type this', 'answer' => null, 'status' => 'open', 'asked_by' => $this->user->id, 'for_user_id' => $payer->id])
        ->and($answered->refresh()->only(['reason', 'answer']))->toBe(['reason' => 'He rang twice', 'answer' => 'It went back on Monday'])
        ->and(ErasureFixtures::outcome($request)['refund_requests'][0])->toBe('3 anonymised (reason,answer)')
        ->and(ErasureFixtures::outcome($request)['refund_requests'][1])->toStartWith('5 kept');
});
