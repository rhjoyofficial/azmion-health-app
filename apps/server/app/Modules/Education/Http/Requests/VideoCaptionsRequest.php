<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests;

use App\Modules\Education\Support\Subtitles;
use App\Modules\Education\Support\VideoProblem;
use Illuminate\Http\UploadedFile;

/** multipart { captions, version }. The size is asked before a byte is read; what is in it is read by Subtitles. */
final class VideoCaptionsRequest extends ChangeVideoRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['captions' => ['required', 'file']];
    }

    /** @throws VideoProblem 413 `captions_too_large`, 422 `captions_unreadable` */
    public function bytes(): string
    {
        $file = $this->file('captions');
        if (! $file instanceof UploadedFile) {
            throw VideoProblem::of('captions_unreadable', 'captions');
        }
        Subtitles::assertSize((int) $file->getSize());
        $bytes = $file->get();

        return is_string($bytes) ? $bytes : throw VideoProblem::of('captions_unreadable', 'captions');
    }
}
