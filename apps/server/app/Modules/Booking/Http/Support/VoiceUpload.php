<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/** The one file `recording` of a request. Anything else, a list of files too, is no recording: SaveVoiceNote says so in its words. */
final class VoiceUpload
{
    public static function of(Request $request): ?UploadedFile
    {
        $file = $request->file('recording');

        return $file instanceof UploadedFile ? $file : null;
    }
}
