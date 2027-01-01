<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use Carbon\CarbonImmutable;

/** A code that was read out and used up (HoldUsedCode): to which number it went, and when it was proved. */
final readonly class UsedCode
{
    /**
     * @param  string  $phoneHash  raw bytes
     * @param  string|null  $asksFor  `register` or `family`: what the text said that a health worker wants (plan-WP-24 decision 27);
     *                                for a consent_proof the consult, the language and the version of the text it is a yes to (decision 25)
     */
    public function __construct(public string $id, public string $phoneHash, public CarbonImmutable $provedAt, public ?string $asksFor = null) {}
}
