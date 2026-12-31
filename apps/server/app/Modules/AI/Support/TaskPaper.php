<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Core\Crypto\AiSignature;
use App\Core\Settings\SettingsService;
use App\Modules\AI\Contracts\AiAbout;
use App\Modules\AI\Contracts\AiInputs;
use App\Modules\AI\Contracts\AiWork;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\AiVendor;

/** The body of a task as the service wants it (openapi.yaml, JobRequest), and the hash that says whether it is still the same one. */
final readonly class TaskPaper
{
    public string $body;

    /** 32 raw bytes, as `ai_jobs.input_hash`. */
    public string $hash;

    private function __construct(string $body, public AiInputs $inputs)
    {
        $this->body = $body;
        $this->hash = hash('sha256', $body."\n".$inputs->soundHash, binary: true);
    }

    public static function write(AiJob $job, AiVendor $vendor, AiWork $work, AiAbout $about, AiInputs $inputs, int $limitSeconds): self
    {
        return new self(json_encode([
            'id' => $job->id,
            'kind' => $work->kind()->value,
            'adapter' => $vendor->key,
            'prompt_version' => $work->promptVersion(),
            'language' => $inputs->language,
            'case' => AiSignature::caseName($about->consultId ?? (string) $job->subject_id),
            'limit_seconds' => $limitSeconds,
            'inputs' => $inputs->values,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $inputs);
    }

    /** How long this kind may take from its first sending to its answer: `ai.answer_seconds`, and less where a patient waits. */
    public static function limit(SettingsService $settings, AiWork $work): int
    {
        return $work->kind()->isTalk() ? $settings->int('ai.helper.answer_seconds') : (int) $settings->json('ai.answer_seconds')[$work->kind()->pace()];
    }
}
