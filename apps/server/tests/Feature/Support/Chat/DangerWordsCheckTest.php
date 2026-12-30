<?php

declare(strict_types=1);

use App\Modules\Support\Support\DangerWords;
use App\Modules\Support\Support\DangerWordsCheck;
use Illuminate\Support\Facades\DB;
use Tests\Support\FlowsFixtures;
use Tests\Support\SupportFixtures;

/* The health page is red while a danger word would wake nobody (plan-WP-15 decisions 22 and 34). */

beforeEach(function (): void {
    SupportFixtures::boot();
    SupportFixtures::wakes(1);
});

it('is green with a published list and a phone', function (): void {
    app(DangerWordsCheck::class)->run();
    expect(app(DangerWordsCheck::class)->name())->toBe('danger_words');
});

it('is red when nothing is compared, nobody is woken, or the phone is of a closed staff login', function (Closure $breaks, string $why): void {
    $breaks();
    app()->forgetInstance(DangerWords::class);

    expect(fn () => app(DangerWordsCheck::class)->run())->toThrow(RuntimeException::class, $why);
})->with([
    'no list' => [fn () => DB::table('rule_sets')->where('kind', 'danger_signs')->where('status', 'active')->update(['status' => 'retired']), 'no list'],
    'no phone' => [fn () => SupportFixtures::wakes(0), 'no phone'],
    'a phone without its number' => [fn () => DB::table('alarm_phones')->delete(), 'has no number'],
    'somebody who left' => [function (): void {
        $left = FlowsFixtures::login(['OPS'], phone: SupportFixtures::WAKES[0]);
        DB::table('users')->where('id', $left->id)->update(['account_kind' => 'staff', 'status' => 'locked']);
    }, 'closed staff login'],
]);
