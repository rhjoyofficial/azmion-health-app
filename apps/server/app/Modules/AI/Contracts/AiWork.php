<?php

declare(strict_types=1);

namespace App\Modules\AI\Contracts;

use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiJob;

/**
 * One kind of work for the AI. Tag the class with AiWork::TAG; RunTask asks it. Everything here is asked again at each step, so a form
 * that was changed, a doctor who changed and a person who said no are seen in time.
 */
interface AiWork
{
    public const string TAG = 'ai.work';

    public function kind(): AiKind;

    /** `ai_jobs.subject_type` */
    public function subjectType(): string;

    /** The number of the wording and of the way the answer is read; a new wording gets a new one. */
    public function promptVersion(): string;

    /** Null: what it was about is gone, or belongs to nobody who could read the answer. */
    public function about(string $subjectId): ?AiAbout;

    /** Null: there is nothing to read. */
    public function inputs(string $subjectId, AiAbout $about): ?AiInputs;

    /**
     * Keeps the answer. Called inside the transaction that ends the job, after consult and job are held.
     *
     * @param  array<string, mixed>  $result
     *
     * @throws UnreadableAnswer the answer has not the form of this kind
     */
    public function store(AiJob $job, AiAbout $about, array $result): void;
}
