<?php

declare(strict_types=1);

namespace App\Modules\AI\Support\Helper;

use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\Vault\Reads\OwnReportValues;
use App\Modules\Vault\Support\DangerAnswer;
use App\Modules\Vault\Support\ShownValue;
use Illuminate\Support\Collection;

/**
 * A value of an own report, read back (FR-AIP-03, plan-WP-21 point 18): number, unit, day and the range the report prints. No AI, no colour and
 * no word about what it means. As with a medicine the stored words are neutral, and the right is asked at each reading.
 */
final readonly class ReportValues
{
    public const string SWITCH = 'helper.report_reader';

    public const string SOURCE = 'observation';

    public function __construct(private OwnReportValues $values, private SettingsService $settings) {}

    public function isOn(): bool
    {
        return $this->settings->fresh(self::SWITCH) === true;
    }

    /** @return list<array{id: string, nameBn: string, nameEn: string, at: string}> the buttons */
    public function all(User $user, string $personId): array
    {
        return $this->isOn() ? $this->values->all($user, $personId) : [];
    }

    public function pressed(User $user, AiChatSession $talk, string $valueId): ?ShownValue
    {
        return $this->values->of($user, $talk->person_id, [strtolower($valueId)])[strtolower($valueId)] ?? null;
    }

    /**
     * @param  Collection<int, AiChatMessage>  $lines
     * @return array<string, array{kind: 'question'|'value'|'beyond_normal', text: string}> by id of the line, only lines about a value
     */
    public function of(User $reader, AiChatSession $talk, Collection $lines): array
    {
        $lines = $lines->where('source_type', self::SOURCE);
        if ($lines->isEmpty()) {
            return [];
        }
        $values = $this->values->of($reader, $talk->person_id, array_values($lines->pluck('source_id')->filter()->unique()->all()));
        $language = HelperReplies::language($reader->id);
        $shown = [];
        foreach ($lines as $line) {
            $value = $values[$line->source_id] ?? null;
            $isMe = $line->role === 'user';
            $shown[$line->id] = match (true) {
                $value === null => ['kind' => $isMe ? 'question' : 'value', 'text' => HelperReplies::aValue($reader->id)],
                $isMe => ['kind' => 'question', 'text' => $value->nameIn($language)],
                // The answer of the check may have changed since the line was written.
                self::isForDoctor($value) => ['kind' => 'beyond_normal', 'text' => HelperReplies::words($language, 'helper_replies.beyond_normal', [])],
                default => ['kind' => 'value', 'text' => self::sentence($value, $language)],
            };
        }

        return $shown;
    }

    /** Read out is only what was checked and is not dangerous, or a kind without danger limits. No default: a new answer has to be decided here. */
    public static function isForDoctor(ShownValue $value): bool
    {
        return $value->row->is_critical || match ($value->answer) {
            DangerAnswer::Checked, DangerAnswer::NoLimits => false,
            DangerAnswer::AgeNotCovered, DangerAnswer::TooOld, DangerAnswer::NotSent, null => true,
        };
    }

    /** The figures stay as the paper prints them. */
    private static function sentence(ShownValue $value, string $language): string
    {
        $range = match (true) {
            $value->low !== null && $value->high !== null => 'range',
            $value->low !== null => 'from',
            $value->high !== null => 'up_to',
            default => 'no_range',
        };

        return implode(' ', [
            HelperReplies::words($language, 'helper_replies.value.number', ['name' => $value->nameIn($language), 'number' => trim("{$value->number} {$value->row->unit}"),
                'day' => DhakaTime::toDhaka($value->row->observed_at)->format('d/m/Y')]),
            HelperReplies::words($language, "helper_replies.value.{$range}", ['low' => (string) $value->low, 'high' => (string) $value->high]),
            ...($value->answer === DangerAnswer::NoLimits ? [HelperReplies::words($language, 'helper_replies.value.no_limits', [])] : []),
            HelperReplies::words($language, 'helper_replies.value.no_meaning', []),
        ]);
    }
}
