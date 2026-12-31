<?php

declare(strict_types=1);

namespace App\Modules\Perks\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\BmdcNumber;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Perks\Support\EarnRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A new rule for earning tokens. An empty field means: for all. A doctor is named by the BMDC number, as on the papers of the office. */
final class EarnRuleRequest extends FormRequest
{
    use ProblemValidation;

    public const array BOOKING_KINDS = ['scheduled', 'instant', 'follow_up', 'referral', 'report_followup', 'alert_followup'];

    /** @return array<string, mixed> */
    public function rules(Clock $clock): array
    {
        $taka = ['bail', 'nullable', 'integer', 'between:1,'.SaveCouponRequest::MOST_TAKA];

        return [
            'name' => ['bail', 'required', 'string', 'max:80'],
            'booking_kind' => ['bail', 'nullable', Rule::in(self::BOOKING_KINDS)],
            'mode' => ['bail', 'nullable', Rule::in(['video', 'audio'])],
            'speciality_id' => ['bail', 'nullable', 'uuid', Rule::exists('specialities', 'id')->where('is_active', true)],
            'doctor_bmdc' => ['bail', 'nullable', 'string', 'max:40'],
            'min_amount_taka' => $taka,
            'max_amount_taka' => [...$taka, ...($this->filled('min_amount_taka') ? ['gte:min_amount_taka'] : [])],
            'gives' => ['bail', 'required', Rule::in(['rate', 'fixed'])],
            'tokens_per_taka' => ['bail', 'nullable', 'required_if:gives,rate', 'integer', 'between:0,1000'],
            'fixed_tokens' => ['bail', 'nullable', 'required_if:gives,fixed', 'integer', 'between:0,'.EarnRules::AT_MOST],
            'priority' => ['bail', 'required', 'integer', 'between:1,1000'],
            'valid_from' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:'.DhakaTime::date($clock->now())],
            'valid_to' => ['bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
        ];
    }

    /**
     * @return array<string, mixed> the row
     *
     * @throws PaymentProblem doctor_unknown (422)
     */
    public function terms(): array
    {
        $isFixed = $this->input('gives') === 'fixed';
        $whole = fn (string $field): ?int => $this->filled($field) ? $this->integer($field) : null;
        $word = fn (string $field): ?string => $this->filled($field) ? $this->string($field)->value() : null;

        return [
            'name' => $this->string('name')->trim()->value(), 'booking_kind' => $word('booking_kind'), 'mode' => $word('mode'), 'speciality_id' => $word('speciality_id'),
            'doctor_id' => $this->doctorId(), 'min_amount_taka' => $whole('min_amount_taka'), 'max_amount_taka' => $whole('max_amount_taka'),
            'tokens_per_taka' => $isFixed ? null : $this->integer('tokens_per_taka'), 'fixed_tokens' => $isFixed ? $this->integer('fixed_tokens') : null,
            'priority' => $this->integer('priority'), 'valid_from' => DhakaTime::dayStart($this->string('valid_from')->value()),
            'valid_to' => $this->filled('valid_to') ? DhakaTime::dayEnd($this->string('valid_to')->value()) : null,
        ];
    }

    private function doctorId(): ?string
    {
        if (! $this->filled('doctor_bmdc')) {
            return null;
        }
        $number = BmdcNumber::tryFrom((string) preg_replace('/\s+/u', '', $this->string('doctor_bmdc')->value()));

        return ($number === null ? null : Doctor::query()->where('bmdc_number_key', $number->key())->whereNull('erased_at')->first())->id
            ?? throw new PaymentProblem('doctor_unknown', 422, 'doctor_bmdc');
    }
}
