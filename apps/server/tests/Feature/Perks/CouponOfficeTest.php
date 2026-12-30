<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Support\TwoPeople;
use App\Modules\Perks\Models\Coupon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorMoneyPagesContract;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PerkFixtures as Perks;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * The discount codes of the office (plan-WP-14 decisions 8 and 9): an admin makes them, finance looks. What one person switches on in 30 days
 * can cost 2,000 taka together; above that a second person agrees first.
 */

const COUPONS14 = '/admin/perks/coupons';

const COUPON14_NOTE = 'For the week of the opening.';

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->ann, $this->ben, $this->fin] = [OfficeFixtures::office(['ADM'], 'Ann Admin'), OfficeFixtures::office(['ADM'], 'Ben Admin'), OfficeFixtures::office(['FIN'], 'Fay Finance')];
    $this->form = ['code' => 'OPENING', 'kind' => 'fixed', 'value_taka' => 50, 'value_bp' => null, 'max_discount_taka' => null, 'min_spend_taka' => 0, 'applies_to' => ['booking'],
        'valid_from' => '2027-01-15', 'valid_to' => '2027-01-31', 'max_uses' => 40, 'max_uses_per_user' => 1];
    $this->make = fn (array $with = []): TestResponse => Back::write(COUPONS14, [...$this->form, ...$with], COUPONS14);
    $this->made = function (array $with = []): Coupon {
        ($this->make)($with)->assertRedirect()->assertSessionHasNoErrors();

        return Coupon::query()->orderByDesc('id')->firstOrFail();
    };
    $this->press = fn (Coupon $coupon, string $way, array $with = []): TestResponse => Back::write(COUPONS14."/{$coupon->id}/{$way}", ['note' => COUPON14_NOTE, ...$with], COUPONS14);
    $this->rows = function (): array {
        $page = json_decode((string) json_encode(OfficeFixtures::visit(COUPONS14)->assertOk()->viewData('page')), true);
        expect($page['component'])->toBe('admin/perks/coupons')->and(DoctorMoneyPagesContract::mismatches('admin/perks/coupons', $page['props']))->toBe([]);

        return $page['props']['coupons']['data'];
    };
    $this->answer = function (User $by, string $what): TestResponse {
        Back::signIn($by);

        return Back::write('/admin/money/approvals/'.MoneyApproval::query()->where('status', 'pending')->sole()->id."/{$what}", from: '/admin/money');
    };
    Back::signIn($this->ann);
});

describe('making one', function (): void {
    it('saves a code that is off, and shows it with what it can cost', function (): void {
        ($this->made)();

        expect(($this->rows)()[0])->toMatchArray(['code' => 'OPENING', 'state' => 'off', 'isWaiting' => false, 'takaOff' => 50, 'percentBp' => null, 'appliesTo' => ['booking'],
            'from' => '2027-01-15', 'until' => '2027-01-31', 'uses' => 0, 'mostUses' => 40, 'usesEach' => 1, 'givenTaka' => 0, 'canCostTaka' => 2000, 'offUrl' => null, 'usesUrl' => null])
            ->and(DB::table('audit_logs')->where('action', 'coupon.made')->where('actor_user_id', $this->ann->id)->count())->toBe(1);
    });

    it('makes 8 letters that nobody guesses when no code is given', function (): void {
        [$one, $other] = [($this->made)(['code' => '']), ($this->made)(['code' => null])];

        expect($one->code)->toMatch('/^[A-HJKMNP-Z2-9]{8}$/')->and($other->code)->not->toBe($one->code);
    });

    it('needs a number of uses, and for a part of the price a largest sum', function (array $with, string $field): void {
        ($this->make)($with)->assertSessionHasErrors($field);
        expect(Coupon::query()->count())->toBe(0);
    })->with([
        'no uses' => [['max_uses' => null], 'max_uses'],
        'percent without a sum' => [['kind' => 'percent', 'value_bp' => 1000, 'value_taka' => null], 'max_discount_taka'],
        'no value' => [['value_taka' => null], 'value_taka'],
        'nothing it works for' => [['applies_to' => []], 'applies_to'],
        'for money into a wallet' => [['applies_to' => ['wallet_topup']], 'applies_to.0'],
        'short' => [['code' => 'OPEN'], 'code'],
        'ends before it begins' => [['valid_to' => '2027-01-14'], 'valid_to'],
    ]);

    it('refuses a code that names a kind of care, and one that is there', function (): void {
        Speciality::factory()->create(['name_en' => 'Heart Surgery', 'slug' => 'heart-surgery']);
        foreach (['SURGERY10', 'HEARTSURGERY', 'MYHEARTSURGERY5'] as $code) {
            ($this->make)(['code' => $code])->assertSessionHasErrors(['code' => __('payment_errors.coupon_code_care')]);
        }
        ($this->made)(['code' => 'HEARTY']);
        ($this->make)(['code' => 'hearty'])->assertSessionHasErrors(['code' => __('payment_errors.coupon_code_taken')]);
        expect(Coupon::query()->sole()->code)->toBe('HEARTY');
    });
});

