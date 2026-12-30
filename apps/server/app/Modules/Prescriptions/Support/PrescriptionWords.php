<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Modules\Prescriptions\Support\Words\PatientWords;
use App\Modules\Prescriptions\Support\Words\ReadFormat1;
use App\Modules\Prescriptions\Support\Words\RecordWords;
use App\Modules\Prescriptions\Support\Words\UnknownWordsFormat;
use App\Modules\Prescriptions\Support\Words\WriteFormat1;
use InvalidArgumentException;
use JsonException;
use Normalizer;

/**
 * The bytes that are signed, in two parts (plan-WP-17 decision 20): JSON with sorted keys, every number as text, Unicode in NFC, so
 * the same words always give the same bytes. They are stored and never built again. Both parts say `"format":1`; everybody who shows a
 * prescription reads it here, and the number chooses the reader. A number nobody knows is never guessed at.
 */
final class PrescriptionWords
{
    public const int FORMAT = 1;

    public function patientBytes(PatientWords $words): string
    {
        return $this->bytes(WriteFormat1::patient($words));
    }

    public function recordBytes(RecordWords $words): string
    {
        return $this->bytes(WriteFormat1::record($words));
    }

    /** @throws UnknownWordsFormat */
    public function readPatient(string $bytes): PatientWords
    {
        return ReadFormat1::patient($this->open($bytes, 'patient'));
    }

    /** @throws UnknownWordsFormat */
    public function readRecord(string $bytes): RecordWords
    {
        return ReadFormat1::record($this->open($bytes, 'record'));
    }

    /** What the preview showed and the tap on "sign" sends back: one hash over both parts. */
    public function wordsHash(string $patientBytes, string $recordBytes): string
    {
        return hash('sha256', hash('sha256', $patientBytes, true).hash('sha256', $recordBytes, true));
    }

    /** @param  array<string, mixed>  $words */
    private function bytes(array $words): string
    {
        return json_encode($this->inOrder(['format' => null, ...$words]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function inOrder(array $values, bool $isTop = true): array
    {
        $ordered = [];
        foreach ($values as $key => $value) {
            $ordered[$key] = match (true) {
                is_array($value) => $this->inOrder($value, false),
                is_string($value) => $this->text($value),
                is_int($value) => (string) $value,
                $value === null, is_bool($value) => $value,
                default => throw new InvalidArgumentException("The signed words hold text, whole numbers, yes and no, not \"{$key}\"."),
            };
        }
        if (! array_is_list($values)) {
            ksort($ordered, SORT_STRING);
        }
        if ($isTop) {
            // The one number that stays a number: it says how all the others are read.
            $ordered['format'] = self::FORMAT;
        }

        return $ordered;
    }

    private function text(string $value): string
    {
        $normal = Normalizer::normalize($value, Normalizer::FORM_C);

        return $normal === false ? throw new InvalidArgumentException('The signed words are not UTF-8 text.') : $normal;
    }

    /** @return array<string, mixed> */
    private function open(string $bytes, string $part): array
    {
        try {
            $words = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new UnknownWordsFormat;
        }
        if (! is_array($words) || ($words['format'] ?? null) !== self::FORMAT || ($words['part'] ?? null) !== $part) {
            throw new UnknownWordsFormat;
        }

        return $words;
    }
}
