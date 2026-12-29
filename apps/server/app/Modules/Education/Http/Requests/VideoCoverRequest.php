<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests;

use App\Core\Settings\SettingsService;
use App\Modules\Education\Support\VideoProblem;
use Illuminate\Http\UploadedFile;

/** multipart { cover, version }. What the bytes are is read by ImageReencoder, never from what the client says. */
final class VideoCoverRequest extends ChangeVideoRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['cover' => ['required', 'file', 'max:'.(app(SettingsService::class)->int('uploads.max_original_mb') * 1024)]];
    }

    /** @throws VideoProblem 422 `picture_unreadable` */
    public function bytes(): string
    {
        $file = $this->file('cover');
        $bytes = $file instanceof UploadedFile ? $file->get() : false;

        return is_string($bytes) ? $bytes : throw VideoProblem::of('picture_unreadable', 'cover');
    }
}