describe('switching on', function (): void {
    it('is done by one person up to the sum of one person', function (): void {
        $coupon = ($this->made)();
        ($this->press)($coupon, 'on')->assertSessionHasNoErrors();

        expect($coupon->refresh())->is_active->toBeTrue()->switched_on_by->toBe($this->ann->id)
            ->and(($this->rows)()[0]['state'])->toBe('on')->and(MoneyApproval::query()->count())->toBe(0);
    });

    it('waits for a second person above it, who sees the code, the discount and the sum', function (): void {
        $coupon = ($this->made)(['max_uses' => 41]);
        ($this->press)($coupon, 'on')->assertSessionHasNoErrors();
        expect($coupon->refresh()->is_active)->toBeFalse()->and(($this->rows)()[0])->toMatchArray(['isWaiting' => true, 'onUrl' => null]);

        Back::signIn($this->ben);
        expect(Back::page('/admin/money', 'admin/money/index')['waiting']['rows'][0])->toMatchArray(['asks' => 'coupon', 'amountTaka' => 2050,
            'setting' => 'কোড OPENING: 50 টাকা, 41 বার', 'askedBy' => 'Ann Admin', 'note' => COUPON14_NOTE, 'whyNot' => null]);
        ($this->answer)($this->ben, 'approve')->assertSessionHasNoErrors();
        expect($coupon->refresh())->is_active->toBeTrue()->switched_on_by->toBe($this->ann->id);
    });

    it('is never agreed to by whoever asked, nor by finance', function (): void {
        $coupon = ($this->made)(['max_uses' => 41]);
        ($this->press)($coupon, 'on');
        ($this->answer)($this->ann, 'approve')->assertSessionHasErrors(['form' => __('payment_errors.second_person_same')]);
        ($this->answer)($this->fin, 'approve');
        expect($coupon->refresh()->is_active)->toBeFalse()->and(MoneyApproval::query()->sole()->status)->toBe('pending');
    });

    it('stays off after a no', function (): void {
        $coupon = ($this->made)(['max_uses' => 41]);
        ($this->press)($coupon, 'on');
        ($this->answer)($this->ben, 'refuse')->assertSessionHasNoErrors();
        expect($coupon->refresh()->is_active)->toBeFalse()->and(($this->rows)()[0]['isWaiting'])->toBeFalse();
    });

    it('counts all codes of one person in 30 days together', function (): void {
        ($this->press)(($this->made)(['code' => 'OPENING1', 'max_uses' => 25]), 'on');
        $second = ($this->made)(['code' => 'OPENING2', 'max_uses' => 25]);
        ($this->press)($second, 'on');
        expect($second->refresh()->is_active)->toBeFalse()->and(MoneyApproval::query()->sole()->subject_id)->toBe($second->id);
        // Another person has a sum of their own.
        MoneyApproval::query()->update(['status' => 'refused', 'decided_by' => $this->ben->id, 'decided_at' => now()]);
        Back::signIn($this->ben);
        ($this->press)($second, 'on');
        expect($second->refresh()->is_active)->toBeTrue();
    });

    it('counts a code that somebody agreed to again when it is raised above what they agreed to', function (): void {
        $codes = array_map(fn (string $code): Coupon => ($this->made)(['code' => $code, 'max_uses' => 2]), ['OPENING1', 'OPENING2']);
        foreach ($codes as $coupon) {
            // Asked once for 100 taka, when other codes had used up the sum of one person.
            $asked = app(TwoPeople::class)->ask('coupon_cost', $coupon->id, 100, $this->ann, COUPON14_NOTE, payload: ['max_uses' => 2]);
            ($this->answer)($this->ben, 'approve')->assertSessionHasNoErrors();
            expect($asked->refresh()->status)->toBe('approved');
        }
        Back::signIn($this->ann);
        ($this->press)($codes[0], 'uses', ['max_uses' => 38])->assertSessionHasNoErrors();
        ($this->press)($codes[1], 'uses', ['max_uses' => 38])->assertSessionHasNoErrors();

        expect($codes[0]->refresh()->max_uses)->toBe(38)->and($codes[1]->refresh()->max_uses)->toBe(2)
            ->and(MoneyApproval::query()->where('status', 'pending')->sole()->only(['subject_id', 'amount_taka']))->toBe(['subject_id' => $codes[1]->id, 'amount_taka' => 1900]);
    });

    it('asks again for more uses, and only more', function (): void {
        $coupon = ($this->made)();
        ($this->press)($coupon, 'on');
        ($this->press)($coupon, 'uses', ['max_uses' => 39])->assertSessionHasErrors('max_uses');
        ($this->press)($coupon, 'uses', ['max_uses' => 60])->assertSessionHasNoErrors();
        expect($coupon->refresh()->max_uses)->toBe(40);
        ($this->answer)($this->ben, 'approve')->assertSessionHasNoErrors();
        expect($coupon->refresh())->max_uses->toBe(60)->is_active->toBeTrue();
    });

    it('does not switch on a code whose last day is over', function (): void {
        $coupon = ($this->made)(['valid_to' => '2027-01-15']);
        $this->clock->set('2027-01-15 18:00:00');
        Back::signIn($this->ann);
        ($this->press)($coupon, 'on')->assertSessionHasErrors(['form' => __('payment_errors.coupon_over')]);
        ($this->press)($coupon, 'end', ['valid_to' => '2027-01-20'])->assertSessionHasNoErrors();
        ($this->press)($coupon, 'on')->assertSessionHasNoErrors();
        expect($coupon->refresh())->is_active->toBeTrue()->and($coupon->valid_to->toIso8601ZuluString())->toBe('2027-01-20T18:00:00Z');
    });
});

