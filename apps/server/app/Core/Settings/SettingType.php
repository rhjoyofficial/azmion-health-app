<?php

declare(strict_types=1);

namespace App\Core\Settings;

use Illuminate\Support\Str;

/**
 * The value types of `setting_definitions.type` (spec/08 section 0) and what each one accepts.
 *
 * How a definition's limits read per type:
 * - int, duration, money_taka, bp: min_value / max_value bound the number. money_taka and bp are never negative, bp at most 10000.
 * - text: min_value / max_value bound the length in characters; `allowed` (a list) names the only values.
 * - enum: `allowed` (a list) names the only values.
 * - text_list: min_value / max_value bound the item count; `allowed` (a list) names the only items.
 * - int_list: min_value / max_value bound the item count; `allowed` = {"item_min": n, "item_max": n} bounds each item.
 * - json: an object or list; `allowed` = {"required_keys": [...]}; min_value / max_value bound every whole number inside.
 * - file: a file id (uuid); `allowed` = {"nullable": true} also accepts null (meaning a bundled default, e.g. brand.logo_file).
 */
enum SettingType: string
{
    case Bool = 'bool';
    case Int = 'int';
    case MoneyTaka = 'money_taka';
    case Bp = 'bp';
    case Text = 'text';
    case TextList = 'text_list';
    case IntList = 'int_list';
    case Enum = 'enum';
    case Json = 'json';
    case File = 'file';
    case Duration = 'duration';

    private const int BP_MAX = 10000;

    private const string CONTROL_CHARACTERS = 'must not hold control characters (line breaks, tabs)';

    /** Why the value does not fit this type and the definition's limits, or null when it fits. */
    public function problem(mixed $value, mixed $min, mixed $max, mixed $allowed): ?string
    {
        return match ($this) {
            self::Bool => is_bool($value) ? null : 'must be true or false',
            self::Int, self::Duration, self::MoneyTaka, self::Bp => $this->numberProblem($value, $min, $max),
            self::Text => $this->textProblem($value, $min, $max, $allowed),
            self::Enum => is_string($value) && is_array($allowed) && in_array($value, $allowed, true)
                ? null
                : 'must be one of: '.implode(', ', $this->listOfStrings($allowed)),
            self::TextList => $this->textListProblem($value, $min, $max, $allowed),
            self::IntList => $this->intListProblem($value, $min, $max, $allowed),
            self::Json => $this->jsonProblem($value, $min, $max, $allowed),
            self::File => $this->fileProblem($value, $allowed),
        };
    }

    private function fileProblem(mixed $value, mixed $allowed): ?string
    {
        if ($value === null && is_array($allowed) && ($allowed['nullable'] ?? false) === true) {
            return null;
        }

        return is_string($value) && Str::isUuid($value) ? null : 'must be a file id';
    }

    private function numberProblem(mixed $value, mixed $min, mixed $max): ?string
    {
        if (! is_int($value)) {
            return 'must be a whole number';
        }
        if (($this === self::MoneyTaka || $this === self::Bp) && $value < 0) {
            return 'must not be negative';
        }
        if ($this === self::Bp && $value > self::BP_MAX) {
            return 'must be at most '.self::BP_MAX.' (100%)';
        }

        return self::rangeProblem($value, $min, $max, '');
    }

    private function textProblem(mixed $value, mixed $min, mixed $max, mixed $allowed): ?string
    {
        if (! is_string($value)) {
            return 'must be text';
        }
        if (self::hasControlCharacters($value)) {
            return self::CONTROL_CHARACTERS;
        }
        if (is_array($allowed) && ! in_array($value, $allowed, true)) {
            return 'must be one of: '.implode(', ', $this->listOfStrings($allowed));
        }

        return self::rangeProblem(mb_strlen($value), $min, $max, ' characters long');
    }

    private function textListProblem(mixed $value, mixed $min, mixed $max, mixed $allowed): ?string
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return 'must be a list';
        }
        foreach ($value as $item) {
            if (! is_string($item)) {
                return 'must hold text items only';
            }
            if (self::hasControlCharacters($item)) {
                return self::CONTROL_CHARACTERS;
            }
            if (is_array($allowed) && ! in_array($item, $allowed, true)) {
                return "may not hold {$item}; allowed: ".implode(', ', $this->listOfStrings($allowed));
            }
        }

        return self::duplicateProblem($value) ?? self::rangeProblem(count($value), $min, $max, ' items');
    }

    private function intListProblem(mixed $value, mixed $min, mixed $max, mixed $allowed): ?string
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return 'must be a list';
        }
        $itemMin = is_array($allowed) ? ($allowed['item_min'] ?? null) : null;
        $itemMax = is_array($allowed) ? ($allowed['item_max'] ?? null) : null;
        foreach ($value as $item) {
            if (! is_int($item)) {
                return 'must hold whole numbers only';
            }
            $problem = self::rangeProblem($item, $itemMin, $itemMax, '');
            if ($problem !== null) {
                return "each item {$problem}";
            }
        }

        return self::duplicateProblem($value) ?? self::rangeProblem(count($value), $min, $max, ' items');
    }

    private function jsonProblem(mixed $value, mixed $min, mixed $max, mixed $allowed): ?string
    {
        if (! is_array($value)) {
            return 'must be an object or a list';
        }
        $required = is_array($allowed) ? ($allowed['required_keys'] ?? []) : [];
        $required = is_array($required) ? $required : [];
        foreach ($required as $key) {
            if (! array_key_exists($key, $value)) {
                return "must have the key {$key}";
            }
        }

        // plan-WP-09 decision 9 (review R23): a json value with a min or max is a map or list of whole numbers. Every
        // leaf is then a whole number (no text, true or null), and where its keys are named, it has no other key.
        $numbers = is_int($min) || is_int($max);
        if ($numbers && $required !== []) {
            foreach (array_keys($value) as $key) {
                if (! in_array($key, $required, true)) {
                    return "may not have the key {$key}";
                }
            }
        }

        $problem = null;
        array_walk_recursive($value, function (mixed $leaf) use ($min, $max, $numbers, &$problem): void {
            if ($problem !== null) {
                return;
            }
            if (is_float($leaf) || ($numbers && ! is_int($leaf))) {
                $problem = 'must hold whole numbers only';
            } elseif (is_int($leaf)) {
                $outside = self::rangeProblem($leaf, $min, $max, '');
                $problem = $outside === null ? null : "each number {$outside}";
            }
        });

        return $problem;
    }

    /** plan-WP-09 decision 9: a text value never holds a control character (Unicode Cc: line breaks, tabs, DEL, C1). */
    private static function hasControlCharacters(string $text): bool
    {
        return preg_match('/\p{Cc}/u', $text) === 1;
    }

    private static function rangeProblem(int $n, mixed $min, mixed $max, string $unit): ?string
    {
        if (is_int($min) && $n < $min) {
            return "must be at least {$min}{$unit}";
        }
        if (is_int($max) && $n > $max) {
            return "must be at most {$max}{$unit}";
        }

        return null;
    }

    /** @param  list<mixed>  $items */
    private static function duplicateProblem(array $items): ?string
    {
        return count($items) === count(array_unique($items, SORT_REGULAR)) ? null : 'must not repeat an item';
    }

    /** @return list<string> */
    private function listOfStrings(mixed $items): array
    {
        return is_array($items) ? array_values(array_filter($items, is_string(...))) : [];
    }
}
