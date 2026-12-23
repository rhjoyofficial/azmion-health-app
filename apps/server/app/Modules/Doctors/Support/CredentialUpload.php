<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use Illuminate\Http\UploadedFile;

/**
 * One upload of a doctor's document, as the form sent it (plan-WP-11 decisions 13, 15 and 16): one PDF or 1 to 4 pictures.
 * The page sends the pictures of one document one by one: the first makes the document, each next one names it in $addTo.
 */
final readonly class CredentialUpload
{
    /**
     * @param  list<UploadedFile>  $files
     * @param  string|null  $addTo  an own document that still waits: these pictures become its next pages
     * @param  string|null  $replacesId  an own accepted document that this one renews
     */
    public function __construct(
        public string $type,
        public array $files,
        public ?string $number = null,
        public ?string $issuedOn = null,
        public ?string $addTo = null,
        public ?string $replacesId = null,
    ) {}
}
