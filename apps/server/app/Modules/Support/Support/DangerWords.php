<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Modules\Support\Actions\DangerSignsNow;
use App\Modules\Support\Models\DangerSign;
use Normalizer;

/**
 * Does somebody write of a danger (plan-WP-15 decision 22)? The words are compared with the phrases of the danger signs that the
 * medical lead has published, both languages, in one spelling: NFC, small letters, no joiners, no marks between the words.
 *
 * Wide on purpose: a phrase counts from the beginning of a word on, whatever follows it ("chest pains"), and a Bangla one also inside
 * a word. A hit never blocks what was written. A list of words misses things, so 999 stands above every field in any case.
 */
final class DangerWords
{
    /** @var array{version: string, phrases: list<string>}|null a published list never changes, so it is read once */
    private ?array $list = null;

    public function __construct(private readonly DangerSignsNow $signs) {}

    public function in(string $text): bool
    {
        $text = ' '.self::plain($text);

        return array_any($this->phrases(), fn (string $phrase): bool => str_contains($text, $phrase));
    }

    /** False: no list is published, so nothing is compared; the health page says it. */
    public function isListed(): bool
    {
        return $this->phrases() !== [];
    }

    /** @return list<string> as in() looks for them: a phrase in Latin letters begins with the space before its word */
    private function phrases(): array
    {
        $version = $this->signs->version();
        if ($version === null) {
            return [];
        }
        if ($this->list === null || $this->list['version'] !== $version) {
            $phrases = [];
            foreach (DangerSign::query()->where('rule_set_id', $version)->get(['id', 'ai_trigger_phrases_bn', 'ai_trigger_phrases_en']) as $sign) {
                foreach ([...$sign->ai_trigger_phrases_bn, ...$sign->ai_trigger_phrases_en] as $phrase) {
                    $plain = self::plain((string) $phrase);
                    if ($plain !== '') {
                        $phrases[(preg_match('/\A[a-z0-9]/', $plain) === 1 ? ' ' : '').$plain] = true;
                    }
                }
            }
            $this->list = ['version' => $version, 'phrases' => array_map(strval(...), array_keys($phrases))];
        }

        return $this->list['phrases'];
    }

    private static function plain(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = mb_strtolower(Normalizer::normalize($text, Normalizer::FORM_C) ?: $text, 'UTF-8');
        // "can't" and "cant" are one word; joiners and marks nobody sees are nothing; everything else that is no letter is one space.
        $text = (string) preg_replace('/[\p{Cf}\'’ʼ`]+/u', '', $text);

        return trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $text));
    }
}
