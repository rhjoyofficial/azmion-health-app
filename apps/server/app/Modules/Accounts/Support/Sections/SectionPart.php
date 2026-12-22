<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Sections;

use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * What an M01 or M02 section puts into an export under its key (plan-WP-08 decision 30): `resources` (FHIR R4-shaped,
 * for data.json), `lines` (label and parts, for summary.html) and `files` (name => text, the frozen consent texts).
 * A part is one of two kinds: a string is the person's own data, shown as it is whatever it looks like; `word('sex.female')`
 * is a word of `lang/json/accounts_export`, written in the person's language when the page is built.
 *
 * The erase side of these sections is wave 2 (group F): until then erase() refuses loudly, never skips in silence.
 */
final class SectionPart
{
    /** @var list<array<string, mixed>> */
    private array $resources = [];

    /** @var list<array{label: string, parts: list<string|array{word: string}>}> */
    private array $lines = [];

    /** @var array<string, string> */
    private array $files = [];

    /** @param array<string, mixed> $resource */
    public function resource(array $resource): self
    {
        $this->resources[] = $resource;

        return $this;
    }

    /** @return array{word: string} */
    public static function word(string $name): array
    {
        return ['word' => $name];
    }

    /** @param  string|array{word: string}|null  ...$parts */
    public function line(string $label, string|array|null ...$parts): self
    {
        $parts = array_values(array_filter($parts, fn (string|array|null $part): bool => $part !== null && $part !== ''));
        if ($parts !== []) {
            $this->lines[] = ['label' => $label, 'parts' => $parts];
        }

        return $this;
    }

    public function file(string $name, string $text): self
    {
        $this->files[$name] = $text;

        return $this;
    }

    /** @return array{resources: list<array<string, mixed>>, lines: list<array{label: string, parts: list<string|array{word: string}>}>, files: array<string, string>} */
    public function toArray(): array
    {
        return ['resources' => $this->resources, 'lines' => $this->lines, 'files' => $this->files];
    }

    /** A day as the export writes it, by the clock of Bangladesh (a date without a time stays the same day). */
    public static function day(mixed $at): ?string
    {
        return $at === null ? null : DhakaTime::toDhaka(CarbonImmutable::parse((string) $at))->format('Y-m-d');
    }

    /** A moment as the export writes it (UTC, to the second). */
    public static function moment(mixed $at): ?string
    {
        return $at === null ? null : CarbonImmutable::parse((string) $at)->utc()->toIso8601ZuluString();
    }

    public static function notBuilt(string $key): LogicException
    {
        return new LogicException("the erase side of the section {$key} is not built yet (plan-WP-08 decision 33, wave 2)");
    }
}
