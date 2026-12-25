<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests;

use App\Modules\Education\Actions\Upload\UploadDoor;
use App\Modules\Education\Support\VideoRows;

/**
 * Every call about the film of one video, from the console and from the admin panel: the surface of the route says which ability is
 * asked. This one has no fields (what has arrived, a piece, "it is whole"); a piece is read as raw bytes.
 */
class FilmUploadRequest extends VideoRequest
{
    public function authorize(VideoRows $rows): bool
    {
        app(UploadDoor::class)->video($this->actor(), $this->videoId(), $this->ability());

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }

    public function videoId(): string
    {
        return (string) $this->route('video');
    }

    public function ability(): string
    {
        return ($this->route()->defaults['surface'] ?? null) === 'admin' ? UploadDoor::STAFF : UploadDoor::DOCTOR;
    }
}
