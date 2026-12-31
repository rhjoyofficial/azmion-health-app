<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

/** What somebody sends to a pharmacy: which medicines of which version, and where they are to come to. */
final readonly class PharmacyOrder
{
    /**
     * @param  string  $versionId  the version the page showed; another one sends nothing
     * @param  list<string>  $itemIds  the medicines that go to the pharmacy; it learns nothing of the others
     * @param  int  $textVersion  of the text of the yes, in the language it was shown in
     * @param  string|null  $formId  of the page it was sent from: a second tap finds the order of the first
     */
    public function __construct(
        public string $versionId,
        public string $partnerId,
        public array $itemIds,
        public string $upazilaId,
        public string $address,
        public int $textVersion,
        public string $shownLocale,
        public ?string $formId = null,
    ) {}
}