it('goes off at once and alone, and says how often it was used', function (): void {
    [$user, $person] = BookingFixtures::signedUp();
    $booking = Pay::booked($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    Perks::paid($user, $booking->id, 450, Perks::coupon()->code);
    Back::signIn($this->ann);
    $coupon = Coupon::query()->sole();
    ($this->press)($coupon, 'off')->assertSessionHasNoErrors();

    expect(($this->rows)()[0])->toMatchArray(['state' => 'off', 'uses' => 1, 'givenTaka' => 50, 'offUrl' => null])
        ->and(json_encode(($this->rows)()))->not->toContain($user->id);
});

describe('who may', function (): void {
    it('lets finance look and change nothing', function (): void {
        $coupon = ($this->made)();
        Back::signIn($this->fin);
        $row = ($this->rows)()[0];
        expect([$row['onUrl'], $row['endUrl']])->toBe([null, null]);
        foreach (['on', 'off', 'end', 'uses'] as $way) {
            expect(($this->press)($coupon, $way, ['valid_to' => '2027-02-01', 'max_uses' => 50])->status())->toBe(403);
        }
        expect(($this->make)(['code' => 'ANOTHER'])->status())->toBe(403)->and(Coupon::query()->count())->toBe(1)->and($coupon->refresh()->is_active)->toBeFalse();
    });

    it('opens to nobody else', function (string $role): void {
        Back::signIn(OfficeFixtures::office([$role]));
        expect(OfficeFixtures::visit(COUPONS14)->status())->toBe(403);
    })->with(['OPS', 'CE', 'ML']);

    it('asks for the PIN before a change, and knows no other code', function (): void {
        $coupon = ($this->made)();
        Back::signIn($this->ann, stepUp: false);
        ($this->press)($coupon, 'on');
        expect($coupon->refresh()->is_active)->toBeFalse();
        Back::signIn($this->ann);
        expect(Back::write(COUPONS14.'/'.Str::uuid7().'/on', ['note' => COUPON14_NOTE])->status())->toBe(404);
    });
});
