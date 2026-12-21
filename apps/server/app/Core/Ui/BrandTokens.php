<?php

declare(strict_types=1);

namespace App\Core\Ui;

use App\Core\Color\Contrast;

/**
 * The seven brand colour tokens of `brand.colour_tokens` (spec/08, CR-12), distrusted at render time
 * because they land inside a <style> element (plan-WP-06 decisions 10 to 12, R8):
 * - each value must be #RRGGBB, each name one of the seven; anything else is dropped (design value used);
 * - safe() checks every text pair at 4.5:1 and replaces a failing pair as a whole with the design pair,
 *   then checks again and falls back to the whole design set if anything still fails;
 * - cssVariables() builds the Light CSS variables only from fixed names and checked values.
 * Problems are named (token and rule), never the stored value.
 */
final class BrandTokens
{
    /** Figma page 03 values; text = ink/900 (owner decision R13, spec/08 default carried as a CR). */
    public const array DESIGN = [
        'primary' => '#0E7C74',
        'on_primary' => '#FFFFFF',
        'ai' => '#5B47D6',
        'perk' => '#8A5F00',
        'danger' => '#C62828',
        'surface' => '#FFFFFF',
        'text' => '#0F1B2A',
    ];

    /** The step each scaled token's value stands for. */
    public const array BASE_STEPS = ['primary' => 600, 'ai' => 600, 'perk' => 700, 'danger' => 600];

    /** The Light steps the kit uses, with their exact Figma values (design/tokens/figma-tokens.json). */
    public const array DESIGN_SCALES = [
        'primary' => [50 => '#E7F5F3', 100 => '#CDEBE6', 200 => '#A9DFD8', 300 => '#7FD0C6', 400 => '#34B5A9',
            600 => '#0E7C74', 700 => '#0A5F59', 800 => '#08534E', 900 => '#053F3B'],
        'ai' => [50 => '#F1EEFF', 100 => '#DCD6FF', 600 => '#5B47D6', 700 => '#4636B8'],
        'perk' => [50 => '#FFF6DE', 100 => '#FBEBC0', 200 => '#F5D98A', 700 => '#8A5F00'],
        'danger' => [50 => '#FDECEC', 100 => '#F9D0D0', 600 => '#C62828', 700 => '#A51F1F'],
    ];

    /**
     * @param  array<string, string>  $values  every one of the seven names, #RRGGBB upper case
     * @param  list<string>  $problems
     */
    private function __construct(private readonly array $values, private readonly array $problems) {}

    public static function design(): self
    {
        return new self(self::DESIGN, []);
    }

    /** Reads the stored setting value; whatever cannot be used is dropped and named in problems(). */
    public static function fromSetting(mixed $value): self
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            return new self(self::DESIGN, ['brand.colour_tokens is not an object of tokens']);
        }

        $values = self::DESIGN;
        $problems = [];
        foreach ($value as $name => $colour) {
            if (! is_string($name) || ! array_key_exists($name, self::DESIGN)) {
                $problems[] = 'unknown token name dropped';

                continue;
            }
            if (! is_string($colour) || ! Contrast::isHex($colour)) {
                $problems[] = "{$name}: not a #RRGGBB colour";

                continue;
            }
            $values[$name] = strtoupper($colour);
        }

        return new self($values, $problems);
    }

    /** @return array<string, string> */
    public function values(): array
    {
        return $this->values;
    }

    /** @return list<string> */
    public function problems(): array
    {
        return $this->problems;
    }

    public function isDesign(): bool
    {
        return $this->values === self::DESIGN;
    }

    /** Every pair checked, failing pairs replaced as a whole; a still failing set falls back entirely. */
    public function safe(): self
    {
        $values = $this->values;
        $problems = $this->problems;

        foreach (self::pairs($values) as $name => [$foreground, $background, $tokens]) {
            if (! Contrast::passes($foreground, $background)) {
                $problems[] = "pair {$name} fails 4.5:1";
                foreach ($tokens as $token) {
                    $values[$token] = self::DESIGN[$token];
                }
            }
        }

        $checked = new self($values, $problems);
        if ($checked->failingPairs() !== []) {
            return new self(self::DESIGN, [...$problems, 'pairs still failing after the fallback: design set used']);
        }

        return $checked;
    }

    /** @return list<string> names of the pairs below 4.5:1 */
    public function failingPairs(): array
    {
        $failing = [];
        foreach (self::pairs($this->values) as $name => [$foreground, $background]) {
            if (! Contrast::passes($foreground, $background)) {
                $failing[] = $name;
            }
        }

        return $failing;
    }

    /**
     * Every pair of decision 12 with its ratio (two decimals) and whether it reaches 4.5:1, in the fixed pair order
     * (plan-WP-09 decision 25: the AD-38 contrast list and its preview).
     *
     * @return list<array{name: string, ratio: float, passes: bool}>
     */
    public function contrast(): array
    {
        $pairs = [];
        foreach (self::pairs($this->values) as $name => [$foreground, $background]) {
            $pairs[] = [
                'name' => $name,
                'ratio' => round(Contrast::ratio($foreground, $background), 2),
                'passes' => Contrast::passes($foreground, $background),
            ];
        }

        return $pairs;
    }

    /**
     * Light CSS variables: the derived scales and the theme tokens the brand drives.
     *
     * @return array<string, string>
     */
    public function cssVariables(): array
    {
        $vars = [];
        foreach (array_keys(self::BASE_STEPS) as $token) {
            foreach (ColourScale::forToken($token, $this->values[$token]) as $step => $hex) {
                $vars["--dorodi-{$token}-{$step}"] = $hex;
            }
        }

        $vars['--text-on-primary'] = $this->values['on_primary'];
        $vars['--surface-card'] = $this->values['surface'];
        $vars['--surface-raised'] = $this->values['surface'];
        $vars['--text-primary'] = $this->values['text'];

        return $vars;
    }

    /**
     * Pairs of decision 12: name => [foreground, background, tokens reset together on failure].
     *
     * @param  array<string, string>  $v
     * @return array<string, array{0: string, 1: string, 2: list<string>}>
     */
    private static function pairs(array $v): array
    {
        $primary = ColourScale::forToken('primary', $v['primary']);

        return [
            'text on surface' => [$v['text'], $v['surface'], ['text', 'surface']],
            'text on primary/50' => [$v['text'], $primary[50], ['text', 'primary']],
            'on_primary on primary' => [$v['on_primary'], $v['primary'], ['on_primary', 'primary']],
            'white on ai' => ['#FFFFFF', $v['ai'], ['ai']],
            'white on danger' => ['#FFFFFF', $v['danger'], ['danger']],
            'white on perk' => ['#FFFFFF', $v['perk'], ['perk']],
            'primary/700 on surface' => [$primary[700], $v['surface'], ['primary', 'surface']],
        ];
    }
}
