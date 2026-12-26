<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Modules\Support\Actions\DangerSignsNow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FlowsFixtures;
use Tests\Support\RuleSetFixtures;

uses(RefreshDatabase::class);

/*
 * DangerSignsNow::answered(): which of the ticked signs does the list know that the page showed (plan-WP-12 decision 7 and its
 * exception)? A list that was published once still knows its signs. Whatever was never published knows nothing.
 */

beforeEach(function (): void {
    FlowsFixtures::boot();
    $this->old = RuleSetFixtures::activeSet(RuleSetKind::DangerSigns);
    $this->oldSign = RuleSetFixtures::activeEntryId(RuleSetKind::DangerSigns);
    $this->now = RuleSetFixtures::activeSet(RuleSetKind::DangerSigns, [['code' => 'b', 'label_en' => 'Second', 'sort' => 2], ['code' => 'a', 'label_en' => 'First', 'sort' => 1]]);
    $this->signs = DB::table('danger_signs')->where('rule_set_id', $this->now)->orderBy('sort')->pluck('id')->all();
    $this->ask = fn (string $version, array $ids): ?array => app(DangerSignsNow::class)->answered($version, $ids);
});

it('knows the signs of the published list, in the order of the list', function (): void {
    expect(($this->ask)($this->now, array_reverse($this->signs)))->toBe(['isCurrent' => true, 'known' => $this->signs])
        ->and(($this->ask)($this->now, []))->toBe(['isCurrent' => true, 'known' => []]);
});

it('still knows those of a list that was replaced, and says that it is not the one of now', function (): void {
    expect(($this->ask)($this->old, [$this->oldSign]))->toBe(['isCurrent' => false, 'known' => [$this->oldSign]]);
});

it('leaves out what is not on exactly this list', function (): void {
    expect(($this->ask)($this->now, [$this->oldSign, $this->signs[1], (string) Str::uuid7()]))->toBe(['isCurrent' => true, 'known' => [$this->signs[1]]])
        ->and(($this->ask)($this->old, $this->signs))->toBe(['isCurrent' => false, 'known' => []]);
});

it('knows nothing of a draft, of a list of another kind, and of what is no list', function (): void {
    $draft = RuleSetFixtures::draft(RuleSetKind::DangerSigns);
    $sign = RuleSetFixtures::entry(RuleSetKind::DangerSigns, $draft);

    expect(($this->ask)($draft, [$sign]))->toBeNull()
        ->and(($this->ask)(RuleSetFixtures::activeSet(RuleSetKind::Helplines), [$this->oldSign]))->toBeNull()
        ->and(($this->ask)((string) Str::uuid7(), [$this->oldSign]))->toBeNull()
        ->and(($this->ask)('yesterday', [$this->oldSign]))->toBeNull();
});
