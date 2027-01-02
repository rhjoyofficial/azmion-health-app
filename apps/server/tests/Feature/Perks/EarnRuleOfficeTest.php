<?php

declare(strict_types=1);

use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Perks\Actions\CountPerks;
use App\Modules\Perks\Models\TokenEarnRule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\DoctorMoneyPagesContract;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PerkFixtures as Perks;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * The rules for earning (plan-WP-14 decisions 8 and 9, WP-14c): a rule is born off, goes on only when a second person agrees to it, and goes off
 * alone. Its terms never change. Every press carries the version of the page it was made on.
 */

const RULES14 = '/admin/perks/earn-rules';

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->ann, $this->ben, $this->fin] = [OfficeFixtures::office(['ADM'], 'Ann Admin'), OfficeFixtures::office(['ADM'], 'Ben Admin'), OfficeFixtures::office(['FIN'], 'Fay Finance')];
    $this->write = fn (string $path, array $data): TestResponse => Back::write(RULES14.$path, $data, RULES14);
    $this->form = fn (array $with = []): array => ['name' => 'Double in January', 'booking_kind' => null, 'mode' => null, 'speciality_id' => null, 'doctor_bmdc' => null,
        'min_amount_taka' => null, 'max_amount_taka' => null, 'gives' => 'rate', 'tokens_per_taka' => 2, 'fixed_tokens' => null, 'priority' => 100,
        'valid_from' => '2027-01-15', 'valid_to' => null, ...$with];
    $this->rule = function (array $with = []): TokenEarnRule {
        ($this->write)('', ($this->form)($with))->assertSessionHasNoErrors();

        return TokenEarnRule::query()->orderByDesc('id')->firstOrFail();
    };
    $this->page = function (): array {
        $page = json_decode((string) json_encode(OfficeFixtures::visit(RULES14)->assertOk()->viewData('page')), true);
        expect(DoctorMoneyPagesContract::mismatches('admin/perks/earn-rules', $page['props']))->toBe([]);

        return $page['props'];
    };
    $this->row = fn (): array => ($this->page)()['rules']['data'][0];
    $this->press = fn (TokenEarnRule $rule, string $way, ?string $version = null): TestResponse => ($this->write)("/{$rule->id}/{$way}",
        ['note' => 'Agreed at the meeting.', 'version' => $version ?? ($this->row)()['version']]);
    $this->agree = function (User $by): TestResponse {
        Back::signIn($by);
        $answer = Back::write('/admin/money/approvals/'.MoneyApproval::query()->where('status', 'pending')->sole()->id.'/approve', from: '/admin/money');
        Back::signIn($this->ann);

        return $answer;
    };
    Back::signIn($this->ann);
});

it('makes a rule that is off and asks a second person to switch it on; then a consult earns by it', function (): void {
    $rule = ($this->rule)();
    expect($rule)->is_active->toBeFalse()->transaction_type->toBe('consult')->created_by->toBe($this->ann->id)
        ->and(($this->row)())->toMatchArray(['name' => 'Double in January', 'isOn' => false, 'isOver' => false, 'isWaiting' => false, 'tokensPerTaka' => 2, 'exampleTaka' => 500, 'exampleTokens' => 1000]);
    ($this->press)($rule, 'on')->assertSessionHasNoErrors();
    expect($rule->refresh()->is_active)->toBeFalse()->and(($this->row)())->toMatchArray(['isWaiting' => true, 'onUrl' => null]);

    Back::signIn($this->ben);
    expect(Back::page('/admin/money', 'admin/money/index')['waiting']['rows'][0])->toMatchArray(['asks' => 'earn_rule', 'amountTaka' => null,
        'setting' => Words::get('perks_admin.asked.rule', ['name' => 'Double in January', 'gives' => Words::get('perks_admin.gives.rate', ['tokens' => 2]), 'whom' => Words::get('perks_admin.rules.for_all'), 'priority' => 100]), 'whyNot' => null]);
    ($this->agree)($this->ann)->assertSessionHasErrors(['form' => __('payment_errors.second_person_same')]);
    ($this->agree)($this->fin);
    expect($rule->refresh()->is_active)->toBeFalse();
    ($this->agree)($this->ben)->assertSessionHasNoErrors();
    expect($rule->refresh()->is_active)->toBeTrue()
        ->and(DB::table('audit_logs')->whereIn('action', ['earn_rule.made', 'earn_rule.changed'])->orderBy('id')->pluck('action')->all())->toBe(['earn_rule.made', 'earn_rule.changed']);

    Perks::past('token_earn_rules', $rule->id, ['valid_from' => now()->subYear()]);
    // The counting asks the clock of the database too, so from here on this test runs today.
    $this->clock->set(CarbonImmutable::createFromTimestampUTC(time()));
    $credit = Perks::finished(User::factory()->create());
    app()->forgetScopedInstances();
    app(CountPerks::class)->handle($credit->id);
    expect($credit->refresh())->tokens->toBe(1000)->earn_rule_id->toBe($rule->id);
});

