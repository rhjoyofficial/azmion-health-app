<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests;

use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoRows;
use App\Modules\Education\Support\VideoSide;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * A change of a video that its doctor and the staff both make on their own page. A suspended doctor is told so first, whichever
 * video is asked for; then whoever may not change this one gets the 404, before a field is looked at.
 */
class ChangeVideoRequest extends VideoRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }

    /**
     * @throws VideoProblem 403 `doctor_suspended`
     * @throws ModelNotFoundException 404
     */
    public function authorize(VideoRows $rows): bool
    {
        if ($this->side() === VideoSide::Doctor) {
            $rows->assertMayPublish($this->actor());
        }
        if ($this->route('video') !== null) {
            $rows->find($this->actor(), (string) $this->route('video'), $this->side()->changes());
        }

        return true;
    }

    public function side(): VideoSide
    {
        return VideoSide::of($this);
    }
}
