<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Cms;

use App\Core\Http\ProblemValidation;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

/**
 * POST /admin/cms/entries/{entry}/publish (plan-WP-09 decisions 41 and 43): { versionId, scheduledFor?, asFinal? }.
 * scheduledFor is a Dhaka wall-clock time "YYYY-MM-DD HH:MM" in the future (stored in UTC); without it the version is
 * published now. asFinal ("Publish as final") is ADM's, with a fresh step-up (PublishCmsVersion checks both).
 */
final class PublishCmsRequest extends FormRequest
{
    use ProblemValidation;

    private ?CarbonImmutable $at = null;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'versionId' => ['required', 'uuid'],
            'scheduledFor' => ['nullable', 'string', 'max:19'],
            'asFinal' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $unknown = Words::get('admin_cms.error.version_unknown');
        $format = Words::get('admin_cms.error.schedule_format');

        return ['versionId.required' => $unknown, 'versionId.uuid' => $unknown, 'scheduledFor.string' => $format, 'scheduledFor.max' => $format];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $typed = $this->input('scheduledFor');
            if (! is_string($typed) || $typed === '' || $validator->errors()->has('scheduledFor')) {
                return;
            }
            try {
                $this->at = DhakaTime::fromDhaka($typed);
            } catch (InvalidArgumentException) {
                $validator->errors()->add('scheduledFor', Words::get('admin_cms.error.schedule_format'));

                return;
            }
            if ($this->at->lessThanOrEqualTo(app(Clock::class)->now())) {
                $validator->errors()->add('scheduledFor', Words::get('admin_cms.error.schedule_past'));
            }
        }];
    }

    public function versionId(): string
    {
        return strtolower((string) $this->validated('versionId'));
    }

    public function scheduledFor(): ?CarbonImmutable
    {
        return $this->at;
    }

    public function asFinal(): bool
    {
        return $this->boolean('asFinal');
    }
}
