<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\Models\SettingChange;
use App\Core\Settings\Models\SettingDefinition;
use App\Core\Settings\ScopeType;
use App\Core\Settings\SettingsService;
use App\Core\Settings\StepUpRequired;
use App\Core\Settings\WarningText;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Admin\Http\Requests\Settings\SaveSettingRequest;
use App\Modules\Admin\Http\Requests\Settings\SettingReasonRequest;
use App\Modules\Admin\Http\Requests\Settings\SettingValueRequest;
use App\Modules\Admin\Policies\SettingDefinitionPolicy;
use App\Modules\Admin\Support\SettingPages;
use App\Modules\Admin\Support\SettingProblem;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * AD-32 and AD-33 (plan-WP-09 decisions 3 to 11): the settings list, the editor with its overrides and scheduled
 * changes, and its four writes. Who may do what is SettingDefinitionPolicy (route `can:` and the list filter); the
 * service checks the edit permission and the step-up again on every write. A refused value goes back to the form
 * (errors `value`, or `setting` when there is nothing to remove or cancel), a stale page answers the `stale_write`
 * of decision 53 (SettingChangedMeanwhile renders it), a missing step-up the `step_up_required` problem.
 */
final class SettingsController
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly SettingDefinitionPolicy $policy,
        private readonly SettingPages $pages,
        private readonly Clock $clock,
    ) {}

    public function index(Request $request): Response
    {
        $held = $this->policy->heldKeys($this->user($request));
        $listed = fn (): Builder => SettingDefinitionPolicy::listed(SettingDefinition::query(), $held);

        $page = ListQuery::from($request)
            ->filters(['group' => 'group', 'q' => $this->matchWord(...), 'scope' => $this->atScope(...)])
            ->sorts('key')
            ->defaultSort('key')
            ->pages($listed());
        /** @var list<SettingDefinition> $definitions */
        $definitions = $page->data;
        $summaries = $this->settings->summaries(array_map(fn (SettingDefinition $definition): string => $definition->key, $definitions));
        $filter = $request->query('filter');
        $filter = is_array($filter) ? $filter : [];
        $echo = fn (string $name): ?string => is_string($filter[$name] ?? null) ? $filter[$name] : null;

        return Inertia::render('admin/settings/index', [
            'settings' => $page->through(fn (SettingDefinition $definition): array => $this->pages->listRow($held, $definition, $summaries[$definition->key]))->toArray(),
            'groups' => $this->pages->groups(array_values(array_map(strval(...), $listed()->distinct()->orderBy('group')->pluck('group')->all()))),
            'filters' => ['group' => $echo('group'), 'q' => $echo('q'), 'scope' => $echo('scope')],
        ]);
    }

    public function show(Request $request, SettingDefinition $setting): Response
    {
        $use = $request->query('use');

        return Inertia::render('admin/settings/show', $this->pages->show(
            $this->policy->heldKeys($this->user($request)),
            $setting,
            is_string($use) ? $use : null,
        ));
    }

    /** What a save would do, saving nothing (decision 8). */
    public function preview(SettingValueRequest $request, SettingDefinition $setting): JsonResponse
    {
        $this->refuseBrand($request, $setting);
        $preview = $this->settings->preview($setting->key, $request->input('value'), $request->scope(), $request->effectiveFrom(), $request->expectedVersion());

        return new JsonResponse([
            'value' => $preview['value'],
            'effect' => $preview['effect'],
            'effectiveFrom' => DhakaTime::toDhaka($preview['effectiveFrom'])->toIso8601String(),
            'problems' => array_map(fn (string $problem): string => SettingProblem::words($setting, $problem), $preview['problems']),
            'warnings' => array_map(fn (WarningText $warning): string => $warning->text(), $preview['warnings']),
        ]);
    }

    public function update(SaveSettingRequest $request, SettingDefinition $setting): HttpResponse
    {
        $this->refuseBrand($request, $setting);
        $from = $request->effectiveFrom();

        return $this->write($request, $setting, 'value', function () use ($request, $setting, $from): void {
            $this->settings->set($setting->key, $request->input('value'), $request->scope(), $request->reason(), $from, $request->expectedVersion());
        }, $this->isLater($from)
            ? Words::get('admin_settings.toast.scheduled', ['when' => DhakaTime::toDhaka($from ?? $this->clock->now())->format('d/m/Y H:i')])
            : Words::get('admin_settings.toast.saved'));
    }

    /** Remove an override: a `clear` change (decision 3). Never on global: the route answers 404. */
    public function clear(SettingReasonRequest $request, SettingDefinition $setting, string $scope, string $scopeId): HttpResponse
    {
        $type = ScopeType::tryFrom($scope);
        if ($type === null || $type === ScopeType::Global || ! in_array($type->value, $setting->scopeTypes(), true)) {
            abort(404);
        }
        $this->refuseBrand($request, $setting);
        $level = SettingValueRequest::scopeOf($type, strtolower($scopeId));

        return $this->write($request, $setting, 'setting', function () use ($request, $setting, $level): void {
            $this->settings->clear($setting->key, $level, $request->reason(), $request->effectiveFrom(), $request->expectedVersion());
        }, Words::get('admin_settings.toast.cleared'));
    }

    /** Cancel a scheduled change of this key (decision 5a); a change of another key answers 404. */
    public function cancel(SettingReasonRequest $request, SettingDefinition $setting, string $change): HttpResponse
    {
        $target = SettingChange::query()->whereKey(strtolower($change))->where('key', $setting->key)->first(['id']);
        if ($target === null) {
            abort(404);
        }
        $this->refuseBrand($request, $setting);

        return $this->write($request, $setting, 'setting', function () use ($request, $target): void {
            $this->settings->cancel($target->id, $request->reason(), $request->expectedVersion());
        }, Words::get('admin_settings.toast.cancelled'));
    }

    /** @param  Closure(): void  $save */
    private function write(Request $request, SettingDefinition $setting, string $field, Closure $save, string $toast): HttpResponse
    {
        try {
            $save();
        } catch (InvalidSettingValue $refused) {
            if ($refused->problem === InvalidSettingValue::SCOPE_TARGET_GONE) {
                // The target went after the form request saw it (review-B item 2): the answer of a missing target.
                throw ValidationException::withMessages(['scopeId' => [Words::get('admin_settings.error.no_target')]]);
            }
            if ($refused->problem === InvalidSettingValue::SECOND_PERSON) {
                // Not a fault of the value: it waits for somebody else (plan-WP-13 decision 47). The page shows the value of now.
                Inertia::flash('toast', ['type' => 'info', 'message' => Words::get('payment_errors.second_person_needed')]);

                return new RedirectResponse(SettingPages::showUrl($setting), 303);
            }
            if ($refused->problem === InvalidSettingValue::SECOND_PERSON_WAITS) {
                throw ValidationException::withMessages([$field => [Words::get('payment_errors.waits_already')]]);
            }
            throw ValidationException::withMessages([$field => [SettingProblem::words($setting, $refused->getMessage())]]);
        } catch (StepUpRequired) {
            // The route's step-up check already ran; the service asks again (plan-WP-07 decision 31).
            return AuthProblem::stepUpRequired()->render($request);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $toast]);

        return new RedirectResponse(SettingPages::showUrl($setting), 303);
    }

    /** Brand keys are written on AD-38 only (decision 10). */
    private function refuseBrand(Request $request, SettingDefinition $setting): void
    {
        if ($setting->step_up_class === 'brand') {
            abort(403);
        }
    }

    /**
     * filter[q]: a word of the key, or of its label in either language.
     *
     * @param  Builder<covariant Model>  $query
     */
    private function matchWord(Builder $query, string $word): void
    {
        $like = '%'.addcslashes($word, '%_\\').'%';
        $byLabel = [];
        foreach (SettingDefinition::query()->pluck('key') as $key) {
            foreach (['en', 'bn'] as $locale) {
                $label = __("settings_catalogue.{$key}.label", locale: $locale);
                if (is_string($label) && mb_stripos($label, $word) !== false) {
                    $byLabel[] = (string) $key;
                }
            }
        }
        $query->where('key', 'ilike', $like)->orWhereIn('key', $byLabel === [] ? [''] : array_values(array_unique($byLabel)));
    }

    /**
     * filter[scope]: keys that may hold an override at this scope type.
     *
     * @param  Builder<covariant Model>  $query
     */
    private function atScope(Builder $query, string $scope): void
    {
        $type = ScopeType::tryFrom($scope);
        if ($type === null) {
            throw InvalidListQuery::field('filter.scope', 'Not a scope type.');
        }
        $query->whereRaw('? = ANY(scope_types)', [$type->value]);
    }

    private function isLater(?CarbonImmutable $from): bool
    {
        return $from !== null && $from->greaterThan($this->clock->now());
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        if (! $user instanceof User) {
            abort(403);
        }

        return $user;
    }
}
