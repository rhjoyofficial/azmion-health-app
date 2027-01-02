<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Services\Actions\Partner\OfferPrice;
use App\Modules\Services\Support\OfferLine;
use Illuminate\Foundation\Http\FormRequest;

/** What a pharmacy has of an order, and for how much. There is no field for another medicine and none for words. */
final class OfferRequest extends FormRequest
{
    use ProblemValidation;

    private const int MOST_LINES = 60;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'lines' => ['bail', 'required', 'array', 'list', 'min:1', 'max:'.self::MOST_LINES],
            'lines.*.id' => ['bail', 'required', 'string', 'uuid', 'distinct:ignore_case'],
            'lines.*.has' => ['bail', 'required', 'boolean'],
            'lines.*.pieces' => ['bail', 'nullable', 'integer', 'min:1', 'max:10000'],
            'lines.*.taka' => ['bail', 'nullable', 'required_if:lines.*.has,true,1', 'integer', 'min:0', 'max:'.OfferPrice::MOST_TAKA],
        ];
    }

    /** @return array<string, OfferLine> by the id of the line */
    public function answers(): array
    {
        $answers = [];
        foreach ($this->collect('lines') as $line) {
            $line = (array) $line;
            $has = filter_var($line['has'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $answers[strtolower((string) ($line['id'] ?? ''))] = new OfferLine($has, $has && isset($line['pieces']) ? (int) $line['pieces'] : null, $has ? (int) ($line['taka'] ?? 0) : 0);
        }

        return $answers;
    }
}
