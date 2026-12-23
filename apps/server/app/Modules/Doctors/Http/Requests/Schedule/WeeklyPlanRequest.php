<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Schedule;

use App\Core\Http\ProblemValidation;
use App\Core\Ui\Words;
use App\Modules\Doctors\Support\WeeklyPlan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The whole weekly plan (plan-WP-11 decision 32), for the preview, the save of the doctor, the save by staff and the API:
 * { effective_from, blocks: [{ weekday 1 to 7, start, end, slot_minutes, modes, speciality_id }], version, reason }. No
 * block at all is a plan too: no weekly hours. The day, the version and the own specialities are the Action's to check.
 *
 * @phpstan-import-type Block from WeeklyPlan
 */
final class WeeklyPlanRequest extends FormRequest
{
    use ProblemValidation, StaffReason;

    /** The range of the setting `consult.default_minutes`; every time stands on a mark of 5 minutes. */
    public const int MIN_MINUTES = 5;

    public const int MAX_MINUTES = 60;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'effective_from' => ['required', 'string', 'date_format:Y-m-d'],
            'blocks' => ['present', 'array', 'list', 'max:'.WeeklyPlan::MAX_BLOCKS],
            'blocks.*' => ['array:weekday,start,end,slot_minutes,modes,speciality_id'],
            'blocks.*.weekday' => ['required', 'integer', 'between:1,7'],
            'blocks.*.start' => ['required', 'string', 'regex:/\A([01]\d|2[0-3]):[0-5][05]\z/'],
            // 24:00 is the end of the day: a block that ends at midnight would else lose its last consult.
            'blocks.*.end' => ['required', 'string', 'regex:/\A(([01]\d|2[0-3]):[0-5][05]|24:00)\z/'],
            'blocks.*.slot_minutes' => ['required', 'integer', 'between:'.self::MIN_MINUTES.','.self::MAX_MINUTES, 'multiple_of:5'],
            'blocks.*.modes' => ['required', 'array', 'list', 'min:1', 'max:2'],
            'blocks.*.modes.*' => ['required', 'string', Rule::in(['video', 'audio'])],
            'blocks.*.speciality_id' => ['nullable', 'string', 'uuid'],
            ...$this->reasonRules(),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'effective_from' => Words::get('schedule.field.effective_from'),
            'blocks' => Words::get('schedule.field.blocks'),
            'blocks.*.weekday' => Words::get('schedule.field.weekday'),
            'blocks.*.start' => Words::get('schedule.field.start'),
            'blocks.*.end' => Words::get('schedule.field.end'),
            'blocks.*.slot_minutes' => Words::get('schedule.field.minutes'),
            'blocks.*.modes' => Words::get('schedule.field.modes'),
            'blocks.*.speciality_id' => Words::get('schedule.field.speciality'),
            'reason' => Words::get('schedule.field.reason'),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $blocks = $this->blocks();
            foreach ($blocks as $index => $block) {
                $length = self::minutes($block['end']) - self::minutes($block['start']);
                if ($length <= 0) {
                    $validator->errors()->add("blocks.{$index}.end", Words::get('schedule.error.end_before_start'));
                } elseif ($length % $block['slot_minutes'] !== 0) {
                    $validator->errors()->add("blocks.{$index}.end", Words::get('schedule.error.whole_consults', ['n' => $block['slot_minutes']]));
                }
                if (count(array_unique($block['modes'])) !== count($block['modes'])) {
                    $validator->errors()->add("blocks.{$index}.modes", Words::get('schedule.error.mode_twice'));
                }
                foreach (array_slice($blocks, 0, $index) as $earlier) {
                    if ($earlier['weekday'] === $block['weekday'] && self::minutes($earlier['start']) < self::minutes($block['end'])
                        && self::minutes($earlier['end']) > self::minutes($block['start'])) {
                        $validator->errors()->add("blocks.{$index}.start", Words::get('schedule.error.blocks_overlap'));
                        break;
                    }
                }
            }
        }];
    }

    public function effectiveFrom(): string
    {
        return (string) $this->input('effective_from');
    }

    /** @return list<Block> */
    public function blocks(): array
    {
        /** @var list<array{weekday: int|string, start: string, end: string, slot_minutes: int|string, modes: list<string>, speciality_id?: string|null}> $blocks */
        $blocks = $this->input('blocks', []);

        return array_map(fn (array $block): array => [
            'weekday' => (int) $block['weekday'],
            'start' => $block['start'],
            'end' => $block['end'],
            'slot_minutes' => (int) $block['slot_minutes'],
            'modes' => array_values($block['modes']),
            'speciality_id' => isset($block['speciality_id']) ? strtolower($block['speciality_id']) : null,
        ], $blocks);
    }

    /** The version the page was read with: the header of an app, else the field, which a page sends as the number it got. */
    public function sentVersion(): ?string
    {
        $sent = $this->headers->get('If-Match') ?? $this->input('version');

        return is_string($sent) || is_int($sent) ? (string) $sent : null;
    }

    private static function minutes(string $clock): int
    {
        return (int) substr($clock, 0, 2) * 60 + (int) substr($clock, 3, 2);
    }
}
