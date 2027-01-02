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
    /** @var array{version: string, phrases: array<string, list<string>>}|null a published list never changes, so it is read once */
    private ?array $list = null;

    public function __construct(private readonly DangerSignsNow $signs) {}

    public function in(string $text): bool
    {
        return $this->signsIn($text) !== [];
    }

    /** @return list<string> the ids of the signs that are written of */
    public function signsIn(string $text): array
    {
        $text = ' '.self::plain($text);
        $signs = [];
        foreach ($this->phrases() as $phrase => $ids) {
            if (str_contains($text, (string) $phrase)) {
                $signs = [...$signs, ...$ids];
            }
        }

        return array_values(array_unique($signs));
    }

    /** False: no list is published, so nothing is compared; the health page says it. */
    public function isListed(): bool
    {
        return $this->phrases() !== [];
    }

    /** @return array<string, list<string>> each phrase as phrase() writes it, with the signs it stands for */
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
                    $plain = self::phrase((string) $phrase);
                    if ($plain !== '') {
                        $phrases[$plain][] = $sign->id;
                    }
                }
            }
            $this->list = ['version' => $version, 'phrases' => $phrases];
        }

        return $this->list['phrases'];
    }

    /** A phrase as it is looked for: in Latin letters it begins with the space before its word, in Bangla it may stand inside one. */
    public static function phrase(string $phrase): string
    {
        $plain = self::plain($phrase);

        return (preg_match('/\A[a-z0-9]/', $plain) === 1 ? ' ' : '').$plain;
    }

    /** One spelling for everything that is compared. */
    public static function plain(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = mb_strtolower(Normalizer::normalize($text, Normalizer::FORM_C) ?: $text, 'UTF-8');
        // "can't" and "cant" are one word; joiners and marks nobody sees are nothing; everything else that is no letter is one space.
        $text = (string) preg_replace('/[\p{Cf}\'’ʼ`]+/u', '', $text);

        return trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $text));
    }
}
