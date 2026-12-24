<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Requests;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use App\Modules\Vault\Support\VaultItemKind;
use Closure;
use DateTimeImmutable;
use Normalizer;

/**
 * Title, kind and day of a paper, the same for a new one and for Edit (plan-WP-18 decision 17). The words of a refusal name the
 * rule and never what was typed.
 */
trait PaperFields
{
    /** Line breaks, control signs, and the signs that turn the direction of the text around. */
    private const string NOT_IN_A_TITLE = '/[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    protected function prepareForValidation(): void
    {
        $title = $this->input('title');
        if (is_string($title)) {
            $trimmed = preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $title) ?? $title;
            $this->merge(['title' => Normalizer::normalize($trimmed, Normalizer::FORM_C) ?: $trimmed]);
        }
    }

    /** @return array<string, list<mixed>> */
    protected function paperRules(): array
    {
        return [
            'title' => ['required', $this->must(fn (mixed $title): bool => is_string($title) && mb_check_encoding($title, 'UTF-8') && mb_strlen($title) <= 120
                && preg_match(self::NOT_IN_A_TITLE, $title) === 0 && preg_match('/[^\p{C}\p{Z}]/u', $title) === 1, 'vault.form.title')],
            'kind' => ['required', $this->must(fn (mixed $kind): bool => is_string($kind) && in_array(VaultItemKind::tryFrom($kind), VaultItemKind::choices(), true), 'vault.form.kind')],
            'occurred_on' => ['required', $this->must(self::isDay(...), 'vault.form.occurred_on')],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'title.required' => Words::get('vault.form.title'),
            'kind.required' => Words::get('vault.form.kind'),
            'occurred_on.required' => Words::get('vault.form.occurred_on'),
        ];
    }

    /** @param  Closure(mixed): bool  $isRight */
    private function must(Closure $isRight, string $words): Closure
    {
        return function (string $field, mixed $value, Closure $fail) use ($isRight, $words): void {
            if (! $isRight($value)) {
                $fail(Words::get($words));
            }
        };
    }

    /** A real day from 1900 to today in Dhaka. */
    private static function isDay(mixed $value): bool
    {
        $day = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;

        return $day !== false && $day->format('Y-m-d') === $value && $value >= '1900-01-01' && $value <= DhakaTime::date(app(Clock::class)->now());
    }
}
