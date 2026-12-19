<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Areas;

use App\Core\Http\ProblemValidation;
use App\Core\Ui\Words;
use App\Modules\Admin\Actions\SetCoverage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * PUT /admin/areas/coverage (plan-WP-09 decision 22): { changes: [{ area_id, in_coverage, version }] (1 to 500, each
 * area once, each a division, district or upazila), reason (1 to 500) }. Each `version` is the row ETag the page
 * showed; an old one is refused by the Action as stale_write (decision 53).
 */
final class SetCoverageRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'changes' => ['required', 'array', 'list', 'min:1', 'max:'.SetCoverage::MAX_CHANGES],
            'changes.*' => ['array:area_id,in_coverage,version'],
            'changes.*.area_id' => ['bail', 'required', 'string', 'uuid', Rule::exists('areas', 'id')->whereIn('level', SetCoverage::LEVELS)],
            'changes.*.in_coverage' => ['required', 'boolean'],
            'changes.*.version' => ['required', 'string', 'max:64'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $changes = $this->input('changes');
            if (! is_array($changes) || $validator->errors()->has('changes')) {
                return;
            }
            $ids = array_map(fn (mixed $change): string => is_array($change) ? strtolower((string) ($change['area_id'] ?? '')) : '', $changes);
            if (count($ids) !== count(array_unique($ids))) {
                $validator->errors()->add('changes', Words::get('admin_areas.error.twice'));
            }
        }];
    }

    /** @return list<array{area_id: string, in_coverage: bool, version: string}> */
    public function changes(): array
    {
        /** @var list<array{area_id: string, in_coverage: mixed, version: string}> $changes */
        $changes = $this->validated('changes');

        return array_map(fn (array $change): array => [
            'area_id' => (string) $change['area_id'],
            'in_coverage' => filter_var($change['in_coverage'], FILTER_VALIDATE_BOOLEAN),
            'version' => (string) $change['version'],
        ], $changes);
    }

    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }
}
