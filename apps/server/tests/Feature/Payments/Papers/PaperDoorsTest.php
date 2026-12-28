<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Models\User;
use App\Modules\Payments\Actions\Papers\IssuePaper;
use App\Modules\Payments\Actions\Papers\RenderPaper;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Invoice;
use App\Modules\Payments\Support\PaperLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\OfficeFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PaperFixtures as Papers;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PaymentPagesContract;
use Tests\Support\PeopleFixtures;

/*
 * Who opens a paper (plan-WP-13 decision 36): the payer and finance. A signed address alone is not enough, the right is asked again, and the
 * paper of somebody else is the same 404 as one that does not exist.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Queue::fake();
    Papers::maker();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->basket = Papers::bought(basket: ['person_id' => $this->person->id, 'payer_user_id' => $this->user->id]);
    $this->made = function (Checkout $basket): Invoice {
        $paper = app(IssuePaper::class)->ofBasket($basket->id)[0];
        app(RenderPaper::class)->handle($paper->id);

        return $paper->refresh();
    };
    $this->address = static fn (Checkout $basket, string $for = 'forPayer'): string => app(PaperLinks::class)->{$for}($basket->id)[0]['url'];
    $this->mobile = function (User $user, string $id): TestResponse {
        $headers = PeopleFixtures::app($user);
        app('auth')->forgetGuards();

        return PeopleFixtures::api('get', "/api/v1/me/papers/{$id}", [], $headers);
    };
    /** Whole, private, and named by nothing but its number. */
    $this->isThePaper = function (TestResponse $answer, string $number = 'RCT-2027-000001'): void {
        $answer->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox")->assertHeader('Content-Disposition', "attachment; filename={$number}.pdf");
        expect((string) $answer->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')->and($answer->getContent())->toBe(Papers::pdf('paper 1'));
    };
});

afterEach(fn () => Papers::cleanBucket());

describe('the payer', function (): void {
    it('opens it by the signed address, each time the same bytes', function (): void {
        ($this->made)($this->basket);
        $url = ($this->address)($this->basket);
        PeopleFixtures::web($this->user);

        ($this->isThePaper)($this->get($url));
        ($this->isThePaper)($this->get($url));
    });

    it('needs the address whole and alive', function (): void {
        $paper = ($this->made)($this->basket);
        $url = ($this->address)($this->basket);
        PeopleFixtures::web($this->user);

        $this->get("/app/payments/papers/{$paper->id}")->assertForbidden();
        $this->get($url.'0')->assertForbidden();
        $this->clock->advance('61 minutes');
        PeopleFixtures::web($this->user);
        $this->get($url)->assertForbidden();
    });

    it('is nobody else: with a good address a stranger, a caregiver with the right to pay, and the patient who did not pay get a 404', function (): void {
        $ofCaregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
        $basket = Papers::bought(basket: ['person_id' => $this->person->id, 'payer_user_id' => $ofCaregiver->id]);
        ($this->made)($this->basket);
        ($this->made)($basket);
        [$stranger] = BookingFixtures::signedUp();

        foreach ([[$this->basket, $stranger], [$this->basket, $ofCaregiver], [$basket, $this->user]] as [$of, $who]) {
            $url = ($this->address)($of);
            PeopleFixtures::web($who);
            $this->get($url)->assertNotFound();
        }
    });

    it('gets the same 404 for a paper without a file', function (): void {
        $paper = app(IssuePaper::class)->ofBasket($this->basket->id)[0];
        $links = app(PaperLinks::class);

        expect($links->forPayer($this->basket->id))->toBe([])->and($links->forFinance($this->basket->id))->toBe([])->and($links->isBeingMade($this->basket->id))->toBeTrue();
        ($this->mobile)($this->user, $paper->id)->assertNotFound();
        app(RenderPaper::class)->handle($paper->id);
        expect($links->forPayer($this->basket->id))->toHaveCount(1)->and($links->isBeingMade($this->basket->id))->toBeFalse();
    });

    it('gets it in the app with the token alone, and only an own one', function (): void {
        $paper = ($this->made)($this->basket);
        [$stranger] = BookingFixtures::signedUp();
        $answer = ($this->mobile)($this->user, $paper->id);

        ($this->isThePaper)($answer);
        $of = ($this->mobile)($stranger, $paper->id)->assertNotFound();
        $unknown = ($this->mobile)($stranger, (string) Str::uuid7())->assertNotFound();
        expect($of->json('detail'))->toBe($unknown->json('detail'))->and($of->json('title'))->toBe($unknown->json('title'));
        OpenApiAnswer::assertMatches('/me/papers/{invoice}', 'get', $of);
        $this->getJson("/api/v1/me/papers/{$paper->id}")->assertUnauthorized();
    });
});

