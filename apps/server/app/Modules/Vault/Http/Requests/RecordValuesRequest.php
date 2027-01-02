<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use App\Modules\Vault\Actions\Values\RecordObservations;
use App\Modules\Vault\Support\NewValue;
use App\Modules\Vault\Support\ValueSource;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * One to ten numbers of one save (plan-WP-18 decision 26). The number stays the text that was typed: whether it can be is asked by the
 * Action, whose refusal says what to do about a true and extreme one.
 */
final class RecordValuesRequest extends FormRequest
{
    use ProblemValidation;

    public function authorize(): bool
    {
        $source = ValueSource::tryFrom($this->string('source')->toString());

        return $source === null || $this->user()?->can($source->permission()) === true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $range = ['bail', 'nullable', 'string', 'max:20'];

        return [
            'source' => ['bail', 'required', Rule::enum(ValueSource::class)],
            'vault_item_id' => ['bail', 'nullable', 'uuid', 'required_if:source,report', 'prohibited_unless:source,report'],
            'values' => ['bail', 'required', 'array', 'list', 'max:'.RecordObservations::MAX],
            'values.*' => ['array:type_id,number,observed_at,ref_low,ref_high'],
            'values.*.type_id' => ['bail', 'required', 'uuid'],
            'values.*.number' => ['bail', 'required', 'string', 'max:20'],
            'values.*.observed_at' => ['bail', 'required', 'string', 'regex:/^\\d{4}-\\d\\d-\\d\\dT\\d\\d:\\d\\d(:\\d\\d(\\.\\d{1,6})?)?(Z|[+-]\\d\\d:\\d\\d)?$/', 'date'],
            'values.*.ref_low' => $range,
            'values.*.ref_high' => $range,
            'pressure_checked' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'values.*.number.*' => Words::get('vault_values.form.number_missing'),
            'values.*.observed_at.*' => Words::get('vault_values.form.time_missing'),
            'values.*.type_id.*' => Words::get('vault_errors.value_type_unknown'),
            'values.required' => Words::get('vault_values.form.nothing'),
            'values.max' => Words::get('vault_values.form.too_many', ['max' => RecordObservations::MAX]),
        ];
    }

    public function source(): ValueSource
    {
        return ValueSource::from($this->string('source')->toString());
    }

    public function vaultItemId(): ?string
    {
        return $this->filled('vault_item_id') ? strtolower($this->string('vault_item_id')->toString()) : null;
    }

    /** The reader was asked about the two numbers of the pressure and said that they are right. */
    public function isPressureRight(): bool
    {
        return $this->boolean('pressure_checked');
    }

    /** @return list<NewValue> */
    public function values(): array
    {
        /** @var list<array{type_id: string, number: string, observed_at: string, ref_low?: string|null, ref_high?: string|null}> $rows */
        $rows = $this->validated('values');

        return array_map(fn (array $row): NewValue => new NewValue(
            strtolower($row['type_id']), trim($row['number']), self::moment($row['observed_at']), self::range($row['ref_low'] ?? null), self::range($row['ref_high'] ?? null),
        ), $rows);
    }

    /** Without a zone it is the clock on the wall in Dhaka, as the field of the page gives it. */
    private static function moment(string $text): CarbonImmutable
    {
        return preg_match('/(Z|[+-]\\d\\d:\\d\\d)$/', $text) === 1 ? CarbonImmutable::parse($text)->utc() : CarbonImmutable::parse($text, DhakaTime::ZONE)->utc();
    }

    private static function range(?string $text): ?string
    {
        return $text === null || trim($text) === '' ? null : trim($text);
    }
}
