<?php

declare(strict_types=1);

namespace App\Modules\Vault\Contracts;

/** A doctor a person can choose for a share: enough to tell two doctors of one name apart, and nothing else. */
final readonly class ShareableDoctor
{
    /**
     * @param  string  $id  the `doctors` id
     * @param  string  $name  the name without the title
     * @param  string|null  $title  "Dr.", "Prof. Dr." ...
     * @param  string  $bmdcNumber  as registered; a sample doctor's reads `SAMPLE-...`
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $title,
        public string $bmdcNumber,
    ) {}
}
