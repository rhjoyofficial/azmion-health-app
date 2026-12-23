<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Own;

use App\Core\Files\Models\StoredFile;
use App\Modules\Doctors\Http\Support\CredentialFileAnswer;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** GET /console/files/credential/{file}, signed: a page of an own document, the own photo, the photo that waits (decision 14). */
final class OwnFileController
{
    public function __invoke(Request $request, StoredFile $file, CredentialFileAnswer $answer): StreamedResponse
    {
        return $answer->answer($request, $file);
    }
}
