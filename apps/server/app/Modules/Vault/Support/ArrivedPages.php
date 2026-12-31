<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Modules\Vault\Models\UploadSession;

/** The file of each page of an upload, when every announced page has arrived. */
final class ArrivedPages
{
    /**
     * @return array<int, string> page number => file id
     *
     * @throws VaultProblem upload_incomplete
     */
    public static function of(UploadSession $upload): array
    {
        $files = [];
        foreach ($upload->pages()->get() as $page) {
            $files[$page->page_no] = $page->file_id;
        }
        $missing = array_diff(range(1, $upload->page_count), array_keys($files));
        if ($missing !== []) {
            throw new VaultProblem('upload_incomplete', 409, values: ['pages' => implode(', ', $missing)]);
        }

        return $files;
    }
}
