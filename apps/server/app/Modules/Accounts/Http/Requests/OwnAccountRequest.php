<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Phone\BdPhone;
use Illuminate\Foundation\Http\FormRequest;

/** The start of an own-account move (plan-WP-08 decision 38): the young person's own number, confirmed once. */
final class OwnAccountRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return InviteAdultRequest::phoneRules();
    }

    public function phone(): string
    {
        return BdPhone::parse((string) $this->input('phone'));
    }
}
