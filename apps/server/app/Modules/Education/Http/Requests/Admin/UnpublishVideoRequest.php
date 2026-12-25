<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests\Admin;

use App\Modules\Education\Http\Requests\TextRules;
use App\Modules\Education\Http\Requests\VideoRequest;

/** { reason, person_shown }. The tick has to be sent, yes or no: a page that forgot it must not mean "nobody is shown". */
final class UnpublishVideoRequest extends VideoRequest
{
    protected const ?string ABILITY = 'moderate';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => ['required', ...TextRules::lines(5, 500)], 'person_shown' => ['required', 'boolean']];
    }
}
