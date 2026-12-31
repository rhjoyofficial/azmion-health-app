<?php

declare(strict_types=1);

namespace App\Modules\Perks\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/** One press on a coupon, a step or a rule for earning, and why. The number of uses, the last day and the new terms come with the press that is about them. */
final class PerkNoteRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $way = (string) str($this->route()?->getName() ?? '')->afterLast('.');

        return [
            'note' => ['bail', 'required', 'string', 'min:10', 'max:500'],
            ...($way === 'uses' ? ['max_uses' => ['bail', 'required', 'integer', 'between:1,'.SaveCouponRequest::MOST_USES]] : []),
            ...($way === 'end' ? ['valid_to' => ['bail', 'required', 'date_format:Y-m-d']] : []),
            ...($way === 'terms' ? SaveStepRequest::DISCOUNT : []),
        ];
    }

    public function note(): string
    {
        return $this->string('note')->trim()->value();
    }

    public function uses(): int
    {
        return $this->integer('max_uses');
    }

    /** The whole last day in Dhaka counts. */
    public function end(): CarbonImmutable
    {
        return DhakaTime::dayEnd($this->string('valid_to')->value());
    }
}
