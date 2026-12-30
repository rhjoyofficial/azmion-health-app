<?php

declare(strict_types=1);

namespace App\Modules\AI\Work;

use App\Modules\AI\Contracts\AiAbout;
use App\Modules\AI\Contracts\AiInputs;
use App\Modules\AI\Contracts\AiWork;
use App\Modules\AI\Contracts\UnreadableAnswer;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiJob;

/** The try of the office (AD-31): a fixed sentence that is about nobody. Only whether and how fast the AI answers is kept. */
final class EvaluationWork implements AiWork
{
    /** A sentence of ours, never one somebody typed. */
    public const string SENTENCE = 'This is a test of the AI service. Please answer.';

    public function kind(): AiKind
    {
        return AiKind::Evaluation;
    }

    /** The vendor that is tried. */
    public function subjectType(): string
    {
        return 'ai_vendor';
    }

    public function promptVersion(): string
    {
        return 'try-1';
    }

    public function about(string $subjectId): AiAbout
    {
        return new AiAbout;
    }

    public function inputs(string $subjectId, AiAbout $about): AiInputs
    {
        return new AiInputs(['sentence' => self::SENTENCE], 'en');
    }

    public function store(AiJob $job, AiAbout $about, array $result): void
    {
        if (array_keys($result) !== ['text'] || ! is_string($result['text']) || $result['text'] === '') {
            throw new UnreadableAnswer('text');
        }
    }
}
