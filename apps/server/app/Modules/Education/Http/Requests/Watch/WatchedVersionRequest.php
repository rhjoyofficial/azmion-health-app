<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests\Watch;

use App\Core\Ui\UiPreferences;
use App\Modules\Education\Http\Requests\VideoRequest;
use Illuminate\Validation\Rule;

/** Which version plays, for the numbers only: `standard` or `low_data`; not said, it is the one of the person's own setting. */
final class WatchedVersionRequest extends VideoRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['quality' => ['sometimes', 'string', Rule::in(['standard', 'low_data'])]];
    }

    public function isLowData(): bool
    {
        $quality = $this->validated('quality');

        return $quality === null ? UiPreferences::for($this)->lowData() : $quality === 'low_data';
    }
}
