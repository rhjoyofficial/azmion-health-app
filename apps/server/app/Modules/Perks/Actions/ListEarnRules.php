<?php

declare(strict_types=1);

namespace App\Modules\Perks\Actions;

use App\Core\Http\ETag;
use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Support\BookedWith;
use App\Modules\Payments\Contracts\PerkTerms;
use App\Modules\Payments\Support\TwoPeople;
use App\Modules\Perks\Http\Support\PerkOffice;
use App\Modules\Perks\Models\TokenEarnRule;
use App\Modules\Perks\Support\EarnRules;
use App\Modules\Perks\Support\OfficeRights;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** The rules for earning tokens, newest first, with what each one gives for one consult today. */
final readonly class ListEarnRules
{
    /** The consult in the example, unless the rule begins above it or ends below it. */
    private const int EXAMPLE_TAKA = 500;

    public function __construct(private SettingsService $settings, private TwoPeople $people, private EarnRules $rules, private BookedWith $doctors, private Clock $clock) {}

    /**
     * @return array<string, mixed> EarnRulesPage
     *
     * @throws InvalidListQuery 422
     */
    public function handle(User $viewer, Request $request): array
    {
        $page = ListQuery::from($request)->defaultSort('-created_at')->cursor(TokenEarnRule::query());
        $mayChange = OfficeRights::may($viewer);

        return ['rules' => ['data' => $this->rows(new Collection($page->data), $mayChange), 'meta' => $page->meta],
            'makeUrl' => $mayChange ? PerkOffice::RULES : null, 'today' => DhakaTime::date($this->clock->now()),
            'defaultPerTaka' => $this->settings->int('tokens.default_earn_per_taka'), 'mostBp' => $this->settings->int('tokens.max_earn_bp'),
            'specialities' => $mayChange ? $this->choices() : []];
    }

    /**
     * @param  Collection<int, TokenEarnRule>  $rules
     * @return list<array<string, mixed>> of EarnRuleRow
     */
    private function rows(Collection $rules, bool $mayChange): array
    {
        $ids = array_values($rules->map(static fn (TokenEarnRule $rule): string => $rule->id)->all());
        $waits = $this->people->waiting(PerkTerms::RULE, $ids);
        $versions = ETag::ofMany('token_earn_rules', $ids);
        $doctors = $this->doctors->doctors(array_values($rules->pluck('doctor_id')->filter()->unique()->all()));
        $specialities = Speciality::query()->whereKey($rules->pluck('speciality_id')->filter()->unique())->pluck(self::nameColumn(), 'id');
        $now = $this->clock->now();

        return array_values($rules->map(function (TokenEarnRule $rule) use ($waits, $versions, $doctors, $specialities, $mayChange, $now): array {
            $isOver = $rule->valid_to?->lessThanOrEqualTo($now) === true;
            $isWaiting = isset($waits[$rule->id]);
            $url = static fn (bool $may, string $way): ?string => $mayChange && $may ? PerkOffice::RULES."/{$rule->id}/{$way}" : null;
            $example = min(max(self::EXAMPLE_TAKA, $rule->min_amount_taka ?? 0), $rule->max_amount_taka ?? PHP_INT_MAX);

            return ['id' => $rule->id, 'version' => $versions[$rule->id], 'name' => $rule->name, 'isOn' => $rule->is_active, 'isOver' => $isOver, 'isWaiting' => $isWaiting,
                'tokensPerTaka' => $rule->tokens_per_taka, 'fixedTokens' => $rule->fixed_tokens, 'exampleTaka' => $example, 'exampleTokens' => $this->rules->tokens($rule, $example),
                'bookingKind' => $rule->booking_kind, 'mode' => $rule->mode, 'minTaka' => $rule->min_amount_taka, 'maxTaka' => $rule->max_amount_taka,
                // An erased doctor has no name any more; the rule still says that it is for one doctor.
                'isForDoctor' => $rule->doctor_id !== null, 'doctor' => $doctors[$rule->doctor_id]['name'] ?? null, 'speciality' => $specialities[$rule->speciality_id] ?? null,
                'priority' => $rule->priority, 'from' => DhakaTime::date($rule->valid_from), 'until' => $rule->valid_to === null ? null : DhakaTime::date($rule->valid_to->subMicrosecond()),
                'onUrl' => $url(! $rule->is_active && ! $isOver && ! $isWaiting, 'on'), 'offUrl' => $url($rule->is_active, 'off')];
        })->all());
    }

    /** @return list<array{id: string, name: string}> */
    private function choices(): array
    {
        $name = self::nameColumn();

        return array_values(Speciality::query()->where('is_active', true)->orderBy('sort')->orderBy('id')->get(['id', $name])
            ->map(static fn (Speciality $row): array => ['id' => $row->id, 'name' => (string) $row->getAttribute($name)])->all());
    }

    private static function nameColumn(): string
    {
        return app()->getLocale() === 'bn' ? 'name_bn' : 'name_en';
    }
}
