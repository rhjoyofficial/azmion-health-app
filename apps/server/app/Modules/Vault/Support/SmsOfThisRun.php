<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

/** Which login was texted about which person in this run of the command: one run is one SMS (plan-WP-18 decision 36). */
final class SmsOfThisRun
{
    /** @var array<string, true> */
    private array $sent = [];

    public function has(string $userId, string $personId): bool
    {
        return isset($this->sent["{$userId}|{$personId}"]);
    }

    /** @param  list<string>  $userIds  after the commit only: what was rolled back was not sent */
    public function add(array $userIds, string $personId): void
    {
        foreach ($userIds as $userId) {
            $this->sent["{$userId}|{$personId}"] = true;
        }
    }
}
