<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Own;

use App\Core\Settings\SettingsService;
use App\Modules\Doctors\Http\Support\OwnLimits;

/** POST /console/profile/change, multipart { bio_bn?, bio_en?, photo? }: waits for a reviewer. */
final class ProfileChangeRequest extends OwnFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $bio = ['sometimes', 'nullable', 'string', 'max:'.OwnLimits::bioMaxChars(app(SettingsService::class))];

        return ['bio_bn' => $bio, 'bio_en' => $bio, 'photo' => ['sometimes', 'nullable', 'file', PhotoRequest::sizeRule()]];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return PhotoRequest::fileWords('photo');
    }

    /** @return array{bio_bn?: string|null, bio_en?: string|null} only the texts that were sent */
    public function bios(): array
    {
        $bios = [];
        foreach (['bio_bn', 'bio_en'] as $key) {
            if ($this->exists($key)) {
                $bios[$key] = $this->text($key);
            }
        }

        return $bios;
    }

    public function photo(): ?string
    {
        return $this->hasFile('photo') ? PhotoRequest::bytesOf($this->file('photo')) : null;
    }
}
