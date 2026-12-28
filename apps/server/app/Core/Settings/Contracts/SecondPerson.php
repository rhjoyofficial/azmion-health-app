<?php

declare(strict_types=1);

namespace App\Core\Settings\Contracts;

use App\Core\Settings\InvalidSettingValue;

/**
 * Who remembers that a change of a setting waits for a second person (plan-WP-13 decision 47). Core knows which keys need one
 * (SettingsService::SECOND_PERSON_KEYS), the Payments module keeps the requests.
 */
interface SecondPerson
{
    /**
     * Keeps the request in the place of the change.
     *
     * @return bool false: a request for this key waits already
     *
     * @throws InvalidSettingValue the reason is too short for a request
     */
    public function ask(string $key, mixed $value, string $askedBy, string $reason): bool;
}
