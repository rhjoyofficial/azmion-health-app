<?php

declare(strict_types=1);

use App\Modules\Prescriptions\Checks\Finding;
use App\Modules\Prescriptions\Checks\Level;
use App\Modules\Prescriptions\Checks\RuleCheck;
use App\Modules\Prescriptions\Checks\RuleRow;
use App\Modules\Prescriptions\Enums\ScheduleKind;
use App\Modules\Prescriptions\RuleData\MedicineRuleEntries;
use App\Modules\Prescriptions\Support\SafetyFacts;
use Tests\Support\RxFixtures;

/*
 * The rules of the medical lead on one line (plan-WP-17 decisions 9, 11 to 13, spec/08 3.4): each condition of the closed list on both
 * sides of its edge; all conditions of a row together; the strongest wins and every reason is told; a mixture by each of its contents.
 */

function rxRow(array $when, string $outcome = 'warn', string $tag = 'A', ?string $content = 'alpha', ?string $medicineId = null, string $reason = 'Because.'): RuleRow
{
    return new RuleRow('rule-'.md5(json_encode([$when, $outcome, $tag, $content, $medicineId, $reason])), $content, $medicineId, $tag, $when, $outcome, $outcome === 'allow' ? null : $reason, null);
}

/** @return list<Finding> */
function rxFired(array $when, array $case = [], ...$more): array
{
    return (new RuleCheck)->findings(RxFixtures::oneCase([...$case, 'rules' => [rxRow($when)]], ...$more));
}

it('fires a condition on the one side of its edge and not on the other', function (array $when, array $fires, array $not): void {
    expect(rxFired($when, $fires))->toHaveCount(1)->and(rxFired($when, $not))->toBe([]);
})->with([
    'mode' => [['mode' => 'audio'], ['mode' => 'audio'], ['mode' => 'video']],
    'seconds of video, 119 and 120, from the setting' => [['video_seconds_below' => 'setting'], ['videoSeconds' => 119], ['videoSeconds' => 120]],
    'seconds of video, a number' => [['video_seconds_below' => 300], ['videoSeconds' => 299], ['videoSeconds' => 300]],
    'label' => [['label' => 'first'], ['label' => 'first'], ['label' => 'follow_up']],
    'label_not' => [['label_not' => 'follow_up'], ['label' => 'first'], ['label' => 'follow_up']],
    'age_below' => [['age_below' => 12], ['ageYears' => 11], ['ageYears' => 12]],
    'age_at_least' => [['age_at_least' => 65], ['ageYears' => 65], ['ageYears' => 64]],
    'an age nobody knows counts against it' => [['age_below' => 12], ['ageYears' => null], ['ageYears' => 30]],
    'pregnant' => [['pregnancy' => true], ['facts' => new SafetyFacts(pregnancy: 'yes')], ['facts' => new SafetyFacts(pregnancy: 'no')]],
    'pregnancy not known counts like yes' => [['pregnancy' => true], ['facts' => new SafetyFacts(pregnancy: 'not_known')], ['facts' => new SafetyFacts]],
    'an earlier prescription, 180 and 181 days old' => [['requires_prior_rx_days' => 180], ['priorDays' => ['c1' => '2026-07-18']], ['priorDays' => ['c1' => '2026-07-19']]],
    'all conditions of one row together' => [['age_below' => 18, 'label_not' => 'follow_up'], ['ageYears' => 17], ['ageYears' => 17, 'label' => 'follow_up']],
]);

it('takes a line without a known end as longer than every number of days', function (): void {
    expect(rxFired(['max_days' => 7], [], dose: RxFixtures::dose(days: 7)))->toBe([])
        ->and(rxFired(['max_days' => 7], [], dose: RxFixtures::dose(days: 8)))->toHaveCount(1)
        ->and(rxFired(['max_days' => 7], [], dose: RxFixtures::dose(days: null, untilNextVisit: true)))->toHaveCount(1)
        ->and(rxFired(['max_days' => 7], ['visitAfterDays' => 7], dose: RxFixtures::dose(days: null, untilNextVisit: true)))->toBe([]);
});

it('fires for a weekly medicine that is not written weekly', function (): void {
    expect(rxFired(['weekly_only' => true]))->toHaveCount(1)
        ->and(rxFired(['weekly_only' => true], [], dose: RxFixtures::dose(ScheduleKind::Weekly, days: 28)))->toBe([]);
});

