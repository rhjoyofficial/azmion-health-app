<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Own;

use App\Core\Settings\SettingsService;
use Illuminate\Http\UploadedFile;

/** POST /console/application/photo, multipart { photo }. What the bytes are is read by ImageReencoder, never from the name. */
final class PhotoRequest extends OwnFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['photo' => ['required', 'file', self::sizeRule()]];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::fileWords('photo');
    }

    public function bytes(): string
    {
        return self::bytesOf($this->file('photo'));
    }

    public static function sizeRule(): string
    {
        return 'max:'.(app(SettingsService::class)->int('uploads.max_original_mb') * 1024);
    }

    /** @return array<string, string> `uploaded` is what PHP says of a file above its own limit */
    public static function fileWords(string $key): array
    {
        return [
            ...self::words('file_missing', "{$key}.required", "{$key}.file"),
            ...self::words('file_too_big', "{$key}.max", "{$key}.uploaded"),
        ];
    }

    public static function bytesOf(mixed $file): string
    {
        return $file instanceof UploadedFile ? (string) file_get_contents($file->getRealPath()) : '';
    }
}
