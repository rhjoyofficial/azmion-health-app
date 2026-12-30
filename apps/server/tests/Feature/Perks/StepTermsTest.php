<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Perks\Models\LoyaltyTier;
use App\Modules\Perks\Models\PerkTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\DoctorMoneyPagesContract;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * Loyalty steps and shop tiers (plan-WP-14 decision 9): on, or more, only when a second person agrees to exactly these terms; off, and less,
 * one person does alone. The terms of a loyalty step never change.
 */

const STEPS14 = '/admin/perks/steps';

beforeEach(function (): void {
    Pay::boot();
    [$this->ann, $this->ben, $this->fin] = [OfficeFixtures::office(['ADM'], 'Ann Admin'), OfficeFixtures::office(['ADM'], 'Ben Admin'), OfficeFixtures::office(['FIN'], 'Fay Finance')];
    $this->write = fn (string $path, array $data): TestResponse => Back::write(STEPS14."/{$path}", $data, STEPS14);
    $this->silver = function (array $with = []): LoyaltyTier {
        ($this->write)('loyalty', ['key' => 'silver', 'name_en' => 'Silver', 'name_bn' => 'সিলভার', 'discount_bp' => 300, 'max_discount_taka' => 100, 'applies_to' => ['booking'],
            'measure' => 'spend_taka', 'threshold' => 2000, ...$with])->assertSessionHasNoErrors();

        return LoyaltyTier::query()->orderByDesc('id')->firstOrFail();
    };
    $this->regular = function (): PerkTier {
        ($this->write)('shop', ['key' => 'regular', 'name_en' => 'Regular', 'name_bn' => 'নিয়মিত', 'discount_bp' => 500, 'max_discount_taka' => null, 'applies_to' => ['booking']])->assertSessionHasNoErrors();

        return PerkTier::query()->sole();
    };
    $this->press = fn (LoyaltyTier|PerkTier $step, string $way, array $with = []): TestResponse => ($this->write)(
        ($step instanceof LoyaltyTier ? 'loyalty' : 'shop')."/{$step->id}/{$way}", ['note' => 'Agreed at the meeting.', ...$with]);
    $this->agree = function (User $by): TestResponse {
        Back::signIn($by);
        $answer = Back::write('/admin/money/approvals/'.MoneyApproval::query()->where('status', 'pending')->sole()->id.'/approve', from: '/admin/money');
        Back::signIn($this->ann);

        return $answer;
    };
    $this->page = function (): array {
        $page = json_decode((string) json_encode(OfficeFixtures::visit(STEPS14)->assertOk()->viewData('page')), true);
        expect(DoctorMoneyPagesContract::mismatches('admin/perks/steps', $page['props']))->toBe([]);

        return $page['props'];
    };
    Back::signIn($this->ann);
});

it('makes a step that is off, and asks a second person to switch it on', function (): void {
    $step = ($this->silver)();
    expect($step->is_active)->toBeFalse();
    ($this->press)($step, 'on')->assertSessionHasNoErrors();
    expect($step->refresh()->is_active)->toBeFalse()->and(($this->page)()['loyalty']['rows'][0])->toMatchArray(['nameEn' => 'Silver', 'isOn' => false, 'isWaiting' => true, 'percentBp' => 300,
        'mostTaka' => 100, 'measure' => 'spend_taka', 'threshold' => 2000, 'onUrl' => null, 'termsUrl' => null]);

    Back::signIn($this->ben);
    expect(Back::page('/admin/money', 'admin/money/index')['waiting']['rows'][0])->toMatchArray(['asks' => 'step', 'amountTaka' => null, 'setting' => 'সিলভার: 3%, সর্বোচ্চ 100 টাকা', 'whyNot' => null]);
    ($this->agree)($this->ann)->assertSessionHasErrors(['form' => __('payment_errors.second_person_same')]);
    ($this->agree)($this->fin);
    expect($step->refresh()->is_active)->toBeFalse();
    ($this->agree)($this->ben)->assertSessionHasNoErrors();
    expect($step->refresh()->is_active)->toBeTrue()->and(DB::table('audit_logs')->where('action', 'loyalty_step.changed')->count())->toBe(1);
});

