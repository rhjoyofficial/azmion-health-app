<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetImportFailed;
use App\Core\RuleSets\RuleSetRefused;
use App\Core\RuleSets\RuleSetService;
use App\Core\Ui\Words;
use App\Modules\Admin\Http\Requests\RuleData\RuleEntryRequest;
use App\Modules\Admin\Http\Requests\RuleData\RuleImportRequest;
use App\Modules\Admin\Http\Requests\RuleData\RuleReorderRequest;
use App\Modules\Admin\Support\RuleDataPages;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * The entries of a draft (plan-WP-09 decisions 19 and 20): add, change, remove, reorder, and load a CSV file. The
 * kind's handler checks the cells; its errors come back keyed `values.<column>`. An import answers its problems under
 * `file` (the summary) and `line.<n>` (each line's messages), and asks `confirmReplace` first when the draft already
 * holds entries. Any other refusal (the version is no draft, the entry is not in it) comes back under `set`.
 */
final class RuleEntryController
{
    public function __construct(private readonly RuleSetService $rules) {}

    public function store(RuleEntryRequest $request, string $set): RedirectResponse
    {
        $draft = $this->draft($request, $set);
        $this->attempt(fn () => $this->rules->writeEntry($draft, null, $request->cells()), 'values.');

        return $this->done($draft, 'admin_rules.toast.entry_added');
    }

    public function update(RuleEntryRequest $request, string $set, string $entry): RedirectResponse
    {
        $draft = $this->draft($request, $set);
        $this->attempt(fn () => $this->rules->writeEntry($draft, $entry, $request->cells()), 'values.');

        return $this->done($draft, 'admin_rules.toast.entry_changed');
    }

    public function destroy(Request $request, string $set, string $entry): RedirectResponse
    {
        $draft = $this->draft($request, $set);
        $this->attempt(fn () => $this->rules->deleteEntry($draft, $entry));

        return $this->done($draft, 'admin_rules.toast.entry_removed');
    }

    public function reorder(RuleReorderRequest $request, string $set): RedirectResponse
    {
        $draft = $this->draft($request, $set);
        $this->attempt(fn () => $this->rules->reorderEntries($draft, $request->ids()));

        return $this->done($draft, 'admin_rules.toast.reordered');
    }

    public function import(RuleImportRequest $request, string $set): RedirectResponse
    {
        $draft = $this->draft($request, $set);
        $handler = $this->rules->entries($draft->kind);
        if (! $request->confirmsReplace() && $handler->rows($draft) !== []) {
            throw ValidationException::withMessages(['confirmReplace' => [Words::get('admin_rules.error.confirm_replace')]]);
        }

        try {
            $this->attempt(fn () => $this->rules->import($draft, $request->contents()));
        } catch (RuleSetImportFailed $failed) {
            $errors = ['file' => [$failed->getMessage()]];
            foreach ($failed->lines as $line) {
                $errors['line.'.$line['line']] = $line['messages'];
            }

            throw ValidationException::withMessages($errors);
        }

        return $this->done($draft, 'admin_rules.toast.imported');
    }

    private function draft(Request $request, string $set): RuleSet
    {
        $kind = RuleDataPages::kind($request->route()?->defaults['ruleKind'] ?? null);

        return RuleDataPages::set($kind, $set);
    }

    /**
     * Run a write; the handler's field errors come back under $prefix.<column>, any other refusal under `set`.
     */
    private function attempt(Closure $write, string $prefix = ''): void
    {
        try {
            $write();
        } catch (ValidationException $invalid) {
            $errors = [];
            foreach ($invalid->errors() as $field => $messages) {
                $errors[$prefix.$field] = $messages;
            }

            throw ValidationException::withMessages($errors);
        } catch (RuleSetRefused $refused) {
            throw ValidationException::withMessages(['set' => [$refused->getMessage()]]);
        }
    }

    private function done(RuleSet $draft, string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get($toast)]);

        return new RedirectResponse(RuleDataPages::setUrl($draft), 303);
    }
}
