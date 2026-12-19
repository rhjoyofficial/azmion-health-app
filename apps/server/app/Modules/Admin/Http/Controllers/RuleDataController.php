<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetRefused;
use App\Core\RuleSets\RuleSetService;
use App\Core\RuleSets\RuleSetStatus;
use App\Core\Settings\StepUpRequired;
use App\Core\Ui\Words;
use App\Modules\Admin\Http\Requests\RuleData\RuleDraftRequest;
use App\Modules\Admin\Http\Requests\RuleData\RuleNoteRequest;
use App\Modules\Admin\Support\RuleDataPages;
use App\Modules\Foundation\Support\AuthProblem;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * AD-25 to AD-27 and AD-35 (plan-WP-09 decisions 12 to 21): the versions of one kind, one version with its entries,
 * its diff, and the moves of a version (new draft, submit, send back, publish). Every route serves one kind (its
 * `ruleKind` default) and finds a version under that kind only. Who may: the route's `can:` key, then RuleSetService
 * again (decision 14). A refusal goes back to the page under `set` (or `publish` with the list of problems), a missing
 * step-up answers the `step_up_required` problem.
 */
final class RuleDataController
{
    public function __construct(
        private readonly RuleSetService $rules,
        private readonly RuleDataPages $pages,
    ) {}

    public function index(Request $request): Response
    {
        $kind = $this->kind($request);
        $page = ListQuery::from($request)
            ->sorts()
            ->defaultSort('-version_no')
            ->pages(RuleSet::query()->where('kind', $kind->value));
        /** @var list<RuleSet> $sets */
        $sets = $page->data;
        $rows = $this->pages->versionRows($sets);
        $canManage = $this->rules->canManage();

        return Inertia::render('admin/rule-data/index', [
            'kind' => $kind->value,
            'versions' => ['data' => $rows, 'meta' => $page->meta, 'links' => $page->links],
            'canManage' => $canManage,
            'actions' => ['createDraft' => $canManage ? RuleDataPages::listUrl($kind) : null],
        ]);
    }

    public function show(Request $request, string $set): Response
    {
        $kind = $this->kind($request);
        $version = RuleDataPages::set($kind, $set);
        $handler = $this->rules->entries($kind);
        $canManage = $this->rules->canManage();
        $editable = RuleDataPages::editable($version, $canManage);
        $reviewable = $canManage && $version->status === RuleSetStatus::InReview;
        $url = fn (string $tail): string => RuleDataPages::setUrl($version, $tail);
        $q = $request->query('filter');
        $q = is_array($q) && is_string($q['q'] ?? null) ? $q['q'] : null;

        $entries = $handler->list($version, ListQuery::from($request))->through(fn (array $row): array => [
            'id' => $row['id'],
            'values' => array_diff_key($row, ['id' => true]),
            'updateUrl' => $editable ? $url('entries/'.$row['id']) : null,
            'deleteUrl' => $editable ? $url('entries/'.$row['id']) : null,
        ]);

        return Inertia::render('admin/rule-data/show', [
            'kind' => $kind->value,
            'set' => [
                ...$this->pages->versionRows([$version])[0],
                'changeNote' => $version->change_note,
                'sendBackReason' => $this->rules->lastSendBackReason($version),
            ],
            'columns' => RuleDataPages::columns($handler),
            'entries' => $entries->toArray(),
            'filters' => ['q' => $q],
            'canManage' => $canManage,
            'write' => ['stepUp' => true],
            'actions' => [
                'addEntry' => $editable ? $url('entries') : null,
                'reorder' => $editable && $handler->ordered() ? $url('entries/reorder') : null,
                'import' => $editable ? $url('import') : null,
                'submit' => $editable ? $url('submit') : null,
                'sendBack' => $reviewable ? $url('send-back') : null,
                'publish' => $reviewable ? $url('publish') : null,
                'diff' => $url('diff'),
                // Served by the lead's history route (decision 48, plan step 4).
                'history' => $url('history'),
                'back' => RuleDataPages::listUrl($kind),
            ],
        ]);
    }

    public function diff(Request $request, string $set): Response
    {
        $kind = $this->kind($request);
        $version = RuleDataPages::set($kind, $set);
        $diff = $this->rules->diff($version);

        return Inertia::render('admin/rule-data/diff', [
            'kind' => $kind->value,
            'set' => $this->pages->versionRows([$version])[0],
            'against' => $diff->against === null ? null : $this->pages->versionRows([$diff->against])[0],
            'added' => $diff->added,
            'removed' => $diff->removed,
            'changed' => $diff->changed,
            'actions' => ['back' => RuleDataPages::setUrl($version)],
        ]);
    }

    /** A new draft, empty or a copy of the active version of the kind. */
    public function store(RuleDraftRequest $request): HttpResponse
    {
        $kind = $this->kind($request);
        $active = $request->copyActive()
            ? RuleSet::query()->where('kind', $kind->value)->where('status', RuleSetStatus::Active->value)->first()
            : null;
        if ($request->copyActive() && $active === null) {
            throw ValidationException::withMessages(['copyActive' => [Words::get('admin_rules.error.no_active')]]);
        }

        $draft = null;
        $answer = $this->attempt($request, 'set', function () use ($kind, $request, $active, &$draft): void {
            $draft = $this->rules->createDraft($kind, $request->title(), $request->changeNote(), $active);
        });

        return $answer ?? $this->done($draft instanceof RuleSet ? RuleDataPages::setUrl($draft) : RuleDataPages::listUrl($kind), 'admin_rules.toast.created');
    }

    public function submit(RuleNoteRequest $request, string $set): HttpResponse
    {
        $version = RuleDataPages::set($this->kind($request), $set);

        return $this->attempt($request, 'set', fn () => $this->rules->submit($version, $request->changeNote()))
            ?? $this->done(RuleDataPages::setUrl($version), 'admin_rules.toast.submitted');
    }

    public function sendBack(RuleNoteRequest $request, string $set): HttpResponse
    {
        $version = RuleDataPages::set($this->kind($request), $set);

        return $this->attempt($request, 'set', fn () => $this->rules->sendBack($version, $request->reason()))
            ?? $this->done(RuleDataPages::setUrl($version), 'admin_rules.toast.sent_back');
    }

    public function publish(Request $request, string $set): HttpResponse
    {
        $version = RuleDataPages::set($this->kind($request), $set);

        return $this->attempt($request, 'publish', fn () => $this->rules->publish($version))
            ?? $this->done(RuleDataPages::setUrl($version), 'admin_rules.toast.published');
    }

    private function kind(Request $request): RuleSetKind
    {
        return RuleDataPages::kind($request->route()?->defaults['ruleKind'] ?? null);
    }

    /**
     * Run a move; null when it went through, the answer otherwise (a refusal becomes a form error under $field with
     * the problems below it, a missing step-up the step_up_required problem).
     */
    private function attempt(Request $request, string $field, Closure $move): ?HttpResponse
    {
        try {
            $move();
        } catch (RuleSetRefused $refused) {
            throw ValidationException::withMessages([$field => [$refused->getMessage(), ...$refused->problems]]);
        } catch (StepUpRequired) {
            // The route's step-up check already ran; the service asks again (decision 13).
            return AuthProblem::stepUpRequired()->render($request);
        }

        return null;
    }

    private function done(string $to, string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get($toast)]);

        return new RedirectResponse($to, 303);
    }
}