it('takes the paper from outside that the doctor opened and confirmed as an earlier prescription', function (): void {
    expect(rxFired(['requires_prior_rx_days' => 180]))->toHaveCount(1)
        ->and(rxFired(['requires_prior_rx_days' => 180], [], prior: true))->toBe([]);
});

it('knows every condition the rule editor lets through', function (): void {
    $source = (string) file_get_contents((new ReflectionClass(MedicineRuleEntries::class))->getFileName());
    preg_match('/is not on the list \(([a-z_, ]+)\)/', $source, $found);

    foreach (explode(', ', $found[1]) as $condition) {
        expect(fn () => rxFired([$condition => match ($condition) {
            'mode' => 'video', 'label', 'label_not' => 'first', 'pregnancy', 'weekly_only' => true, default => 1
        }]))->not->toThrow(LogicException::class);
    }
    expect(fn () => rxFired(['weight_below' => 40]))->toThrow(LogicException::class);
});

it('tells every reason, and one refusal stops the line', function (): void {
    $found = (new RuleCheck)->findings(RxFixtures::oneCase(['rules' => [
        rxRow([], 'allow', 'O'), rxRow(['label' => 'first'], 'warn', 'B1', reason: 'First.'), rxRow(['mode' => 'video'], 'refuse', 'B2', reason: 'Second.'),
        rxRow(['mode' => 'audio'], 'refuse', reason: 'Not now.'),
    ]]));

    expect(array_column($found, 'level'))->toBe([Level::Tick, Level::Stop])
        ->and($found[0]->textEn)->toBe('alpha: First.')
        ->and($found[0]->asks)->toBe('in_person')
        ->and($found[1]->asks)->toBeNull()
        ->and($found[1]->sayDoNotStop)->toBeTrue();
});

it('asks a mixture for each of its contents, and the medicine itself', function (): void {
    $case = RxFixtures::oneCase(['rules' => [rxRow([], 'allow', content: 'alpha'), rxRow([], 'refuse', content: 'beta', reason: 'Beta.'), rxRow([], 'warn', content: null, medicineId: 'medicine-1', reason: 'This brand.')]], ['c1' => 'alpha', 'c2' => 'beta']);

    expect(array_map(static fn (Finding $one): string => $one->textEn, (new RuleCheck)->findings($case)))->toBe(['beta: Beta.', 'MEDICINE: This brand.']);
});

it('says "not sorted" for a content without a rule: a line on a practice machine, a stop on a real website', function (): void {
    [$practice] = (new RuleCheck)->findings(RxFixtures::oneCase(['isPractice' => true]));
    [$real] = (new RuleCheck)->findings(RxFixtures::oneCase(['isPractice' => false]));

    expect($practice->level)->toBe(Level::Quiet)->and($practice->kind)->toBe('not_checked')->and($real->level)->toBe(Level::Stop);
});

it('writes the number of the rule into the open code, never its condition', function (): void {
    [$one] = rxFired(['pregnancy' => true], ['facts' => new SafetyFacts(pregnancy: 'yes')]);

    expect($one->code)->toStartWith('rule:rule-')->and($one->code)->not->toContain('pregnan');
});

it('is asked by the whole checker: a refusal stops the prescription, a warning wants its tick', function (string $outcome, Level $level): void {
    RxFixtures::boot();
    $version = RxFixtures::draft(RxFixtures::ended());
    $item = RxFixtures::line($version, 'paracetamol');
    RxFixtures::rules([], [['generic_name' => 'paracetamol', 'list_tag' => 'A', 'on_violation' => $outcome, 'applies_when' => '{"mode": "video"}', 'reason_en' => 'Because of the test.', 'reason_bn' => 'পরীক্ষার জন্য।']]);
    $rules = array_values(array_filter(RxFixtures::check($version)->findings, static fn (Finding $one): bool => $one->kind === 'rule'));

    expect($rules)->toHaveCount(1)
        ->and($rules[0]->level)->toBe($level)
        ->and($rules[0]->itemId)->toBe($item->id)
        ->and($rules[0]->textEn)->toContain('Because of the test.');
})->with(['refuse' => ['refuse', Level::Stop], 'warn' => ['warn', Level::Tick]]);
