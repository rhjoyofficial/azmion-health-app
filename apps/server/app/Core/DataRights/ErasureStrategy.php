<?php

declare(strict_types=1);

namespace App\Core\DataRights;

use InvalidArgumentException;

/**
 * The `erase` field of a person-data map row (plan-WP-08 decision 31), read once: `delete`, `anonymise:<column,...>`,
 * `keep_tombstoned: <legal reason>` or `keep_until_retention:<setting key>`.
 */
final readonly class ErasureStrategy
{
    /**
     * @param  'delete'|'anonymise'|'keep_tombstoned'|'keep_until_retention'  $kind
     * @param  list<string>  $columns
     */
    private function __construct(
        public string $kind,
        public array $columns,
        public ?string $reason,
        public ?string $settingKey,
    ) {}

    public static function parse(string $erase): self
    {
        if ($erase === 'delete') {
            return new self('delete', [], null, null);
        }
        if (preg_match('/\Aanonymise:([a-z][a-z0-9_]*(?:,[a-z][a-z0-9_]*)*)\z/', $erase, $m) === 1) {
            return new self('anonymise', explode(',', $m[1]), null, null);
        }
        if (preg_match('/\Akeep_tombstoned:\s*(\S.*)\z/', $erase, $m) === 1) {
            return new self('keep_tombstoned', [], $m[1], null);
        }
        if (preg_match('/\Akeep_until_retention:([a-z][a-z0-9_.]*)\z/', $erase, $m) === 1) {
            return new self('keep_until_retention', [], null, $m[1]);
        }

        throw new InvalidArgumentException("unknown erase strategy: {$erase}");
    }
}
