<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Modules\Vault\Models\VaultItem;

/** A paper of the record that belongs to a consult, as the module of the calls knows it. */
final readonly class ConsultPaper
{
    public function __construct(
        public string $id,
        public string $fileId,
        public string $title,
        public bool $isShown,
        public bool $isDeleted,
    ) {}

    public static function of(VaultItem $item): self
    {
        return new self($item->id, $item->file_id, $item->title, $item->status === 'active', $item->status === 'deleted');
    }
}
