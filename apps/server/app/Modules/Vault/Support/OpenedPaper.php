<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Vault\Models\VaultItem;

/** One paper that a reader may see, and why. */
final readonly class OpenedPaper
{
    public function __construct(
        public VaultItem $item,
        public PersonBasis $basis,
        /** Read before the paper: a change in between then refuses the save of this page, and never slips through. */
        public string $version,
    ) {}

    public function isOwnSide(): bool
    {
        return VaultRight::isOwnSide($this->basis);
    }

    public function mayDownload(): bool
    {
        return VaultPages::rights($this->basis)['download'];
    }

    /** Edit and Delete: what a doctor or the system wrote stays as it is. */
    public function mayChange(): bool
    {
        return VaultPages::rights($this->basis)['change'] && $this->item->source === 'upload';
    }
}
