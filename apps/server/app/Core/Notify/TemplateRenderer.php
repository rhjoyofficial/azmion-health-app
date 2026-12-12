<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Time\DigitStyle;

/**
 * Fills `{{placeholder}}` in template text (spec/02 notification_templates.body).
 *
 * - A placeholder with no value is refused (MissingPlaceholder): a half-filled message never goes out.
 * - Values the template does not use are ignored, because one set of values feeds every channel's template and a
 *   short SMS text uses fewer of them than the in-app text.
 * - Values are text or whole numbers. Whole numbers are written in the digit style (BR-12); text is put in as given,
 *   so callers pass money and dates already formatted (MoneyFormat, DateFormat) and codes stay as they are.
 * - One pass: a value that itself contains `{{x}}` is never filled again.
 * - Output is plain text for every channel (in-app, push, SMS, and email sent as text/plain), so there is no markup
 *   to escape. A channel that ever sends HTML must escape the values itself.
 */
final class TemplateRenderer
{
    private const string PLACEHOLDER = '/\{\{\s*([a-z][a-z0-9_]*)\s*\}\}/';

    /**
     * @param  array<string, mixed>  $values
     */
    public function render(string $text, array $values, DigitStyle $digits = DigitStyle::Latin): string
    {
        $missing = array_values(array_diff($this->placeholders($text), array_keys($values)));
        if ($missing !== []) {
            throw MissingPlaceholder::for($missing);
        }

        return (string) preg_replace_callback(
            self::PLACEHOLDER,
            fn (array $match): string => $this->value($match[1], $values[$match[1]], $digits),
            $text,
        );
    }

    /**
     * A title is one line: line breaks and runs of spaces become one space.
     *
     * @param  array<string, mixed>  $values
     */
    public function renderTitle(string $text, array $values, DigitStyle $digits = DigitStyle::Latin): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $this->render($text, $values, $digits)));
    }

    /**
     * The placeholder names in the text, each once, in order of first use.
     *
     * @return list<string>
     */
    public function placeholders(string $text): array
    {
        preg_match_all(self::PLACEHOLDER, $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    private function value(string $name, mixed $value, DigitStyle $digits): string
    {
        return match (true) {
            is_int($value) => $digits->apply((string) $value),
            is_string($value) => $value,
            default => throw InvalidPlaceholderValue::for($name, $value),
        };
    }
}
