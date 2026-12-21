<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetService;
use App\Modules\Admin\Http\Controllers\RecordHistoryController;
use App\Modules\Admin\Http\Controllers\RuleDataController;
use App\Modules\Admin\Http\Controllers\RuleEntryController;
use App\Modules\Admin\Support\RuleDataPages;
use Illuminate\Support\Facades\Route;

// Group C (rules): /admin/rule-data, one literal list route per kind and the draft, entry, import, diff, submit,
// send-back and publish routes (plan-WP-09 decisions 12 to 21, the route table). Each kind's URL word is literal
// (decision 46: the menu test matches one item to one literal route and one `can:` key) and the route names its kind
// in the `ruleKind` default; a version is found under its own kind only (404 otherwise). Reading needs
// admin.clinical_rules.read, every change admin.clinical_rules.manage (checked again inside RuleSetService, decision
// 14); publish asks a fresh step-up after the permission; the CSV import counts against the upload limiter. The
// history page of a version (.../{set}/history, decision 48, plan step 4) asks the read key, like the version page.

$read = 'can:'.RuleSetService::READ;
$manage = 'can:'.RuleSetService::MANAGE;

foreach (RuleDataPages::WORDS as $kind => $word) {
    Route::prefix('admin/rule-data/'.$word)
        ->middleware(['auth', 'device-session', 'surface:admin', 'idle'])
        ->name('admin.rule-data.'.$word.'.')
        ->whereUuid(['set', 'entry'])
        ->group(function () use ($kind, $read, $manage): void {
            $serves = fn (Illuminate\Routing\Route $route) => $route->defaults('surface', 'admin')->defaults('ruleKind', $kind);

            $serves(Route::get('/', [RuleDataController::class, 'index'])->middleware([$read, 'throttle:api'])->name('index'));
            $serves(Route::post('/', [RuleDataController::class, 'store'])->middleware([$manage, 'throttle:api'])->name('store'));
            $serves(Route::get('{set}', [RuleDataController::class, 'show'])->middleware([$read, 'throttle:api'])->name('show'));
            $serves(Route::get('{set}/diff', [RuleDataController::class, 'diff'])->middleware([$read, 'throttle:api'])->name('diff'));
            $serves(Route::get('{set}/history', [RecordHistoryController::class, 'ruleSet'])->middleware([$read, 'throttle:api'])->name('history'));
            $serves(Route::post('{set}/submit', [RuleDataController::class, 'submit'])->middleware([$manage, 'throttle:api'])->name('submit'));
            $serves(Route::post('{set}/send-back', [RuleDataController::class, 'sendBack'])->middleware([$manage, 'throttle:api'])->name('send-back'));
            $serves(Route::post('{set}/publish', [RuleDataController::class, 'publish'])->middleware([$manage, 'step_up', 'throttle:api'])->name('publish'));

            $serves(Route::post('{set}/entries', [RuleEntryController::class, 'store'])->middleware([$manage, 'throttle:api'])->name('entries.store'));
            $serves(Route::post('{set}/entries/reorder', [RuleEntryController::class, 'reorder'])->middleware([$manage, 'throttle:api'])->name('entries.reorder'));
            $serves(Route::patch('{set}/entries/{entry}', [RuleEntryController::class, 'update'])->middleware([$manage, 'throttle:api'])->name('entries.update'));
            $serves(Route::delete('{set}/entries/{entry}', [RuleEntryController::class, 'destroy'])->middleware([$manage, 'throttle:api'])->name('entries.destroy'));
            $serves(Route::post('{set}/import', [RuleEntryController::class, 'import'])->middleware([$manage, 'throttle:upload'])->name('import'));
        });
}
