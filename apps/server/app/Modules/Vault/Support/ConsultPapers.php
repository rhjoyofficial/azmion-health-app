<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Modules\Vault\Models\VaultItem;

/**
 * The papers of the record that were sent beside a consult (plan-WP-16 decision 19). It decides nothing about who may see them:
 * whoever asks has done that, and leaves out what the person hid.
 */
final class ConsultPapers
{
    /**
     * @param  list<string|null>  $fileIds
     * @return array<string, ConsultPaper> by the id of the file
     */
    public function withFiles(string $consultId, string $personId, array $fileIds): array
    {
        $papers = [];
        foreach (VaultItem::query()->where('consult_id', $consultId)->where('person_id', $personId)->whereIn('file_id', $fileIds)->get() as $item) {
            $papers[$item->file_id] = ConsultPaper::of($item);
        }

        return $papers;
    }
}
