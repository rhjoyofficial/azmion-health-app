<?php

declare(strict_types=1);

namespace App\Http\Dev;

use App\Core\Http\ListQuery;
use App\Core\Settings\Models\SettingDefinition;
use App\Core\Ui\UiOverrides;
use App\Core\Ui\UiPreferences;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The UI kit gallery (plan-WP-06 decision 29). Query switches, each allow-listed: lang=bn|en,
 * theme=light|night|device, digits=latin|bangla, large=1, low=1, brand=alt (an alternative token set run
 * through the real BrandTokens checks, CR-12 end to end) and, on layout pages,
 * state=filled|empty|loading|error|partial|offline.
 */
final class UiKitController
{
    public const array LAYOUTS = ['website', 'patient', 'console', 'admin', 'lite'];

    public const array STATES = ['filled', 'empty', 'loading', 'error', 'partial', 'offline'];

    /** The alternative brand of the gallery switch: a purple primary, the rest from the design. */
    public const array ALT_BRAND = ['primary' => '#6B3FA0'];

    public function index(Request $request): Response
    {
        $this->applySwitches($request);

        return Inertia::render('dev/ui-kit', [
            'switches' => $this->switches($request),
            // A closure: a partial reload (only: ['demoTable']) runs only this query.
            'demoTable' => fn (): array => $this->demoTable($request),
        ]);
    }

    /**
     * The live validation form of the gallery (group F): a real FormRequest, so the server's
     * messages show in the page language. Valid input just goes back.
     */
    public function validate(UiKitValidateRequest $request): RedirectResponse
    {
        abort_unless(DevRoutes::enabled(), 404);

        return back();
    }

    public function layout(Request $request, string $layout): Response
    {
        $this->applySwitches($request);
        $state = $request->query('state');

        return Inertia::render("dev/ui-kit/layouts/{$layout}", [
            'switches' => $this->switches($request),
            'state' => in_array($state, self::STATES, true) ? $state : 'filled',
        ]);
    }

    /**
     * The DataTable demo over the real setting_definitions table through the real ListQuery
     * (server sort, filters, pages; R6). Low data on and no ?limit: the first page has
     * low_data.page_size rows (R6 e), the pattern module controllers follow.
     *
     * @return array<string, mixed>
     */
    private function demoTable(Request $request): array
    {
        $prefs = UiPreferences::for($request);
        $list = ListQuery::from($request)
            ->filters([
                'q' => fn (Builder $query, string $value) => $query->where('key', 'ilike', '%'.addcslashes($value, '%_\\').'%'),
                'group' => 'group',
                'type' => 'type',
            ])
            ->sorts('key', 'group', 'type')
            ->defaultSort('key');

        if ($prefs->lowData()) {
            $list = $list->defaultLimit($prefs->lowDataPageSize());
        }

        return $list
            ->pages(SettingDefinition::query()->select(['key', 'group', 'type', 'takes_effect', 'is_sensitive']))
            ->through(fn (SettingDefinition $definition): array => [
                'key' => $definition->key,
                'group' => $definition->group,
                'type' => $definition->type,
                'takes_effect' => $definition->takes_effect,
                'is_sensitive' => $definition->is_sensitive,
            ])
            ->toArray();
    }

    private function applySwitches(Request $request): void
    {
        abort_unless(DevRoutes::enabled(), 404);

        $lang = $request->query('lang');
        $digits = $request->query('digits');
        $theme = $request->query('theme');

        UiOverrides::apply($request, new UiOverrides(
            locale: in_array($lang, ['bn', 'en'], true) ? $lang : null,
            digits: in_array($digits, ['latin', 'bangla'], true) ? $digits : null,
            theme: match ($theme) {
                'night' => 'dark',
                'light' => 'light',
                'device' => 'system',
                default => null,
            },
            largeText: $request->query('large') === '1' ? true : null,
            lowData: $request->query('low') === '1' ? true : null,
            brandTokens: $request->query('brand') === 'alt' ? self::ALT_BRAND : null,
        ));
    }

    /** @return array<string, string|null> the raw switch values the gallery echoes in its links */
    private function switches(Request $request): array
    {
        $switches = [];
        foreach (['lang', 'theme', 'digits', 'large', 'low', 'brand'] as $key) {
            $value = $request->query($key);
            $switches[$key] = is_string($value) && preg_match('/\A[a-z0-9]{1,10}\z/', $value) === 1 ? $value : null;
        }

        return $switches;
    }
}