it('raises a tier of the shop only with a second person, and lowers it at once', function (): void {
    $tier = ($this->regular)();
    ($this->press)($tier, 'on');
    ($this->agree)($this->ben)->assertSessionHasNoErrors();

    ($this->press)($tier, 'terms', ['discount_bp' => 700, 'max_discount_taka' => null])->assertSessionHasNoErrors();
    expect($tier->refresh()->discount_bp)->toBe(500);
    ($this->agree)($this->ben)->assertSessionHasNoErrors();
    expect($tier->refresh())->discount_bp->toBe(700)->is_active->toBeTrue();

    // Less, and a largest sum where there was none.
    ($this->press)($tier, 'terms', ['discount_bp' => 600, 'max_discount_taka' => 80])->assertSessionHasNoErrors();
    expect($tier->refresh())->discount_bp->toBe(600)->max_discount_taka->toBe(80)->and(MoneyApproval::query()->where('status', 'pending')->count())->toBe(0);
    // A smaller part with a larger sum is more for a dear consult.
    ($this->press)($tier, 'terms', ['discount_bp' => 500, 'max_discount_taka' => 200])->assertSessionHasNoErrors();
    expect($tier->refresh())->discount_bp->toBe(600)->max_discount_taka->toBe(80)->and(MoneyApproval::query()->where('status', 'pending')->count())->toBe(1);
});

it('does what was agreed to, not what the tier has become meanwhile', function (): void {
    $tier = ($this->regular)();
    ($this->press)($tier, 'on');
    // While it waits it is off, so its discount can be changed by one person; the yes counts for what was asked.
    ($this->press)($tier, 'terms', ['discount_bp' => 9000, 'max_discount_taka' => null])->assertSessionHasNoErrors();
    expect($tier->refresh())->discount_bp->toBe(9000)->is_active->toBeFalse();
    ($this->agree)($this->ben)->assertSessionHasNoErrors();
    expect($tier->refresh())->discount_bp->toBe(500)->is_active->toBeTrue();
});

it('goes off alone and at once', function (): void {
    $step = ($this->silver)();
    ($this->press)($step, 'on');
    ($this->agree)($this->ben);
    ($this->press)($step, 'off')->assertSessionHasNoErrors();
    expect($step->refresh()->is_active)->toBeFalse();
});

it('has no two steps that are on from the same number', function (): void {
    $silver = ($this->silver)();
    ($this->press)($silver, 'on');
    ($this->agree)($this->ben);
    $other = ($this->silver)(['key' => 'silver_two']);
    ($this->press)($other, 'on')->assertSessionHasErrors(['form' => __('payment_errors.step_twice')]);
    ($this->press)($silver, 'off');
    ($this->press)($other, 'on')->assertSessionHasNoErrors();
});

it('never changes the discount of a loyalty step, only its names', function (): void {
    $step = ($this->silver)();
    expect(($this->press)($step, 'terms', ['discount_bp' => 900, 'max_discount_taka' => null])->status())->toBe(404);
    ($this->write)("loyalty/{$step->id}/names", ['name_en' => 'Silver friend', 'name_bn' => 'সিলভার বন্ধু'])->assertSessionHasNoErrors();
    expect($step->refresh())->name_en->toBe('Silver friend')->discount_bp->toBe(300);
});

it('lets finance look and change nothing, and shows nothing to others', function (): void {
    $step = ($this->silver)();
    Back::signIn($this->fin);
    $page = ($this->page)();
    expect([$page['loyalty']['makeUrl'], $page['shop']['makeUrl'], $page['loyalty']['rows'][0]['onUrl']])->toBe([null, null, null])
        ->and(($this->press)($step, 'on')->status())->toBe(403)
        ->and(($this->write)('shop', ['key' => 'another', 'name_en' => 'A', 'name_bn' => 'B', 'discount_bp' => 1, 'max_discount_taka' => null, 'applies_to' => ['booking']])->status())->toBe(403);
    Back::signIn(OfficeFixtures::office(['OPS']));
    expect(OfficeFixtures::visit(STEPS14)->status())->toBe(403);
});