it('goes off alone and at once, and to go on again it is asked again', function (): void {
    $rule = ($this->rule)();
    ($this->press)($rule, 'on');
    ($this->agree)($this->ben);
    ($this->press)($rule, 'on')->assertSessionHasErrors(['form' => __('payment_errors.earn_rule_is_on')]);
    ($this->press)($rule, 'off')->assertSessionHasNoErrors();
    expect($rule->refresh()->is_active)->toBeFalse();
    ($this->press)($rule, 'on')->assertSessionHasNoErrors();
    expect($rule->refresh()->is_active)->toBeFalse()->and(MoneyApproval::query()->where('status', 'pending')->count())->toBe(1);
});

it('refuses a press on a page that is old', function (): void {
    $rule = ($this->rule)();
    ($this->press)($rule, 'on');
    ($this->agree)($this->ben);
    $old = ($this->row)()['version'];
    ($this->press)($rule, 'off');
    ($this->press)($rule, 'on');
    ($this->agree)($this->ben);

    ($this->press)($rule, 'off', $old)->assertSessionHasErrors(['stale_write']);
    ($this->write)("/{$rule->id}/off", ['note' => 'Agreed at the meeting.'])->assertSessionHasErrors();
    expect($rule->refresh()->is_active)->toBeTrue();
    ($this->press)($rule, 'off');
    ($this->press)($rule, 'on', $old)->assertSessionHasErrors(['stale_write']);
    expect(MoneyApproval::query()->where('status', 'pending')->count())->toBe(0);
});

it('is for one kind, one speciality or one doctor, found by the number of the BMDC', function (): void {
    $doctor = Doctor::factory()->create(['bmdc_number' => 'SAMPLE-45678', 'full_name' => 'Dr Rima Sultana']);
    $speciality = Speciality::factory()->create(['name_en' => 'Cardiology', 'name_bn' => 'হৃদরোগ']);
    $rule = ($this->rule)(['doctor_bmdc' => 'sample 45678', 'speciality_id' => $speciality->id, 'booking_kind' => 'instant', 'mode' => 'audio', 'min_amount_taka' => 600, 'max_amount_taka' => 900,
        'gives' => 'fixed', 'tokens_per_taka' => 7, 'fixed_tokens' => 3000, 'valid_to' => '2027-01-15']);

    expect($rule)->doctor_id->toBe($doctor->id)->speciality_id->toBe($speciality->id)->tokens_per_taka->toBeNull()->fixed_tokens->toBe(3000)
        ->and(($this->row)())->toMatchArray(['doctor' => 'Dr Rima Sultana', 'speciality' => 'হৃদরোগ', 'bookingKind' => 'instant', 'mode' => 'audio', 'minTaka' => 600, 'maxTaka' => 900, 'exampleTaka' => 600,
            'fixedTokens' => 3000, 'until' => '2027-01-15']);
    ($this->write)('', ($this->form)(['doctor_bmdc' => 'A-99 999']))->assertSessionHasErrors(['doctor_bmdc' => __('payment_errors.doctor_unknown')]);
});

