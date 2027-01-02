<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions;

use App\Core\Health\Checks\AiServiceCheck;
use App\Core\Settings\Models\SettingDefinition;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\AI\Actions\Changes\ShowChanges;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Support\AiUsage;
use App\Modules\AI\Support\Breaker;
use App\Modules\AI\Support\MayAnswer;
use App\Modules\AI\Work\BriefWork;
use App\Modules\AI\Work\ConsultDraftWork;
use App\Modules\AI\Work\VoiceNoteWork;
use Carbon\CarbonImmutable;

/**
 * The page "AI" of the office (AD-31): is it there, what is switched on, what it did and cost. No patient, no doctor and no word anybody
 * said. A switch is changed on its own page under Settings, where the right, the reason, the history and the second step are already.
 */
final class ShowAiOffice
{
    public const string CHANGE = 'ai.switches.change';

    public const string USAGE = 'ai.usage.read';

    public const array CAPABILITIES = [BriefWork::SWITCH, VoiceNoteWork::SWITCH, ConsultDraftWork::SWITCH];

    private const array SETTINGS = [...self::CAPABILITIES, 'ai.brief_minutes_before', 'ai.vendor_mode', 'ai.daily_budget_usd_micros'];

    public function __construct(
        private readonly SettingsService $settings,
        private readonly AiUsage $usage,
        private readonly AiServiceCheck $service,
        private readonly Breaker $breaker,
        private readonly MayAnswer $answer,
        private readonly Clock $clock,
    ) {}

    /** @return array<string, mixed> AdminAiPage (ai-pages.d.ts) */
    public function handle(User $user, ?string $month): array
    {
        $thisMonth = CarbonImmutable::parse(DhakaTime::date($this->clock->now()), 'UTC')->startOfMonth();
        $asked = $month !== null && preg_match('/\A20\d\d-(?:0[1-9]|1[0-2])\z/', $month) === 1 ? CarbonImmutable::parse("{$month}-01", 'UTC') : $thisMonth;
        $asked = $asked->greaterThan($thisMonth) ? $thisMonth : $asked;
        $mayChange = $user->can(self::CHANGE);

        return [
            'month' => $asked->format('Y-m'),
            'previousUrl' => '/admin/ai?month='.$asked->subMonth()->format('Y-m'),
            'nextUrl' => $asked->lessThan($thisMonth) ? '/admin/ai?month='.$asked->addMonth()->format('Y-m') : null,
            'usage' => $user->can(self::USAGE) ? $this->usage->month($asked) : null,
            'state' => $mayChange ? $this->state() : null,
            'switches' => $mayChange ? $this->switches($user) : null,
            'changesUrl' => $user->can(ShowChanges::PERMISSION) ? '/admin/ai/changes' : null,
            'testUrl' => $mayChange && $user->can('settings.edit') ? '/admin/ai/test' : null,
        ];
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        $vendor = $this->answer->vendor(AiKind::PreVisitBrief);
        $no = $this->answer->no(AiKind::PreVisitBrief, $vendor);
        $last = AiJob::query()->whereNull('consult_id')->where('kind', AiKind::Evaluation->value)->where('subject_type', 'ai_vendor')->orderByDesc('id')->first(['id', 'status', 'error', 'finished_at', 'created_at']);

        return [
            'isThere' => $this->service->hasAnswered(),
            'isPractice' => $vendor?->kind === 'fake',
            'mayAnswer' => $no === null,
            'stopped' => array_values(array_filter(self::CAPABILITIES, $this->breaker->isStopped(...))),
            'today' => $this->usage->today(self::CAPABILITIES),
            'lastTest' => $last === null ? null : ['status' => $last->status, 'at' => ($last->finished_at ?? $last->created_at)->toIso8601ZuluString()],
        ];
    }

    /** @return list<array{key: string, label: string, isOn: bool|null, url: string|null}> */
    private function switches(User $user): array
    {
        $definitions = SettingDefinition::query()->whereIn('key', self::SETTINGS)->get()->keyBy('key');
        $rows = [];
        foreach (self::SETTINGS as $key) {
            $definition = $definitions->get($key);
            if ($definition !== null) {
                $value = $this->settings->get($key);
                $rows[] = [
                    'key' => $key, 'label' => (string) __("settings_catalogue.{$key}.label"), 'isOn' => is_bool($value) ? $value : null,
                    'url' => $user->can('update', $definition) ? "/admin/settings/{$key}" : null,
                ];
            }
        }

        return $rows;
    }
}