describe('finance', function (): void {
    beforeEach(function (): void {
        $this->finance = OfficeFixtures::office(['FIN'], 'Ann Office');
        $this->visit = function (User $user, string $url): TestResponse {
            OfficeFixtures::signIn($user);

            return $this->get($url);
        };
    });

    it('opens the paper of anybody by its own signed address, and nobody without the right does', function (): void {
        ($this->made)($this->basket);
        $url = ($this->address)($this->basket, 'forFinance');

        ($this->isThePaper)(($this->visit)($this->finance, $url));
        ($this->visit)(OfficeFixtures::office(['OPS'], 'Ben Office'), $url)->assertForbidden();
        ($this->visit)($this->finance, (string) strtok($url, '?'))->assertForbidden();
        // The address of the patient's side opens nothing here, and the other way round.
        PeopleFixtures::web($this->user);
        expect($this->get($url)->getStatusCode())->not->toBe(200);
    });

    it('sees all papers, the newest first, 20 at a time, with an address where a file is', function (): void {
        ($this->made)($this->basket);
        $newest = app(IssuePaper::class)->ofRefund(Papers::back($this->basket->id, 200)->id);
        $answer = ($this->visit)($this->finance, '/admin/money/papers')->assertOk();
        $props = $answer->viewData('page')['props'];

        expect(PaymentPagesContract::mismatches('admin/money/papers', ['papers' => $props['papers']]))->toBe([])
            ->and($answer->viewData('page')['component'])->toBe('admin/money/papers')
            ->and(array_map(static fn (array $row): array => [$row['number'], $row['kind'], $row['totalTaka'], $row['url'] === null], $props['papers']['data']))
            ->toBe([['CRN-2027-000001', 'credit_note', 200, true], ['RCT-2027-000001', 'receipt', 500, false]])
            ->and($props['papers']['meta'])->toBe(['limit' => 20, 'has_more' => false, 'next_cursor' => null])
            ->and($newest)->not->toBeNull();
        ($this->isThePaper)($this->get($props['papers']['data'][1]['url']));
    });

    it('goes on behind the 20th, asks the same number of questions for one paper and for many, and by the key', function (): void {
        $count = function (): int {
            $asked = 0;
            $on = true;
            DB::listen(function ($query) use (&$asked, &$on): void {
                $asked += (int) ($on && str_contains($query->sql, 'invoices') || str_contains($query->sql, '"files"'));
            });
            ($this->visit)($this->finance, '/admin/money/papers')->assertOk();
            $on = false;

            return $asked;
        };
        app(IssuePaper::class)->ofBasket($this->basket->id);
        $one = $count();
        foreach (range(1, 21) as $ignored) {
            app(IssuePaper::class)->ofBasket(Papers::bought()->id);
        }
        expect($count())->toBe($one);

        $first = ($this->visit)($this->finance, '/admin/money/papers')->viewData('page')['props']['papers'];
        $next = $this->get('/admin/money/papers?cursor='.urlencode((string) $first['meta']['next_cursor']))->viewData('page')['props']['papers'];
        expect($first['data'])->toHaveCount(20)->and($first['meta']['has_more'])->toBeTrue()->and($first['data'][0]['number'])->toBe('RCT-2027-000022')
            ->and(array_column($next['data'], 'number'))->toBe(['RCT-2027-000002', 'RCT-2027-000001']);
        expect(IndexPlan::of('SELECT * FROM invoices ORDER BY id DESC LIMIT 21'))->toContain('invoices_pkey');
    });

    it('is not a list for somebody without the right', fn () => ($this->visit)(OfficeFixtures::office(['OPS'], 'Ben Office'), '/admin/money/papers')->assertForbidden());
});

it('writes neither a number nor a word about it into the log', function (): void {
    Log::spy();
    $paper = ($this->made)($this->basket);
    $url = ($this->address)($this->basket);
    PeopleFixtures::web($this->user);
    $this->get($url)->assertOk();

    foreach (['info', 'notice', 'warning', 'error', 'debug', 'log'] as $level) {
        Log::shouldNotHaveReceived($level);
    }
    expect($url)->not->toContain('RCT', $this->person->id, $this->user->id)->and($paper->pdf_file_id)->not->toBeNull()
        ->and(app(AuditContext::class)->actorUserId())->not->toBeNull();
});