it('names the approved doctor, never an applicant with the same number, and the second person reads the name', function (): void {
    $number = ['bmdc_number' => 'SAMPLE-45678'];
    Doctor::factory()->applied()->create([...$number, 'full_name' => 'Dr Applicant']);
    Doctor::factory()->create([...$number, 'full_name' => 'Dr Rejected', 'status' => 'rejected']);
    ($this->write)('', ($this->form)(['doctor_bmdc' => 'SAMPLE-45678']))->assertSessionHasErrors(['doctor_bmdc' => __('payment_errors.doctor_unknown')]);

    $doctor = Doctor::factory()->create([...$number, 'full_name' => 'Dr Rima Sultana']);
    $rule = ($this->rule)(['doctor_bmdc' => 'SAMPLE-45678', 'mode' => 'audio', 'min_amount_taka' => 600]);
    expect($rule->doctor_id)->toBe($doctor->id);
    ($this->press)($rule, 'on')->assertSessionHasNoErrors();
    Back::signIn($this->ben);
    expect(Back::page('/admin/money', 'admin/money/index')['waiting']['rows'][0]['setting'])->toContain('Dr Rima Sultana')
        ->toContain(Words::get('perks_admin.mode.audio'))->toContain(Words::get('perks_admin.rules.from_price', ['from' => Words::get('perks_admin.discount.fixed', ['taka' => 600])]));

    // Suspended later: the rule still says whose it is, and nobody makes a new one for them.
    Back::signIn($this->ann);
    Perks::past('doctors', $doctor->id, ['status' => 'suspended', 'is_bookable' => false]);
    expect(($this->row)()['doctor'])->toBe('Dr Rima Sultana');
    ($this->write)('', ($this->form)(['doctor_bmdc' => 'SAMPLE-45678']))->assertSessionHasErrors(['doctor_bmdc' => __('payment_errors.doctor_unknown')]);
});

it('takes only what makes sense', function (array $with, string $field): void {
    ($this->write)('', ($this->form)($with))->assertSessionHasErrors([$field]);
    expect(TokenEarnRule::query()->count())->toBe(0);
})->with([
    'no number' => [['tokens_per_taka' => null], 'tokens_per_taka'],
    'no fixed number' => [['gives' => 'fixed'], 'fixed_tokens'],
    'more than one row may hold' => [['gives' => 'fixed', 'fixed_tokens' => 100001], 'fixed_tokens'],
    'a day that is over' => [['valid_from' => '2020-01-01'], 'valid_from'],
    'an end before the beginning' => [['valid_to' => '2020-01-01'], 'valid_to'],
    'at most less than at least' => [['min_amount_taka' => 500, 'max_amount_taka' => 400], 'max_amount_taka'],
    'a kind that nobody knows' => [['booking_kind' => 'walk_in'], 'booking_kind'],
    'a speciality that is not there' => [['speciality_id' => '01a2ca4e-fc94-71c2-9c39-c2065d5d5f3c'], 'speciality_id'],
]);

it('does not go on when its last day is over', function (): void {
    $rule = ($this->rule)(['valid_to' => '2027-01-15']);
    Perks::past('token_earn_rules', $rule->id, ['valid_from' => now()->subDays(9), 'valid_to' => now()->subDay()]);
    expect(($this->row)())->toMatchArray(['isOver' => true, 'onUrl' => null]);
    ($this->press)($rule, 'on')->assertSessionHasErrors(['form' => __('payment_errors.earn_rule_over')]);
});

it('lets finance look and change nothing, and shows nothing to others', function (): void {
    $rule = ($this->rule)();
    $version = ($this->row)()['version'];
    Back::signIn($this->fin);
    $page = ($this->page)();
    expect([$page['makeUrl'], $page['rules']['data'][0]['onUrl']])->toBe([null, null])
        ->and(($this->press)($rule, 'on', $version)->status())->toBe(403)
        ->and(($this->write)('', ($this->form)())->status())->toBe(403);
    Back::signIn(OfficeFixtures::office(['OPS']));
    expect(OfficeFixtures::visit(RULES14)->status())->toBe(403)->and(OfficeFixtures::visit('/admin/perks/tokens')->status())->toBe(403);
});
