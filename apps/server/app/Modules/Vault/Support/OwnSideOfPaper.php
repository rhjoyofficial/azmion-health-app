<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Modules\Vault\Models\VaultItem;

/** What only the own side may know about one paper (plan-WP-18 decisions 4, 7, 12 and 20). */
final readonly class OwnSideOfPaper
{
    /**
     * @param  array{url: string|null, check?: string}|null  $original  null: not added as a PDF, or nobody knows any more; a null address: not kept, or `check` says why
     * @param  VaultItem|null  $duplicate  another paper with the same first page
     * @param  array{ruleId: string, unhideUrl: string}|null  $hidden  the rule that hides it from everyone else
     */
    public function __construct(
        public ?string $uploadedByName,
        public ?array $original,
        public ?VaultItem $duplicate,
        public ?array $hidden,
    ) {}
}
